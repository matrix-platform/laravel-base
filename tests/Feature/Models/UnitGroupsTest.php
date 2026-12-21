<?php //>

namespace Tests\Feature\Models;

use Illuminate\Foundation\Application;
use MatrixPlatform\Models\City;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class UnitGroupsTest extends FeatureTestCase {

    private Unit $north;

    private Unit $taichung;

    private Unit $taipei;

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void {
        parent::defineEnvironment($app);

        $app['config']->set('matrix.units', true);
    }

    protected function setUp(): void {
        parent::setUp();

        $company = $this->unit(null, 'company');

        $this->north = $this->unit($company, 'north');
        $this->taipei = $this->unit($this->north, 'taipei');
        $this->taichung = $this->unit($company, 'taichung');
    }

    private function unit(?Unit $parent, string $title): Unit {
        return Unit::forceCreate(['parent_id' => $parent?->id, 'title__tw' => $title, 'title__en' => $title, 'ranking' => 1, 'enable_time' => now()->subDay()]);
    }

    public function test_without_a_unit_an_account_holds_every_group_it_has_anywhere(): void {
        $global = GroupFactory::new()->createOne();
        $north = GroupFactory::new()->createOne();
        $taichung = GroupFactory::new()->createOne();
        $user = UserFactory::new()->createOne(['id' => 2001, 'group_ids' => [$global->id]]);

        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->north->id, 'group_ids' => [$north->id]]);
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taichung->id, 'group_ids' => [$taichung->id, $global->id]]);

        $this->assertSame([$global->id, $north->id, $taichung->id], $user->groupIds());
        $this->assertSame([$global->id, $north->id, $taichung->id], $user->groups()->pluck('id')->all());
        $this->assertTrue($user->inGroup($taichung->id));
    }

    public function test_with_a_unit_an_account_holds_the_groups_assigned_on_its_lineage(): void {
        $north = GroupFactory::new()->createOne();
        $taichung = GroupFactory::new()->createOne();
        $user = UserFactory::new()->createOne(['id' => 2001]);

        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->north->id, 'group_ids' => [$north->id]]);
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taichung->id, 'group_ids' => [$taichung->id]]);

        $this->assertSame([$north->id], $user->groupIds($this->taipei->id));
        $this->assertTrue($user->inGroup($north->id, $this->taipei->id));
        $this->assertFalse($user->inGroup($taichung->id, $this->taipei->id));
    }

    public function test_the_drive_offers_the_folder_of_a_group_held_only_in_a_unit(): void {
        $group = GroupFactory::new()->createOne(['title__tw' => 'Store', 'title__en' => 'Store']);
        $user = UserFactory::new()->createOne(['id' => 2001]);

        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taipei->id, 'group_ids' => [$group->id]]);

        $data = $this->withToken($user->createToken())
            ->postJson('admin/drive/groups')
            ->json('data');

        $this->assertSame(['Store'], array_column($data, 'name'));
    }

    public function test_a_change_records_the_unit_it_was_made_in(): void {
        $group = GroupFactory::new()->createOne();
        $root = UserFactory::new()->createOne(['id' => User::ROOT]);

        $this->withToken($root->createToken())
            ->postJson("admin/group/{$group->id}/update", ['title__tw' => 'renamed', 'title__en' => 'renamed', 'permissions' => null], ['Matrix-Unit' => (string) $this->taipei->id])
            ->assertJsonPath('success', true);

        $this->assertSame($this->taipei->id, ManipulationLog::query()->where('data_type', 'base_group')->where('data_id', $group->id)->latest('id')->firstOrFail()->unit_id);
    }

    public function test_a_change_made_before_any_unit_is_chosen_still_saves_without_one(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->north->id, 'group_ids' => []]);
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taichung->id, 'group_ids' => []]);

        actor()->setUser($user);

        $city = City::forceCreate(['title__tw' => 'Taipei', 'title__en' => 'Taipei', 'ranking' => 1]);

        $this->assertNull(ManipulationLog::query()->where('data_type', 'base_city')->where('data_id', $city->id)->sole()->unit_id);
    }

}

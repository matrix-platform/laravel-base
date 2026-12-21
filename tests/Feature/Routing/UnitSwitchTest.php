<?php //>

namespace Tests\Feature\Routing;

use Illuminate\Support\Facades\Route;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class UnitSwitchTest extends FeatureTestCase {

    public function test_units_are_off_by_default_so_their_routes_and_menus_do_not_exist(): void {
        $token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
        $uris = array_map(fn ($route): string => $route->uri(), Route::getRoutes()->getRoutes());

        $this->assertFalse(config('matrix.units'));
        $this->assertNotContains('admin/unit', $uris);
        $this->assertNotContains('admin/unit/{parent_id}/children', $uris);
        $this->assertArrayNotHasKey('unit', $this->withToken($token)->postJson('admin/auth/profile')->json('data.nodes'));
    }

    public function test_with_units_off_the_unit_header_is_ignored_and_no_unit_is_required(): void {
        $token = UserFactory::new()->createOne(['id' => 2001])->createToken();
        $profile = $this->withToken($token)
            ->postJson('admin/auth/profile', [], ['Matrix-Unit' => '999'])
            ->json('data');

        $this->assertNull($profile['unit']);
        $this->assertFalse($profile['unit_required']);
        $this->assertSame([], $this->withToken($token)->postJson('admin/auth/units')->json('data'));
    }

    public function test_with_units_off_the_group_and_account_forms_have_no_unit_list(): void {
        $token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
        $group = GroupFactory::new()->createOne();

        $this->withToken($token)
            ->postJson("admin/group/{$group->id}")
            ->assertJsonPath('data.staged', []);
        $this->withToken($token)
            ->postJson('admin/user/1')
            ->assertJsonPath('data.staged', []);
    }

    public function test_with_units_off_an_account_keeps_only_its_own_groups_and_changes_carry_no_unit(): void {
        $group = GroupFactory::new()->createOne();
        $user = UserFactory::new()->createOne(['id' => 2001, 'group_ids' => [$group->id]]);
        $unit = Unit::forceCreate(['title__tw' => 'store', 'title__en' => 'store', 'ranking' => 1]);

        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $unit->id, 'group_ids' => [GroupFactory::new()->createOne()->id]]);

        $this->assertSame([$group->id], $user->groupIds());
        $this->assertNull(ManipulationLog::query()->where('data_type', 'base_unit')->where('data_id', $unit->id)->sole()->unit_id);
    }

}

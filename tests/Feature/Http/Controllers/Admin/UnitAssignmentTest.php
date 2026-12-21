<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class UnitAssignmentTest extends FeatureTestCase {

    private string $token;

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void {
        parent::defineEnvironment($app);

        $app['config']->set('matrix.units', true);
    }

    protected function setUp(): void {
        parent::setUp();

        $this->token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
    }

    /**
     * @param array<string, mixed> $units
     * @return array<string, mixed>
     */
    private function groupForm(Group $group, array $units): array {
        return ['title__tw' => $group->title__tw, 'title__en' => $group->title__en, 'permissions' => null, 'units' => $units];
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $uri, array $input = []): TestResponse {
        return $this->withToken($this->token)->postJson($uri, $input);
    }

    private function unit(string $title): Unit {
        return Unit::forceCreate(['title__tw' => $title, 'title__en' => $title, 'ranking' => 1, 'enable_time' => now()->subDay()]);
    }

    /**
     * @param array<string, mixed> $units
     * @return array<string, mixed>
     */
    private function userForm(User $user, array $units): array {
        return [
            'username' => $user->username,
            'name' => null,
            'mail' => null,
            'phone' => null,
            'password' => null,
            'group_ids' => [],
            'disabled' => false,
            'enable_time' => null,
            'disable_time' => null,
            'permissions' => null,
            'units' => $units
        ];
    }

    public function test_the_group_and_account_forms_offer_a_staged_list_of_units(): void {
        $group = GroupFactory::new()->createOne();
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->send("admin/group/{$group->id}")->assertJsonPath('data.staged', [['name' => 'units', 'title' => 'Unit Permissions']]);
        $this->send("admin/user/{$user->id}")->assertJsonPath('data.staged', [['name' => 'units', 'title' => 'Units']]);
    }

    public function test_saving_a_group_writes_its_permissions_per_unit_keeping_only_grantable_ones(): void {
        $group = GroupFactory::new()->createOne();
        $store = $this->unit('store');

        $this->send("admin/group/{$group->id}/update", $this->groupForm($group, [
            'rows' => [['unit_id' => $store->id, 'permissions' => ['unit' => ['query' => true], 'nowhere' => ['query' => true]]]]
        ]))->assertJsonPath('success', true);

        $row = GroupUnit::query()->where('group_id', $group->id)->sole();

        $this->assertSame($store->id, $row->unit_id);
        $this->assertSame(['unit' => ['query' => true]], $row->permissions);
    }

    public function test_a_group_cannot_list_the_same_unit_twice(): void {
        $group = GroupFactory::new()->createOne();
        $store = $this->unit('store');

        $this->send("admin/group/{$group->id}/update", $this->groupForm($group, [
            'rows' => [['unit_id' => $store->id, 'permissions' => null], ['unit_id' => $store->id, 'permissions' => null]]
        ]))->assertJsonPath('fields', ['units.1.unit_id' => ['unique']]);

        $this->assertSame(0, GroupUnit::query()->count());
    }

    public function test_saving_an_account_writes_its_groups_per_unit_sorted_by_id(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);
        $store = $this->unit('store');
        $first = GroupFactory::new()->createOne();
        $second = GroupFactory::new()->createOne();

        $this->send("admin/user/{$user->id}/update", $this->userForm($user, [
            'rows' => [['unit_id' => $store->id, 'group_ids' => [$second->id, $first->id], 'permissions' => null]]
        ]))->assertJsonPath('success', true);

        $this->assertSame([$first->id, $second->id], UserUnit::query()->where('user_id', $user->id)->sole()->group_ids);
    }

    public function test_an_account_cannot_be_given_a_group_that_does_not_exist_in_a_unit(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);
        $store = $this->unit('store');

        $this->send("admin/user/{$user->id}/update", $this->userForm($user, [
            'rows' => [['unit_id' => $store->id, 'group_ids' => [999], 'permissions' => null]]
        ]))->assertJsonPath('fields', ['units.0.group_ids' => ['in']]);

        $this->assertSame(0, UserUnit::query()->count());
    }

    public function test_every_unit_can_be_picked_in_tree_order_with_its_depth_shown(): void {
        $group = GroupFactory::new()->createOne();
        $company = $this->unit('company');
        $north = Unit::forceCreate(['parent_id' => $company->id, 'title__tw' => 'north', 'title__en' => 'north', 'ranking' => 1, 'enable_time' => now()->subDay()]);
        $taipei = Unit::forceCreate(['parent_id' => $north->id, 'title__tw' => 'taipei', 'title__en' => 'taipei', 'ranking' => 1, 'enable_time' => now()->subDay()]);

        $columns = $this->withToken($this->token)
            ->postJson("admin/group/{$group->id}/staged/units", [], ['Matrix-Unit' => (string) $company->id])
            ->json('data.columns');
        $options = $this->columnByName($columns, 'unit_id')['options'];

        $this->assertSame([$company->id, $north->id, $taipei->id], array_column($options, 'id'));
        $this->assertSame(['company', "\u{3000}north", "\u{3000}\u{3000}taipei"], array_column($options, 'title'));
        $this->assertSame([[], [], []], array_column($options, 'children'));
    }

}

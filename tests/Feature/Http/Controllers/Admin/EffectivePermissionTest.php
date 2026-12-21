<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use Tests\Factories\GroupFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class EffectivePermissionTest extends FeatureTestCase {

    private Unit $company;

    private Unit $north;

    private Unit $taipei;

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
        $this->company = $this->unit(null, 'company');
        $this->north = $this->unit($this->company, 'north');
        $this->taipei = $this->unit($this->north, 'taipei');
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $uri, array $input = []): TestResponse {
        return $this->withToken($this->token)->postJson($uri, $input, ['Matrix-Unit' => (string) $this->company->id]);
    }

    private function unit(?Unit $parent, string $title): Unit {
        return Unit::forceCreate(['parent_id' => $parent?->id, 'title__tw' => $title, 'title__en' => $title, 'ranking' => 1, 'enable_time' => now()->subDay()]);
    }

    public function test_each_permission_in_a_unit_lists_every_source_that_grants_it(): void {
        $buyer = GroupFactory::new()->createOne(['title__en' => 'Buyer', 'permissions' => ['group' => ['query' => true]]]);
        $manager = GroupFactory::new()->createOne(['title__en' => 'Manager', 'permissions' => ['unit' => ['query' => true]]]);
        $user = UserFactory::new()->createOne(['id' => 2001, 'permissions' => ['group' => ['query' => true]]]);

        GroupUnit::forceCreate(['group_id' => $manager->id, 'unit_id' => $this->north->id, 'permissions' => ['unit' => ['update' => true]]]);
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->company->id, 'group_ids' => [$buyer->id]]);
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taipei->id, 'group_ids' => [$manager->id]]);

        $data = $this->send("admin/user/{$user->id}/permissions", ['unit_id' => $this->taipei->id])->json('data');
        $rows = array_column(array_map(fn (array $row): array => [$row['path'] . ':' . $row['action'], $row['sources']], $data['rows']), 1, 0);

        $this->assertFalse($data['all']);
        $this->assertSame($this->taipei->id, $data['unit']);
        $this->assertSame([
            ['kind' => 'group', 'group' => 'Buyer', 'unit' => 'company'],
            ['kind' => 'user', 'group' => null, 'unit' => null]
        ], $rows['group:Query']);
        $this->assertSame([['kind' => 'group', 'group' => 'Manager', 'unit' => 'taipei']], $rows['unit:Query']);
        $this->assertSame([['kind' => 'group-unit', 'group' => 'Manager', 'unit' => 'north']], $rows['unit:Update']);
    }

    public function test_without_a_unit_the_first_active_unit_is_shown_with_every_unit_to_pick_from(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $data = $this->send("admin/user/{$user->id}/permissions")->json('data');

        $this->assertSame($this->company->id, $data['unit']);
        $this->assertSame(['company', 'north', 'taipei'], array_column($data['units'], 'title'));
        $this->assertSame([], $data['rows']);
    }

    public function test_an_administrator_is_reported_as_unrestricted(): void {
        $admin = UserFactory::new()->createOne(['id' => 2]);

        $data = $this->send("admin/user/{$admin->id}/permissions")->json('data');

        $this->assertTrue($data['all']);
        $this->assertSame([], $data['rows']);
    }

    public function test_a_unit_that_is_not_active_is_refused(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        $this->send("admin/user/{$user->id}/permissions", ['unit_id' => 999])->assertJsonPath('fields', ['unit_id' => ['in']]);
    }

    public function test_the_account_list_offers_the_view_on_regular_accounts_only(): void {
        UserFactory::new()->createOne(['id' => 2]);
        UserFactory::new()->createOne(['id' => 2001]);

        $actions = array_column($this->send('admin/user')->json('data.rows'), 'actions', 'id');

        $this->assertNotContains('permissions', $actions[2]);
        $this->assertContains('permissions', $actions[2001]);
    }

    public function test_the_first_unit_the_account_is_assigned_to_is_shown_by_default_under_its_breadcrumbs(): void {
        $user = UserFactory::new()->createOne(['id' => 2001]);

        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taipei->id, 'group_ids' => []]);

        $data = $this->send("admin/user/{$user->id}/permissions")->json('data');

        $this->assertSame($this->taipei->id, $data['unit']);
        $this->assertSame('user/2001/permissions', end($data['breadcrumbs'])['path']);
    }

    public function test_a_regular_viewer_is_offered_only_the_units_within_reach(): void {
        $group = GroupFactory::new()->createOne(['permissions' => ['user' => ['query' => true]]]);
        $viewer = UserFactory::new()->createOne(['id' => 2001]);
        $user = UserFactory::new()->createOne(['id' => 2002]);

        UserUnit::forceCreate(['user_id' => $viewer->id, 'unit_id' => $this->north->id, 'group_ids' => [$group->id]]);
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $this->taipei->id, 'group_ids' => []]);

        $data = $this->withToken($viewer->createToken())
            ->postJson("admin/user/{$user->id}/permissions", [], ['Matrix-Unit' => (string) $this->north->id])
            ->json('data');

        $this->assertSame(['north', 'taipei'], array_column($data['units'], 'title'));
    }

}

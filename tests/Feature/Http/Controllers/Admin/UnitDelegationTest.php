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

class UnitDelegationTest extends FeatureTestCase {

    private Group $clerk;

    private User $manager;

    private Group $managers;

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
        $this->clerk = GroupFactory::new()->createOne(['title__en' => 'Clerk', 'permissions' => ['unit' => ['query' => true]]]);
        $this->managers = GroupFactory::new()->createOne([
            'title__en' => 'Managers',
            'permissions' => [
                'group' => ['query' => true, 'update' => true],
                'unit' => ['query' => true, 'update' => true],
                'user' => ['delete' => true, 'insert' => true, 'query' => true, 'update' => true],
                'user/{user_id}/unit' => ['delete' => true, 'insert' => true, 'update' => true]
            ]
        ]);
        $this->manager = UserFactory::new()->createOne(['id' => 2001, 'username' => 'manager']);

        $this->assign($this->manager, $this->north, [$this->managers->id, $this->clerk->id]);
    }

    /**
     * @param list<int> $groupIds
     */
    private function assign(User $user, Unit $unit, array $groupIds = []): void {
        UserUnit::forceCreate(['user_id' => $user->id, 'unit_id' => $unit->id, 'group_ids' => $groupIds]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array {
        return array_merge([
            'username' => 'newbie',
            'name' => null,
            'mail' => null,
            'phone' => null,
            'password' => null,
            'group_ids' => [],
            'disabled' => false,
            'enable_time' => null,
            'disable_time' => null,
            'permissions' => null
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<JsonResponse>
     */
    private function send(string $uri, array $input = [], ?User $actor = null): TestResponse {
        return $this->withToken(($actor ?: $this->manager)->createToken())->postJson($uri, $input, ['Matrix-Unit' => (string) $this->north->id]);
    }

    private function unit(?Unit $parent, string $title): Unit {
        return Unit::forceCreate(['parent_id' => $parent?->id, 'title__tw' => $title, 'title__en' => $title, 'ranking' => 1, 'enable_time' => now()->subDay()]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function unchanged(User $user, array $overrides = []): array {
        return $this->form(['username' => $user->username, 'enable_time' => $user->enable_time?->format('Y-m-d H:i:s'), ...$overrides]);
    }

    public function test_the_account_list_holds_only_accounts_assigned_within_reach_and_never_the_manager(): void {
        $inside = UserFactory::new()->createOne(['id' => 3001]);
        $outside = UserFactory::new()->createOne(['id' => 3002]);

        $this->assign($inside, $this->taipei);
        $this->assign($outside, $this->taichung);

        $this->assertSame([3001], array_column($this->send('admin/user')->json('data.rows'), 'id'));
        $this->send('admin/user/3002')->assertJsonPath('error', 'data-not-found');
    }

    public function test_a_unit_row_must_stay_within_reach_and_hand_out_only_what_the_manager_holds(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001, 'username' => 'staff']);
        $other = GroupFactory::new()->createOne();

        $this->assign($staff, $this->taipei);

        $response = $this->send('admin/user/3001/update', $this->form(['username' => 'staff', 'units' => ['rows' => [
            ['unit_id' => $this->taichung->id, 'group_ids' => [], 'permissions' => null],
            ['unit_id' => $this->north->id, 'group_ids' => [$other->id], 'permissions' => null],
            ['unit_id' => $this->taipei->id, 'group_ids' => [], 'permissions' => ['group' => ['delete' => true]], 'id' => UserUnit::query()->where('user_id', 3001)->value('id')]
        ]]]));

        $fields = $response->json('fields');

        ksort($fields);

        $this->assertSame(['units.0.unit_id' => ['in'], 'units.1.group_ids' => ['in'], 'units.2.permissions' => ['in']], $fields);
    }

    public function test_the_manager_hands_out_groups_and_permissions_it_holds_while_the_unit_free_ones_stay_untouched(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001, 'username' => 'staff', 'group_ids' => [$this->managers->id]]);

        $this->assign($staff, $this->taipei);

        $this->send('admin/user/3001/update', $this->form(['username' => 'staff', 'group_ids' => [], 'permissions' => ['user' => ['query' => true]], 'units' => ['rows' => [
            ['id' => UserUnit::query()->where('user_id', 3001)->value('id'), 'unit_id' => $this->taipei->id, 'group_ids' => [$this->clerk->id], 'permissions' => ['unit' => ['update' => true]]]
        ]]]))->assertJsonPath('success', true);

        $staff->refresh();

        $this->assertSame([$this->managers->id], $staff->group_ids);
        $this->assertSame([], $staff->permissions);
        $this->assertSame([$this->clerk->id], UserUnit::query()->where('user_id', 3001)->sole()->group_ids);
    }

    public function test_a_new_account_needs_a_unit_within_reach(): void {
        $this->send('admin/user/insert', $this->form())->assertJsonPath('fields', ['units' => ['required']]);
        $this->send('admin/user/insert', $this->form(['units' => ['rows' => []]]))->assertJsonPath('fields', ['units' => ['required']]);

        $this->send('admin/user/staged/units/validate', ['data' => ['unit_id' => $this->taipei->id, 'group_ids' => [], 'permissions' => null]])->assertJsonPath('success', true);
        $this->send('admin/user/insert', $this->form(['units' => ['rows' => [['unit_id' => $this->taipei->id, 'group_ids' => [], 'permissions' => null]]]]))->assertJsonPath('success', true);

        $this->assertSame([$this->taipei->id], UserUnit::query()->whereHas('user', fn ($query) => $query->where('username', 'newbie'))->pluck('unit_id')->all());
    }

    public function test_an_account_also_assigned_outside_reach_cannot_be_deleted(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001]);

        $this->assign($staff, $this->taipei);
        $this->assign($staff, $this->taichung);

        $this->send('admin/user/delete', ['id' => 3001])->assertJsonPath('error', 'permission-denied');

        $this->assertNotNull(User::query()->find(3001));
    }

    public function test_an_account_outside_reach_cannot_be_pulled_in_by_giving_it_a_unit(): void {
        $outside = UserFactory::new()->createOne(['id' => 3001]);
        $unassigned = UserFactory::new()->createOne(['id' => 3002]);
        $admin = UserFactory::new()->createOne(['id' => 2]);

        $this->assign($outside, $this->taichung);

        foreach ([$outside, $unassigned, $admin, $this->manager] as $user) {
            $this->send("admin/user/{$user->id}/unit/insert", ['unit_id' => $this->taipei->id, 'group_ids' => [], 'permissions' => null])->assertJsonPath('error', 'data-not-found');
        }

        $this->assertSame(0, UserUnit::query()->where('unit_id', $this->taipei->id)->count());

        $inside = UserFactory::new()->createOne(['id' => 3003]);

        $this->assign($inside, $this->taipei);
        $this->send('admin/user/3003/unit/insert', ['unit_id' => $this->north->id, 'group_ids' => [], 'permissions' => null])->assertJsonPath('success', true);
    }

    public function test_the_manager_cannot_change_or_drop_its_own_unit_row(): void {
        $row = UserUnit::query()->where('user_id', $this->manager->id)->sole();

        $this->send("admin/user/2001/unit/{$row->id}/update", ['unit_id' => $this->taipei->id, 'group_ids' => [], 'permissions' => null])->assertJsonPath('error', 'data-not-found');
        $this->send('admin/user/2001/unit/delete', ['id' => $row->id])->assertJsonPath('error', 'data-not-found');

        $this->assertSame($this->north->id, UserUnit::query()->where('user_id', $this->manager->id)->sole()->unit_id);
    }

    public function test_a_unit_row_keeps_what_the_manager_does_not_hold_only_while_it_stays_on_its_unit(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001]);
        $other = GroupFactory::new()->createOne();
        $extra = ['group' => ['delete' => true]];

        $this->assign($staff, $this->taipei, [$other->id]);

        $row = UserUnit::query()->where('user_id', 3001)->sole();
        $row->permissions = $extra;
        $row->save();

        $uri = "admin/user/3001/unit/{$row->id}/update";

        $this->send($uri, ['unit_id' => $this->taipei->id, 'group_ids' => [$other->id, $this->clerk->id], 'permissions' => $extra])->assertJsonPath('success', true);
        $this->send($uri, ['unit_id' => $this->north->id, 'group_ids' => [$other->id], 'permissions' => null])->assertJsonPath('fields', ['group_ids' => ['in']]);
        $this->send($uri, ['unit_id' => $this->north->id, 'group_ids' => [], 'permissions' => $extra])->assertJsonPath('fields', ['permissions' => ['in']]);

        $this->assertSame($this->taipei->id, $row->refresh()->unit_id);

        $this->send($uri, ['unit_id' => $this->north->id, 'group_ids' => [$this->clerk->id], 'permissions' => null])->assertJsonPath('success', true);
        $this->assertSame($this->north->id, $row->refresh()->unit_id);
    }

    public function test_of_an_account_also_assigned_outside_reach_only_the_unit_rows_can_be_changed(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001, 'username' => 'staff', 'confirmed_time' => now()]);

        $this->assign($staff, $this->taipei);
        $this->assign($staff, $this->taichung);

        $password = $staff->refresh()->password;
        $form = $this->unchanged($staff);

        foreach ([['password' => 'Another-pass-1'], ['username' => 'renamed'], ['disabled' => true]] as $change) {
            $this->send('admin/user/3001/update', [...$form, ...$change])->assertJsonPath('error', 'permission-denied');
        }

        $this->send('admin/user/3001/disable-mfa')->assertJsonPath('error', 'permission-denied');
        $this->send('admin/user/3001/revoke-passkeys')->assertJsonPath('error', 'permission-denied');

        $staff->refresh();

        $this->assertSame(['staff', $password, true], [$staff->username, $staff->password, $staff->hasMfaEnabled()]);

        $row = UserUnit::query()
            ->where('user_id', 3001)
            ->where('unit_id', $this->taipei->id)
            ->sole();

        $this->send('admin/user/3001/update', [...$form, 'units' => ['rows' => [['id' => $row->id, 'unit_id' => $this->taipei->id, 'group_ids' => [$this->clerk->id], 'permissions' => null]]]])->assertJsonPath('success', true);
        $this->assertSame([$this->clerk->id], $row->refresh()->group_ids);
    }

    public function test_an_account_that_may_do_more_than_the_manager_is_not_the_managers_to_change(): void {
        $auditors = GroupFactory::new()->createOne(['permissions' => ['group' => ['delete' => true]]]);
        $granted = UserFactory::new()->createOne(['id' => 3001, 'confirmed_time' => now()]);
        $free = UserFactory::new()->createOne(['id' => 3002, 'group_ids' => [$auditors->id], 'confirmed_time' => now()]);
        $extended = UserFactory::new()->createOne(['id' => 3003, 'confirmed_time' => now()]);
        $viewers = GroupFactory::new()->createOne(['permissions' => ['unit' => ['query' => true]]]);

        GroupUnit::forceCreate(['group_id' => $viewers->id, 'unit_id' => $this->taipei->id, 'permissions' => ['unit' => ['delete' => true]]]);

        $this->assign($granted, $this->taipei, [$auditors->id]);
        $this->assign($free, $this->taipei);
        $this->assign($extended, $this->north, [$viewers->id]);

        foreach ([$granted, $free, $extended] as $user) {
            $password = $user->refresh()->password;

            $this->send("admin/user/{$user->id}/update", $this->unchanged($user, ['password' => 'Another-pass-1']))->assertJsonPath('error', 'permission-denied');
            $this->send("admin/user/{$user->id}/disable-mfa")->assertJsonPath('error', 'permission-denied');
            $this->send("admin/user/{$user->id}/revoke-passkeys")->assertJsonPath('error', 'permission-denied');
            $this->send('admin/user/delete', ['id' => $user->id])->assertJsonPath('error', 'permission-denied');

            $this->assertSame([$password, true], [$user->refresh()->password, $user->hasMfaEnabled()]);
            $this->send("admin/user/{$user->id}/update", $this->unchanged($user))->assertJsonPath('success', true);
        }
    }

    public function test_an_account_that_may_do_no_more_than_the_manager_can_be_changed(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001, 'group_ids' => [$this->clerk->id], 'permissions' => ['user' => ['query' => true]]]);

        GroupUnit::forceCreate(['group_id' => $this->clerk->id, 'unit_id' => $this->taipei->id, 'permissions' => ['unit' => ['delete' => true]]]);

        $this->assign($staff, $this->taipei, [$this->managers->id]);

        $password = $staff->refresh()->password;

        $this->send('admin/user/3001/update', $this->unchanged($staff, ['password' => 'Another-pass-1']))->assertJsonPath('success', true);
        $this->assertNotSame($password, $staff->refresh()->password);

        $this->send('admin/user/delete', ['id' => 3001])->assertJsonPath('success', true);
    }

    public function test_groups_and_units_are_left_to_administrators(): void {
        $this->send("admin/group/{$this->clerk->id}/update", ['title__tw' => 'Clerk', 'title__en' => 'Clerk', 'permissions' => null])->assertJsonPath('error', 'permission-denied');
        $this->send("admin/unit/{$this->north->id}/children/{$this->taipei->id}/update", ['title__tw' => 'renamed', 'title__en' => 'renamed', 'enable_time' => null, 'disable_time' => null])->assertJsonPath('error', 'permission-denied');

        $admin = UserFactory::new()->createOne(['id' => 2]);

        $this->send("admin/group/{$this->clerk->id}/update", ['title__tw' => 'Clerk', 'title__en' => 'Clerk', 'permissions' => null], $admin)->assertJsonPath('success', true);
    }

    public function test_the_unit_picker_offers_only_units_within_reach(): void {
        $staff = UserFactory::new()->createOne(['id' => 3001]);

        $this->assign($staff, $this->taipei);

        $columns = $this->send('admin/user/3001/staged/units')->json('data.columns');

        $this->assertSame([$this->north->id, $this->taipei->id], array_column($this->columnByName($columns, 'unit_id')['options'], 'id'));
    }

}

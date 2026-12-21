<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Http\Controllers\Admin\UserController;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\ManipulationType;
use MatrixPlatform\Models\PasskeyCredential;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserLog;
use MatrixPlatform\Models\UserLogType;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Services\Admin\MfaService;
use PragmaRX\Google2FA\Google2FA;
use Tests\Factories\GroupFactory;
use Tests\Factories\PasskeyCredentialFactory;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;

class UserControllerTest extends FeatureTestCase {

    private const ADMIN = 500;
    private const REGULAR = 5000;

    /**
     * @param Router $router
     */
    protected function defineRoutes($router): void {
        $router->middleware(['envelope-api', 'user-api'])
            ->prefix('admin')
            ->group(fn () => Route::prefix('exportable-user')->group(fn () => ActionRoutes::scan(UserController::class)));
    }

    private function enableMfa(User $user): void {
        $setup = app(MfaService::class)->setup($user);

        app(MfaService::class)->confirm($user, (new Google2FA())->getCurrentOtp($setup['secret']));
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
    private function send(string $token, string $uri, array $input = []): TestResponse {
        return $this->withToken($token)->postJson($uri, $input);
    }

    /**
     * @return TestResponse<JsonResponse>
     */
    private function login(string $username, string $password): TestResponse {
        $code = '13579';

        return $this->postJson('admin/auth/login', [
            'username' => $username,
            'password' => $password,
            'token' => $this->captcha($code),
            'code' => $code
        ]);
    }

    /**
     * @param array<string, array<string, bool>> $permissions
     */
    private function signIn(int $id, array $permissions = []): string {
        return UserFactory::new()->createOne(['id' => $id, 'permissions' => $permissions])->createToken();
    }

    public function test_the_listing_labels_the_boolean(): void {
        UserFactory::new()->createOne(['username' => 'zoe', 'disabled' => true]);

        $response = $this->send($this->signIn(User::ROOT), 'admin/user');

        $disabled = $this->columnByName($response->json('data.columns'), 'disabled');
        $titles = array_column($disabled['options'], 'title', 'id');

        $this->assertSame('select', $disabled['presentation']);
        $this->assertArrayHasKey(1, $titles);
        $this->assertArrayHasKey(0, $titles);
        $this->assertNotSame($titles[1], $titles[0]);
    }

    public function test_an_admin_never_sees_the_root_account(): void {
        UserFactory::new()->createOne(['id' => User::ROOT, 'username' => 'root']);

        $response = $this->send($this->signIn(self::ADMIN), 'admin/user');

        $this->assertNotContains('root', array_column($response->json('data.rows'), 'username'));
    }

    public function test_the_root_account_sees_itself(): void {
        $token = UserFactory::new()->createOne(['id' => User::ROOT, 'username' => 'root'])->createToken();

        $response = $this->send($token, 'admin/user');

        $this->assertContains('root', array_column($response->json('data.rows'), 'username'));
    }

    public function test_an_admin_cannot_read_update_or_delete_the_root_account(): void {
        UserFactory::new()->createOne(['id' => User::ROOT, 'username' => 'root']);

        $token = $this->signIn(self::ADMIN);
        $key = strval(User::ROOT);

        $this->send($token, "admin/user/{$key}")->assertJsonPath('error', 'data-not-found');
        $this->send($token, "admin/user/{$key}/update", $this->form(['username' => 'root']))->assertJsonPath('error', 'data-not-found');
        $this->send($token, 'admin/user/delete', ['id' => User::ROOT])->assertJsonPath('error', 'data-not-found');
    }

    public function test_a_user_cannot_delete_itself(): void {
        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/delete', ['id' => self::ADMIN]);

        $response->assertJsonPath('code', 403);
        $response->assertJsonPath('error', 'permission-denied');
    }

    public function test_an_admin_creates_reads_updates_and_deletes_an_account(): void {
        $token = $this->signIn(self::ADMIN);
        $created = $this->send($token, 'admin/user/insert', $this->form(['password' => 'secret-Passw0rd']));
        $id = strval($created->json('data.id'));

        $created->assertJsonPath('success', true);

        $this->send($token, "admin/user/{$id}")->assertJsonPath('data.data.username', 'newbie');
        $this->send($token, "admin/user/{$id}/update", $this->form(['username' => 'renamed', 'password' => 'secret-Passw0rd']))->assertJsonPath('success', true);

        $this->assertSame('renamed', User::query()->findOrFail($id)->username);

        $this->send($token, 'admin/user/delete', ['id' => $id])->assertJsonPath('success', true);

        $this->assertNull(User::query()->find($id));
    }

    public function test_an_impossible_account_id_is_not_found_instead_of_failing(): void {
        $token = $this->signIn(self::ADMIN);

        foreach (['99999999999', 'abc'] as $id) {
            foreach (["admin/user/{$id}", "admin/user/{$id}/disable-mfa", "admin/user/{$id}/revoke-passkeys"] as $uri) {
                $this->send($token, $uri)->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
            }
        }
    }

    public function test_an_account_that_has_logged_in_cannot_be_deleted(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $user->writeLog(UserLogType::Login);
        $user->writeLog(UserLogType::Logout);

        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/delete', ['id' => 6000]);

        $response->assertJsonPath('error', 'data-in-use');
        $response->assertJsonPath('count', 1);
        $this->assertNotNull(User::query()->find(6000));
        $this->assertSame(2, UserLog::query()->where('user_id', 6000)->count());
    }

    public function test_an_account_that_never_logged_in_is_deleted_with_its_logs(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $user->writeLog(UserLogType::LoginFailed);
        $user->writeLog(UserLogType::ChangePassword);

        $this->send($this->signIn(self::ADMIN), 'admin/user/delete', ['id' => 6000])->assertJsonPath('success', true);

        $this->assertNull(User::query()->find(6000));
        $this->assertFalse(UserLog::query()->where('user_id', 6000)->exists());
    }

    public function test_an_account_is_deleted_with_its_unit_assignments(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);

        $unit = Unit::forceCreate(['title__tw' => 'store', 'title__en' => 'store', 'ranking' => 1]);

        UserUnit::forceCreate(['user_id' => 6000, 'unit_id' => $unit->id]);

        $this->send($this->signIn(self::ADMIN), 'admin/user/delete', ['id' => 6000])->assertJsonPath('success', true);

        $this->assertNull(User::query()->find(6000));
        $this->assertFalse(UserUnit::query()->where('user_id', 6000)->exists());
    }

    public function test_the_account_form_shows_the_contact_and_schedule_columns_outside_any_section(): void {
        $columns = $this->send($this->signIn(self::ADMIN), 'admin/user/new')->json('data.columns');

        foreach (['name', 'mail', 'phone', 'enable_time', 'disable_time'] as $name) {
            $this->assertNull(array_get_value($this->columnByName($columns, $name), 'section'), $name);
        }
    }

    public function test_an_admin_stores_the_account_contact_details(): void {
        $token = $this->signIn(self::ADMIN);
        $id = strval($this->send($token, 'admin/user/insert', $this->form(['name' => 'Newbie Chen', 'mail' => 'newbie@example.com', 'phone' => '0912345678']))->json('data.id'));
        $user = User::query()->findOrFail($id);

        $this->assertSame(['Newbie Chen', 'newbie@example.com', '0912345678'], [$user->name, $user->mail, $user->phone]);
    }

    public function test_an_admin_cannot_store_a_malformed_mail(): void {
        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/insert', $this->form(['mail' => 'not-a-mail']));

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.mail', ['email']);
    }

    public function test_the_password_is_hashed_and_never_returned(): void {
        $token = $this->signIn(self::ADMIN);
        $id = strval($this->send($token, 'admin/user/insert', $this->form(['password' => 'secret-Passw0rd']))->json('data.id'));
        $user = User::query()->findOrFail($id);

        $this->assertNotSame('secret-Passw0rd', $user->password);
        $this->assertTrue(Hash::check('secret-Passw0rd', strval($user->password)));

        $this->send($token, "admin/user/{$id}")->assertJsonMissingPath('data.data.password');
    }

    public function test_an_admin_cannot_create_an_account_with_a_weak_password(): void {
        $token = $this->signIn(self::ADMIN);

        $response = $this->send($token, 'admin/user/insert', $this->form(['password' => 'short']));

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.password', ['password-format']);
    }

    public function test_an_admin_must_send_the_password_key_when_creating_an_account(): void {
        $input = $this->form();

        unset($input['password']);

        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/insert', $input);

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.password', ['present']);
        $this->assertNull(User::query()->where('username', 'newbie')->first());
    }

    public function test_an_admin_cannot_replace_an_account_password_with_a_weak_one(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);

        $token = $this->signIn(self::ADMIN);
        $response = $this->send($token, 'admin/user/6000/update', $this->form([
            'username' => 'managed-user',
            'password' => 'short'
        ]));

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.password', ['password-format']);
    }

    public function test_an_admin_must_send_the_password_key_when_updating_an_account(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $input = $this->form([
            'username' => 'renamed-user',
            'enable_time' => $user->enable_time?->format('Y-m-d H:i:s')
        ]);

        unset($input['password']);

        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/6000/update', $input);

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.password', ['present']);
        $this->assertSame('managed-user', User::query()->findOrFail(6000)->username);
    }

    public function test_an_admin_replacing_a_password_revokes_the_account_sessions(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $session = $user->createToken();

        $token = $this->signIn(self::ADMIN);

        $this->send($token, 'admin/user/6000/update', $this->form([
            'username' => 'managed-user',
            'password' => 'another-Passw0rd',
            'enable_time' => $user->enable_time?->format('Y-m-d H:i:s')
        ]))->assertJsonPath('success', true);

        $this->withToken($session)
            ->postJson('admin/auth/logout')
            ->assertJson(['success' => false, 'error' => 'invalid-token']);
    }

    public function test_an_admin_replacing_a_password_writes_a_change_password_log(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $token = $this->signIn(self::ADMIN);

        $this->send($token, 'admin/user/6000/update', $this->form([
            'username' => 'managed-user',
            'password' => 'another-Passw0rd',
            'enable_time' => $user->enable_time?->format('Y-m-d H:i:s')
        ]))->assertJsonPath('success', true);

        $log = UserLog::query()->where('type', UserLogType::ChangePassword)->sole();

        $this->assertSame(6000, $log->user_id);
        $this->assertSame(self::ADMIN, $log->creator_id);
    }

    public function test_an_admin_leaving_a_password_blank_preserves_the_password_and_sessions(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $session = $user->createToken();
        $token = $this->signIn(self::ADMIN);

        foreach ([null, ''] as $password) {
            $this->send($token, 'admin/user/6000/update', $this->form([
                'username' => 'managed-user',
                'password' => $password,
                'enable_time' => $user->enable_time?->format('Y-m-d H:i:s')
            ]))->assertJsonPath('success', true);

            $this->withToken($session)
                ->postJson('admin/auth/profile')
                ->assertJsonPath('data.profile.username', 'managed-user');
            $this->login('managed-user', 'secret-Passw0rd')->assertJsonPath('success', true);
        }

        $this->assertFalse(UserLog::query()->where('type', UserLogType::ChangePassword)->exists());
    }

    public function test_confirmed_time_reports_when_the_account_enrolled_in_mfa(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);
        $setup = app(MfaService::class)->setup($user);
        app(MfaService::class)->confirm($user, (new Google2FA())->getCurrentOtp($setup['secret']));

        $token = $this->signIn(self::ADMIN);

        $this->assertNotNull($this->send($token, 'admin/user/6000')->json('data.data.confirmed_time'));
    }

    public function test_confirmed_time_cannot_be_written_through_the_generic_update_endpoint(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);

        $token = $this->signIn(self::ADMIN);

        $this->send($token, 'admin/user/6000/update', $this->form([
            'username' => 'managed-user',
            'confirmed_time' => now()->format('Y-m-d H:i:s')
        ]))->assertJsonPath('success', true);

        $this->assertNull(User::query()->findOrFail(6000)->confirmed_time);
    }

    public function test_the_account_form_carries_the_permissions_column(): void {
        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/new');
        $permissions = $this->columnByName($response->json('data.columns'), 'permissions');

        $this->assertSame('permissions', $permissions['presentation']);
        $this->assertFalse($permissions['sortable']);
        $this->assertNotEmpty($permissions['options']);

        $this->assertStringContainsString('"permissions":{}', strval($response->getContent()));
    }

    public function test_the_account_form_offers_every_group_as_a_multi_select(): void {
        $group = GroupFactory::new()->createOne(['title__tw' => 'Editors', 'title__en' => 'Editors']);

        $column = $this->columnByName($this->send($this->signIn(User::ROOT), 'admin/user/new')->json('data.columns'), 'group_ids');

        $this->assertSame('multi-select', $column['presentation']);
        $this->assertSame([$group->id], array_column($column['options'], 'id'));
        $this->assertSame(['Editors'], array_column($column['options'], 'title'));
    }

    public function test_groups_written_through_the_form_are_read_back_by_the_form_and_the_listing(): void {
        $token = $this->signIn(self::ADMIN);
        $editors = GroupFactory::new()->createOne();
        $buyers = GroupFactory::new()->createOne();

        $id = strval($this->send($token, 'admin/user/insert', $this->form(['group_ids' => [$buyers->id, $editors->id]]))->json('data.id'));
        $expected = [$editors->id, $buyers->id];

        $this->assertSame($expected, User::query()->findOrFail($id)->group_ids);
        $this->send($token, "admin/user/{$id}")->assertJsonPath('data.data.group_ids', $expected);

        $rows = array_column($this->send($token, 'admin/user')->json('data.rows'), 'group_ids', 'username');

        $this->assertSame($expected, $rows['newbie']);
    }

    public function test_an_update_replaces_the_groups_and_an_empty_list_removes_them_all(): void {
        $token = $this->signIn(self::ADMIN);
        $editors = GroupFactory::new()->createOne();
        $buyers = GroupFactory::new()->createOne();
        $id = strval($this->send($token, 'admin/user/insert', $this->form(['group_ids' => [$editors->id]]))->json('data.id'));

        $this->send($token, "admin/user/{$id}/update", $this->form(['group_ids' => [$buyers->id]]))->assertJsonPath('success', true);

        $this->assertSame([$buyers->id], User::query()->findOrFail($id)->group_ids);

        $this->send($token, "admin/user/{$id}/update", $this->form(['group_ids' => []]))->assertJsonPath('success', true);

        $this->assertSame([], User::query()->findOrFail($id)->group_ids);
    }

    public function test_an_unknown_group_is_refused_and_nothing_is_written(): void {
        $token = $this->signIn(self::ADMIN);
        $group = GroupFactory::new()->createOne();

        $response = $this->send($token, 'admin/user/insert', $this->form(['group_ids' => [$group->id, $group->id + 1000]]));

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.group_ids.0', 'in');
        $this->assertNull(User::query()->where('username', 'newbie')->first());
    }

    public function test_a_group_id_that_is_not_a_valid_key_is_refused(): void {
        $token = $this->signIn(self::ADMIN);

        foreach (['abc', '99999999999999999999'] as $id) {
            $response = $this->send($token, 'admin/user/insert', $this->form(['group_ids' => [$id]]));

            $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
            $response->assertJsonPath('fields.group_ids.0', 'in');
        }
    }

    public function test_the_export_lists_every_group_title_of_an_account(): void {
        $buyers = GroupFactory::new()->createOne(['title__tw' => 'Buyers', 'title__en' => 'Buyers']);
        $editors = GroupFactory::new()->createOne(['title__tw' => 'Editors', 'title__en' => 'Editors']);

        UserFactory::new()->createOne(['id' => 6000, 'username' => 'grouped', 'group_ids' => [$buyers->id, $editors->id]]);

        $rows = array_column($this->send($this->signIn(self::ADMIN), 'admin/exportable-user/export')->json('data.rows'), 'group_ids', 'username');

        $this->assertSame('Buyers, Editors', $rows['grouped']);
    }

    public function test_a_group_that_no_longer_exists_is_dropped_instead_of_blocking_the_save(): void {
        $token = $this->signIn(self::ADMIN);
        $kept = GroupFactory::new()->createOne();
        $gone = $kept->id + 1000;
        $user = UserFactory::new()->createOne(['username' => 'stale', 'group_ids' => [$kept->id, $gone]]);

        $this->send($token, "admin/user/{$user->id}/update", $this->form([
            'username' => 'stale',
            'group_ids' => [$kept->id, $gone]
        ]))->assertJsonPath('success', true);

        $this->assertSame([$kept->id], User::query()->findOrFail($user->id)->group_ids);
    }

    public function test_the_listing_filters_accounts_by_any_of_the_chosen_groups(): void {
        $token = $this->signIn(User::ROOT);
        $editors = GroupFactory::new()->createOne();
        $buyers = GroupFactory::new()->createOne();
        $other = GroupFactory::new()->createOne();

        UserFactory::new()->createOne(['username' => 'editor', 'group_ids' => [$editors->id]]);
        UserFactory::new()->createOne(['username' => 'both', 'group_ids' => [$buyers->id, $editors->id]]);
        UserFactory::new()->createOne(['username' => 'outsider', 'group_ids' => [$other->id]]);

        $usernames = fn (array $ids): array => array_column($this->send($token, 'admin/user', [
            'filters' => ['group_ids' => ['op' => 'in', 'value' => $ids]]
        ])->json('data.rows'), 'username');

        $this->assertEqualsCanonicalizing(['editor', 'both'], $usernames([$editors->id]));
        $this->assertEqualsCanonicalizing(['editor', 'both'], $usernames([$editors->id, $buyers->id]));
        $this->assertSame([], $usernames([]));
    }

    public function test_a_group_change_shows_up_in_the_accounts_own_log(): void {
        $token = $this->signIn(self::ADMIN);
        $editors = GroupFactory::new()->createOne();
        $buyers = GroupFactory::new()->createOne();
        $id = intval($this->send($token, 'admin/user/insert', $this->form(['group_ids' => [$editors->id]]))->json('data.id'));

        $this->send($token, "admin/user/{$id}/update", $this->form(['group_ids' => [$buyers->id]]))->assertJsonPath('success', true);

        $log = ManipulationLog::query()
            ->where('data_type', 'base_user')
            ->where('data_id', $id)
            ->where('type', ManipulationType::Updated)
            ->firstOrFail();

        $this->assertSame(['group_ids' => [$editors->id]], Arr::only($log->before ?: [], 'group_ids'));
        $this->assertSame(['group_ids' => [$buyers->id]], Arr::only($log->after ?: [], 'group_ids'));
    }

    public function test_groups_written_through_the_form_grant_their_permissions(): void {
        $token = $this->signIn(self::ADMIN);
        $readers = GroupFactory::new()->createOne(['permissions' => ['user' => ['query' => true]]]);
        $id = strval($this->send($token, 'admin/user/insert', $this->form([
            'username' => 'reader',
            'enable_time' => now()->subMinute()->format('Y-m-d H:i:s'),
            'group_ids' => [$readers->id]
        ]))->json('data.id'));

        $this->send(User::query()->findOrFail($id)->createToken(), 'admin/user')->assertJsonPath('success', true);
    }

    public function test_a_personal_grant_written_through_the_form_takes_effect(): void {
        $token = $this->signIn(self::ADMIN);
        $id = strval($this->send($token, 'admin/user/insert', $this->form(['username' => 'granted']))->json('data.id'));

        $this->send($token, "admin/user/{$id}/update", $this->form([
            'username' => 'granted',
            'enable_time' => now()->subMinute()->format('Y-m-d H:i:s'),
            'permissions' => ['user' => ['query' => true], 'nowhere' => ['query' => true]]
        ]))->assertJsonPath('success', true);

        $this->assertSame(['user' => ['query' => true]], User::query()->findOrFail($id)->permissions);

        $this->send($token, "admin/user/{$id}")->assertJsonPath('data.data.permissions.user.query', true);

        $this->send(User::query()->findOrFail($id)->createToken(), 'admin/user')->assertJsonPath('success', true);
    }

    public function test_a_regular_user_without_a_grant_is_denied(): void {
        $response = $this->send($this->signIn(self::REGULAR), 'admin/user');

        $response->assertJsonPath('code', 403);
        $response->assertJsonPath('error', 'permission-denied');
    }

    public function test_a_regular_user_without_further_grants_sees_no_page_actions(): void {
        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true]]);

        $this->send($token, 'admin/user')->assertJsonPath('data.actions.page', []);
    }

    public function test_a_regular_user_only_sees_regular_accounts(): void {
        UserFactory::new()->createOne(['id' => 600, 'username' => 'protected-admin']);
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'visible-regular']);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true]]);
        $response = $this->send($token, 'admin/user');
        $usernames = array_column($response->json('data.rows'), 'username');

        $this->assertNotContains('protected-admin', $usernames);
        $this->assertContains('visible-regular', $usernames);
    }

    public function test_a_regular_user_cannot_read_an_admin_account(): void {
        UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'protected-admin']);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true]]);

        $this->send($token, 'admin/user/' . self::ADMIN)->assertJsonPath('error', 'data-not-found');
    }

    public function test_a_regular_user_cannot_update_or_delete_an_admin_account(): void {
        UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'protected-admin']);

        $token = $this->signIn(self::REGULAR, ['user' => ['update' => true, 'delete' => true]]);

        $this->send($token, 'admin/user/' . self::ADMIN . '/update', $this->form(['username' => 'compromised']))
            ->assertJsonPath('error', 'data-not-found');
        $this->send($token, 'admin/user/delete', ['id' => self::ADMIN])
            ->assertJsonPath('error', 'data-not-found');

        $root = $this->signIn(User::ROOT);

        $this->send($root, 'admin/user/' . self::ADMIN)->assertJsonPath('data.data.username', 'protected-admin');
    }

    public function test_a_regular_user_cannot_copy_an_admin_account(): void {
        UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'protected-admin']);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true, 'insert' => true]]);

        $this->send($token, 'admin/exportable-user/' . self::ADMIN . '/copy')->assertJsonPath('error', 'data-not-found');
    }

    public function test_a_regular_user_exports_no_admin_accounts(): void {
        UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'protected-admin']);
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'visible-regular']);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true]]);
        $usernames = array_column($this->send($token, 'admin/exportable-user/export')->json('data.rows'), 'username');

        $this->assertNotContains('protected-admin', $usernames);
        $this->assertContains('visible-regular', $usernames);
    }

    public function test_a_regular_user_can_manage_another_regular_account_when_granted(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'visible-regular']);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true, 'update' => true, 'delete' => true]]);

        $this->send($token, 'admin/user/6000')->assertJsonPath('data.data.username', 'visible-regular');
        $this->send($token, 'admin/user/6000/update', $this->form(['username' => 'renamed-regular']))
            ->assertJsonPath('success', true);
        $this->send($token, 'admin/user/delete', ['id' => 6000])->assertJsonPath('success', true);
        $this->send($token, 'admin/user/6000')->assertJsonPath('error', 'data-not-found');
    }

    public function test_an_admin_can_read_another_admin_account(): void {
        UserFactory::new()->createOne(['id' => 600, 'username' => 'peer-admin']);

        $token = $this->signIn(self::ADMIN);

        $this->send($token, 'admin/user/600')->assertJsonPath('data.data.username', 'peer-admin');
    }

    public function test_the_shipped_menu_registers_no_user_copy_export_or_sort_and_no_group_export(): void {
        foreach (['admin/user/1/copy', 'admin/user/export', 'admin/user/sort', 'admin/user/sort/save', 'admin/group/export'] as $uri) {
            $this->postJson($uri)->assertJsonPath('error', 'endpoint-not-found');
        }
    }

    public function test_an_admin_disables_mfa_for_an_account(): void {
        $user = UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);

        $this->enableMfa($user);

        $token = $this->signIn(self::ADMIN);

        $this->send($token, 'admin/user/6000/disable-mfa')->assertJsonPath('success', true);

        $fresh = User::query()->findOrFail(6000);
        $log = UserLog::query()->where('type', UserLogType::MfaDisabled)->sole();

        $this->assertNull($fresh->secret);
        $this->assertNull($fresh->confirmed_time);
        $this->assertSame(6000, $log->user_id);
        $this->assertSame(self::ADMIN, $log->creator_id);
    }

    public function test_disabling_mfa_or_revoking_passkeys_requires_the_update_grant(): void {
        $peer = UserFactory::new()->createOne(['id' => 6000, 'username' => 'visible-regular']);

        $this->enableMfa($peer);
        PasskeyCredentialFactory::new()->createOne(['user_id' => 6000]);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true, 'delete' => true]]);

        foreach (['disable-mfa', 'revoke-passkeys'] as $action) {
            $this->send($token, "admin/user/6000/{$action}")->assertJson(['code' => 403, 'error' => 'permission-denied']);
        }

        $this->assertTrue(User::query()->findOrFail(6000)->hasMfaEnabled());
        $this->assertSame(1, PasskeyCredential::query()->where('user_id', 6000)->count());
    }

    public function test_the_disable_mfa_row_action_only_shows_up_for_accounts_with_mfa_enabled(): void {
        $enrolled = UserFactory::new()->createOne(['id' => 6000, 'username' => 'enrolled']);

        UserFactory::new()->createOne(['id' => 6001, 'username' => 'not-enrolled']);
        $this->enableMfa($enrolled);

        $rows = $this->send($this->signIn(self::ADMIN), 'admin/user')->json('data.rows');
        $actions = array_column($rows, 'actions', 'username');

        $this->assertContains('disable-mfa', $actions['enrolled']);
        $this->assertNotContains('disable-mfa', $actions['not-enrolled']);
    }

    public function test_the_disable_mfa_row_action_never_shows_up_on_the_actors_own_row(): void {
        $self = UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'self-account']);

        $this->enableMfa($self);

        $rows = $this->send($self->createToken(), 'admin/user')->json('data.rows');
        $actions = array_column($rows, 'actions', 'username');

        $this->assertNotContains('disable-mfa', $actions['self-account']);
    }

    public function test_the_delete_row_action_never_shows_up_on_the_actors_own_row(): void {
        $self = UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'self-account', 'permissions' => ['user' => ['query' => true, 'delete' => true]]]);

        UserFactory::new()->createOne(['id' => 1002, 'username' => 'other-account']);

        $actions = array_column($this->send($self->createToken(), 'admin/user')->json('data.rows'), 'actions', 'username');

        $this->assertNotContains('delete', $actions['self-account']);
        $this->assertContains('delete', $actions['other-account']);
    }

    public function test_a_user_cannot_disable_mfa_on_itself(): void {
        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/' . self::ADMIN . '/disable-mfa');

        $response->assertJsonPath('code', 403);
        $response->assertJsonPath('error', 'permission-denied');
    }

    public function test_a_regular_user_cannot_disable_mfa_on_an_admin_account(): void {
        $admin = UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'protected-admin']);

        $this->enableMfa($admin);

        $token = $this->signIn(self::REGULAR, ['user' => ['update' => true]]);

        $this->send($token, 'admin/user/' . self::ADMIN . '/disable-mfa')->assertJsonPath('error', 'data-not-found');
    }

    public function test_a_regular_user_can_disable_mfa_on_another_regular_account_when_granted(): void {
        $peer = UserFactory::new()->createOne(['id' => 6000, 'username' => 'visible-regular']);

        $this->enableMfa($peer);

        $token = $this->signIn(self::REGULAR, ['user' => ['query' => true, 'update' => true]]);

        $this->send($token, 'admin/user/6000/disable-mfa')->assertJsonPath('success', true);

        $this->assertFalse(User::query()->findOrFail(6000)->hasMfaEnabled());
    }

    public function test_an_admin_revokes_all_passkeys_for_an_account(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'managed-user']);

        PasskeyCredentialFactory::new()->createOne(['user_id' => 6000]);
        PasskeyCredentialFactory::new()->createOne(['user_id' => 6000]);

        $token = $this->signIn(self::ADMIN);

        $this->send($token, 'admin/user/6000/revoke-passkeys')
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.revoked', 2);

        $this->assertSame(0, PasskeyCredential::query()->where('user_id', 6000)->count());
    }

    public function test_the_revoke_passkeys_row_action_only_shows_up_for_accounts_with_a_passkey(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'with-passkey']);
        UserFactory::new()->createOne(['id' => 6001, 'username' => 'without-passkey']);

        PasskeyCredentialFactory::new()->createOne(['user_id' => 6000]);

        $rows = $this->send($this->signIn(self::ADMIN), 'admin/user')->json('data.rows');
        $actions = array_column($rows, 'actions', 'username');

        $this->assertContains('revoke-passkeys', $actions['with-passkey']);
        $this->assertNotContains('revoke-passkeys', $actions['without-passkey']);
    }

    public function test_an_admin_resetting_a_password_revokes_the_accounts_passkeys(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'reset-me']);
        PasskeyCredentialFactory::new()->createOne(['user_id' => 6000]);

        $this->send($this->signIn(self::ADMIN), 'admin/user/6000/update', $this->form(['username' => 'reset-me', 'password' => 'another-Passw0rd', 'enable_time' => '2020-01-01 00:00:00']))
            ->assertJsonPath('success', true);

        $this->assertSame(0, PasskeyCredential::query()->where('user_id', 6000)->count());
    }

    public function test_an_update_without_a_new_password_keeps_the_accounts_passkeys(): void {
        UserFactory::new()->createOne(['id' => 6000, 'username' => 'keep-me']);
        PasskeyCredentialFactory::new()->createOne(['user_id' => 6000]);

        $this->send($this->signIn(self::ADMIN), 'admin/user/6000/update', $this->form(['username' => 'keep-me', 'enable_time' => '2020-01-01 00:00:00']))
            ->assertJsonPath('success', true);

        $this->assertSame(1, PasskeyCredential::query()->where('user_id', 6000)->count());
    }

    public function test_the_revoke_passkeys_row_action_never_shows_up_on_the_actors_own_row(): void {
        $self = UserFactory::new()->createOne(['id' => self::ADMIN, 'username' => 'self-account']);

        PasskeyCredentialFactory::new()->createOne(['user_id' => self::ADMIN]);

        $rows = $this->send($self->createToken(), 'admin/user')->json('data.rows');
        $actions = array_column($rows, 'actions', 'username');

        $this->assertNotContains('revoke-passkeys', $actions['self-account']);
    }

    public function test_an_admin_cannot_revoke_their_own_passkeys(): void {
        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/' . self::ADMIN . '/revoke-passkeys');

        $response->assertJsonPath('code', 403);
        $response->assertJsonPath('error', 'permission-denied');
    }

    public function test_a_null_disabled_flag_is_rejected_as_a_validation_error(): void {
        $response = $this->send($this->signIn(self::ADMIN), 'admin/user/insert', $this->form(['disabled' => null]));

        $response->assertJson(['code' => 422, 'error' => 'validation-failed']);
        $response->assertJsonPath('fields.disabled', ['required']);
        $this->assertNull(User::query()->where('username', 'newbie')->first());
    }

}

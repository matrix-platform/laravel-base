<?php //>

namespace Tests\Feature\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\User;
use MatrixPlatform\Support\AdminPermission;
use MatrixPlatform\Support\Menus;
use MatrixPlatform\Support\PackageRegistry;
use MatrixPlatform\Support\Resources;
use Tests\FeatureTestCase;

class AdminPermissionTest extends FeatureTestCase {

    private const ADMIN = 500;
    private const REGULAR = 2000;

    /**
     * @var array<int, array<string, array<string, bool>>>
     */
    private array $granted = [];

    protected function setUp(): void {
        parent::setUp();

        $this->useMenuFixtures('authority resource');
    }

    /**
     * @param array<string, array<string, bool>> $permissions
     */
    private function grantGroup(int $id, array $permissions): void {
        Group::forceCreate(['id' => $id, 'title__tw' => "group-{$id}", 'title__en' => "group-{$id}", 'permissions' => $permissions]);
    }

    /**
     * @param array<string, array<string, bool>> $permissions
     */
    private function grantUser(int $id, array $permissions): void {
        $this->granted[$id] = $permissions;
    }

    private function override(): void {
        app(PackageRegistry::class)->register('menu-override', __DIR__ . '/../../fixtures/package-menu-override');

        config()->set('matrix.packages', 'menu-override menu-fixture app base');

        app()->forgetInstance(Menus::class);
        app()->forgetInstance(Resources::class);
    }

    private function permission(int $id, int ...$groupIds): AdminPermission {
        $user = new User();

        $user->id = $id;
        $user->group_ids = array_values($groupIds);
        $user->permissions = array_key_exists($id, $this->granted) ? $this->granted[$id] : [];

        return new AdminPermission($user, app(Menus::class));
    }

    private function route(string $uri): void {
        $route = new Route(['POST'], $uri, fn () => null);

        $route->bind(Request::create("/{$uri}", 'POST'));

        request()->setRouteResolver(fn () => $route);
    }

    public function test_root_reaches_a_grouped_menu(): void {
        $this->route('admin/user');

        $this->assertSame('user', $this->permission(User::ROOT)->getCurrentMenu()?->path);
    }

    public function test_an_unknown_path_resolves_to_no_menu(): void {
        $this->route('admin/nope');

        $this->assertNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_an_admin_reaches_a_grouped_menu_without_any_grant(): void {
        $this->route('admin/user');

        $this->assertNotNull($this->permission(self::ADMIN)->getCurrentMenu());
    }

    public function test_a_regular_user_without_grants_is_denied(): void {
        $this->route('admin/user');

        $this->assertNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_a_regular_user_with_a_personal_grant_is_allowed(): void {
        $this->grantUser(self::REGULAR, ['user' => ['query' => true]]);

        $this->route('admin/user');

        $this->assertNotNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_a_group_grant_reaches_its_members(): void {
        $this->grantGroup(77, ['user' => ['query' => true]]);

        $this->route('admin/user');

        $this->assertNotNull($this->permission(self::REGULAR, 77)->getCurrentMenu());
    }

    public function test_a_personal_grant_is_merged_over_the_group_grant(): void {
        $this->grantGroup(77, ['user' => ['query' => true]]);
        $this->grantUser(self::REGULAR, ['user' => ['delete' => true]]);

        $this->route('admin/user/delete');

        $this->assertNotNull($this->permission(self::REGULAR, 77)->getCurrentMenu());

        $this->route('admin/user');

        $this->assertNotNull($this->permission(self::REGULAR, 77)->getCurrentMenu());
    }

    public function test_grants_from_every_group_are_combined(): void {
        $this->grantGroup(77, ['user' => ['query' => true]]);
        $this->grantGroup(78, ['user' => ['delete' => true]]);

        $this->route('admin/user/delete');

        $this->assertNotNull($this->permission(self::REGULAR, 77, 78)->getCurrentMenu());
        $this->assertNull($this->permission(self::REGULAR, 77)->getCurrentMenu());

        $this->route('admin/user');

        $this->assertNotNull($this->permission(self::REGULAR, 77, 78)->getCurrentMenu());
    }

    public function test_a_group_grant_is_ignored_when_the_user_has_no_group(): void {
        $this->grantGroup(77, ['user' => ['query' => true]]);

        $this->route('admin/user');

        $this->assertNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_an_action_node_is_authorised_through_its_parent(): void {
        $this->grantUser(self::REGULAR, ['user' => ['insert' => true]]);

        $this->route('admin/user/insert');

        $this->assertNotNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_an_action_node_is_denied_when_only_a_sibling_action_is_granted(): void {
        $this->grantUser(self::REGULAR, ['user' => ['query' => true]]);

        $this->route('admin/user/insert');

        $this->assertNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_every_action_tag_is_enforced_independently(): void {
        $this->grantUser(self::REGULAR, ['user' => ['update' => true]]);

        foreach (['user/{id}/update' => true, 'user/delete' => false, 'user/insert' => false, 'user/{id}' => false] as $path => $allowed) {
            $this->route("admin/{$path}");

            $this->assertSame($allowed, $this->permission(self::REGULAR)->getCurrentMenu() !== null, $path);
        }
    }

    public function test_a_node_without_a_tag_or_a_parent_is_out_of_reach_for_a_regular_user(): void {
        $this->grantUser(self::REGULAR, ['user' => ['query' => true]]);

        $permission = $this->permission(self::REGULAR);

        $this->assertTrue($permission->reaches('user'));
        $this->assertFalse($permission->reaches('authority'));
        $this->assertFalse($permission->reaches('system'));
    }

    public function test_a_system_tagged_node_is_reserved_for_root(): void {
        $this->route('admin/console');

        $this->assertNotNull($this->permission(User::ROOT)->getCurrentMenu());
        $this->assertNull($this->permission(self::ADMIN)->getCurrentMenu());
    }

    public function test_a_system_tagged_node_can_still_be_granted_explicitly(): void {
        $this->grantUser(self::ADMIN, ['console' => ['system' => true]]);

        $this->route('admin/console');

        $this->assertNotNull($this->permission(self::ADMIN)->getCurrentMenu());
    }

    public function test_a_user_tagged_node_needs_no_grant_at_all(): void {
        $this->route('admin/preference');

        $this->assertNotNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_a_tag_defined_by_the_host_package_can_be_granted(): void {
        $this->grantUser(self::REGULAR, ['report' => ['export' => true]]);

        $this->route('admin/report');

        $this->assertNotNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_a_tag_defined_by_the_host_package_is_still_denied_without_a_grant(): void {
        $this->route('admin/report');

        $this->assertNull($this->permission(self::REGULAR)->getCurrentMenu());
        $this->assertNotNull($this->permission(self::ADMIN)->getCurrentMenu());
    }

    public function test_a_host_tag_reaches_the_action_nodes_through_their_parent(): void {
        $this->grantUser(self::REGULAR, ['report' => ['export' => true]]);

        $this->route('admin/report/run');

        $this->assertNotNull($this->permission(self::REGULAR)->getCurrentMenu());
    }

    public function test_a_menu_bundle_that_is_not_listed_never_enters_the_system(): void {
        $this->useMenus('authority');

        $this->route('admin/resource');

        $this->assertNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_a_menu_bundle_that_is_not_listed_is_absent_from_the_navigation(): void {
        $this->useMenus('authority');

        $nodes = $this->permission(User::ROOT)->getMenuNodes();

        $this->assertArrayHasKey('user', $nodes);
        $this->assertArrayNotHasKey('resource', $nodes);
        $this->assertArrayNotHasKey('setting', $nodes);
    }

    public function test_no_menu_is_loaded_when_nothing_is_listed(): void {
        $this->useMenus(null);

        $this->route('admin/user');

        $this->assertSame([], $this->permission(User::ROOT)->getMenuNodes());
        $this->assertNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_a_listed_menu_bundle_is_reachable(): void {
        $this->route('admin/resource');

        $this->assertNotNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_each_bundle_carries_its_own_translations(): void {
        $nodes = $this->permission(User::ROOT)->getMenuNodes();

        $this->assertSame('Accounts', $nodes['user']['title']);
        $this->assertSame('Resource Files', $nodes['resource']['title']);
    }

    public function test_the_prefix_comes_from_the_configuration(): void {
        config()->set('matrix.admin-api-prefix', 'backend');

        $this->route('backend/user');

        $this->assertNotNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_slashes_around_the_configured_prefix_are_ignored(): void {
        config()->set('matrix.admin-api-prefix', '/backend/');

        $this->route('backend/user');

        $this->assertNotNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_the_prefix_must_match_from_the_start_of_the_uri(): void {
        $this->route('xadmin/user');

        $this->assertNull($this->permission(User::ROOT)->getCurrentMenu());
    }

    public function test_denied_groups_list_every_group_the_user_cannot_reach(): void {
        $this->useMenuFixtures('authority tabbed');
        $this->grantUser(self::REGULAR, ['user' => ['query' => true], 'widget' => ['query' => true], 'widget/{widget_id}/part' => ['query' => true]]);

        $denied = $this->permission(self::REGULAR)->getDeniedGroups();

        $this->assertContains('group', $denied);
        $this->assertContains('widget/{widget_id}/note', $denied);
        $this->assertNotContains('user', $denied);
        $this->assertNotContains('widget/{widget_id}/part', $denied);
        $this->assertNotContains('user/insert', $denied);
        $this->assertNotContains('preference', $denied);
    }

    public function test_an_admin_is_only_denied_the_system_groups(): void {
        $this->useMenuFixtures('authority tabbed');

        $this->assertSame(['console'], $this->permission(self::ADMIN)->getDeniedGroups());
        $this->assertSame([], $this->permission(User::ROOT)->getDeniedGroups());
    }

    public function test_a_link_to_a_denied_group_is_not_linkable_whatever_the_parameter_names(): void {
        $this->useMenuFixtures('authority tabbed');
        $this->grantUser(self::REGULAR, ['widget' => ['query' => true], 'widget/{widget_id}/part' => ['query' => true]]);

        $permission = $this->permission(self::REGULAR);

        $this->assertFalse($permission->linkable('widget/{id}/note'));
        $this->assertFalse($permission->linkable('group?role={id}'));
        $this->assertTrue($permission->linkable('widget/{id}/part'));
        $this->assertTrue($permission->linkable('widget'));
        $this->assertTrue($permission->linkable('somewhere/else'));
    }

    public function test_menu_nodes_only_carry_the_ranked_entries(): void {
        $nodes = $this->permission(User::ROOT)->getMenuNodes();

        $this->assertArrayHasKey('user', $nodes);
        $this->assertArrayNotHasKey('user/insert', $nodes);
    }

    public function test_menu_nodes_hide_the_resources_the_user_cannot_reach(): void {
        $this->grantUser(self::REGULAR, ['user' => ['query' => true]]);

        $nodes = $this->permission(self::REGULAR)->getMenuNodes();

        $this->assertArrayHasKey('user', $nodes);
        $this->assertArrayHasKey('preference', $nodes);
        $this->assertArrayHasKey('system', $nodes);
        $this->assertArrayNotHasKey('group', $nodes);
        $this->assertArrayNotHasKey('console', $nodes);
    }

    public function test_an_earlier_package_overrides_the_menu_node(): void {
        $this->override();

        $nodes = $this->permission(User::ROOT)->getMenuNodes();

        $this->assertSame('override-icon', $nodes['user']['icon']);
        $this->assertSame(100, $nodes['user']['ranking']);
        $this->assertSame('Accounts', $nodes['user']['title']);
    }

    public function test_an_earlier_package_overrides_the_menu_translation(): void {
        $this->override();

        $nodes = $this->permission(User::ROOT)->getMenuNodes();

        $this->assertSame('Teams', $nodes['group']['title']);
    }

    public function test_menu_nodes_carry_the_blank_flag(): void {
        $this->useMenus('base');

        $nodes = $this->permission(User::ROOT)->getMenuNodes();

        $this->assertArrayHasKey('drive', $nodes);
        $this->assertTrue($nodes['drive']['blank']);
        $this->assertFalse($nodes['user']['blank']);
    }

}

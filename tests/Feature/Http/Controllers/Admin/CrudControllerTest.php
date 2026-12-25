<?php //>

namespace Tests\Feature\Http\Controllers\Admin;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Columns\Presentation;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\User;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Services\PreferenceService;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\DriveGadget;
use Tests\Stubs\DriveGadgetController;
use Tests\Stubs\FixedOrderWidgetController;
use Tests\Stubs\Gadget;
use Tests\Stubs\GadgetController;
use Tests\Stubs\Gizmo;
use Tests\Stubs\GizmoController;
use Tests\Stubs\ImportingWidgetController;
use Tests\Stubs\MountedWidgetController;
use Tests\Stubs\MovableTrinketController;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Trinket;
use Tests\Stubs\TrinketController;
use Tests\Stubs\Widget;
use Tests\Stubs\WidgetController;

class CrudControllerTest extends FeatureTestCase {

    private string $token;

    /**
     * @param Router $router
     */
    protected function defineRoutes($router): void {
        $router->middleware(['envelope-api', 'user-api'])
            ->prefix('admin')
            ->group(function (): void {
                Route::prefix('widget')->group(fn () => ActionRoutes::scan(WidgetController::class));
                Route::prefix('widget/{widget_id}/trinket')->group(fn () => ActionRoutes::scan(TrinketController::class));
                Route::prefix('gizmo')->group(fn () => ActionRoutes::scan(GizmoController::class));
                Route::prefix('gadget')->group(fn () => ActionRoutes::scan(GadgetController::class));
                Route::prefix('drive-gadget')->group(fn () => ActionRoutes::scan(DriveGadgetController::class));
            });
    }

    protected function setUp(): void {
        parent::setUp();

        $this->useMenuFixtures('crud');

        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), ['title' => Definition::text()]));

        $this->token = UserFactory::new()->createOne(['id' => User::ROOT])->createToken();
    }

    /**
     * @param array<string, mixed> $input
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function admin(string $uri, array $input = []): TestResponse {
        return $this->withToken($this->token)->postJson($uri, $input);
    }

    private function widget(string $title): Widget {
        return Widget::forceCreate(['title' => $title]);
    }

    public function test_the_list_response_carries_every_section(): void {
        $widget = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'a1', 'widget_id' => $widget->id]);

        $response = $this->admin('admin/widget');

        $response->assertJsonPath('data.title', 'Widgets');
        $response->assertJsonPath('data.subtitle', null);
        $response->assertJsonPath('data.breadcrumbs', [['label' => null, 'path' => 'widget', 'title' => 'Widgets']]);
        $response->assertJsonPath('data.rows.0.title', 'Alpha');
        $response->assertJsonPath('data.rows.0.trinkets_count', 1);
        $response->assertJsonPath('data.rows.0.actions', ['edit', 'copy', 'delete', 'log']);
        $response->assertJsonPath('data.pagination', ['page' => 1, 'size' => 10, 'total' => 1]);
        $response->assertJsonPath('data.columns.0.name', 'title');
        $response->assertJsonPath('data.actions.page.0.type', 'new');
        $response->assertJsonPath('data.actions.row.0.type', 'edit');
    }

    public function test_the_default_actions_offer_copy_and_export_when_the_menu_has_their_nodes(): void {
        $this->widget('Alpha');

        $response = $this->admin('admin/widget');

        $this->assertSame(['new', 'delete', 'sort', 'export', 'import'], array_column($response->json('data.actions.page'), 'type'));
        $response->assertJsonPath('data.actions.page.4.url', 'widget/import');
        $this->assertSame(['edit', 'copy', 'delete', 'log'], array_column($response->json('data.actions.row'), 'type'));
    }

    public function test_the_default_actions_leave_out_copy_and_export_without_their_menu_nodes(): void {
        Gadget::forceCreate(['title' => 'Alpha']);

        $response = $this->admin('admin/gadget');

        $this->assertSame(['export', 'import'], array_column($response->json('data.actions.page'), 'type'));
        $this->assertSame([], array_column($response->json('data.actions.row'), 'type'));
        $response->assertJsonPath('data.rows.0.actions', []);
    }

    public function test_the_title_falls_back_to_null_without_a_reachable_menu(): void {
        $token = UserFactory::new()->createOne(['id' => 20000])->createToken();
        $response = $this->withToken($token)->postJson('admin/widget');

        $response->assertJsonPath('data.title', null);
        $response->assertJsonPath('data.breadcrumbs', []);
    }

    public function test_an_aggregate_column_carries_the_derived_menu_path(): void {
        $this->widget('Alpha');

        $response = $this->admin('admin/widget');

        $this->assertSame('widget/{id}/trinket', array_column($response->json('data.columns'), 'path', 'name')['trinkets_count']);
    }

    public function test_an_aggregate_column_has_no_path_when_the_menu_lacks_it(): void {
        $this->useMenuFixtures('authority');
        $this->widget('Alpha');

        $response = $this->admin('admin/widget');

        $this->assertNull(array_column($response->json('data.columns'), 'path', 'name')['trinkets_count']);
    }

    public function test_the_default_sorting_is_applied(): void {
        $first = $this->widget('Alpha');
        $second = $this->widget('Beta');

        $first->ranking = 10;
        $second->ranking = 20;

        $first->save();
        $second->save();

        $response = $this->admin('admin/widget');

        $this->assertSame(['Beta', 'Alpha'], array_column($response->json('data.rows'), 'title'));
    }

    public function test_the_default_sorting_falls_back_to_id_without_a_declared_ranking(): void {
        Gadget::forceCreate(['id' => 2, 'title' => 'Beta']);
        Gadget::forceCreate(['id' => 1, 'title' => 'Alpha']);

        $response = $this->admin('admin/gadget');

        $this->assertSame(['Alpha', 'Beta'], array_column($response->json('data.rows'), 'title'));
    }

    public function test_the_default_sorting_can_follow_a_differently_named_ranking_field(): void {
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget', ranking: 'amount')));

        $widget = $this->widget('Alpha');
        Trinket::forceCreate(['label' => 'first', 'widget_id' => $widget->id, 'amount' => 20]);
        Trinket::forceCreate(['label' => 'second', 'widget_id' => $widget->id, 'amount' => 10]);

        $response = $this->admin("admin/widget/{$widget->id}/trinket");

        $this->assertSame(['second', 'first'], array_column($response->json('data.rows'), 'label'));
    }

    public function test_a_nested_trinket_row_carries_its_widget_foreign_key(): void {
        $widget = $this->widget('Alpha');
        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $widget->id]);

        $response = $this->admin("admin/widget/{$widget->id}/trinket");

        $this->assertSame($widget->id, $response->json('data.rows.0.widget_id'));
    }

    public function test_updates_derive_from_the_declared_definitions_when_not_overridden(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget', ranking: 'ranking'), [
            'id' => Definition::integer(),
            'title' => Definition::text(),
            'ranking' => Definition::integer(),
            'creator_id' => Definition::integer(),
            'create_time' => Definition::dateTime()
        ]));

        $this->admin('admin/gadget/insert', ['title' => 'Created'])->assertJsonPath('success', true);

        $names = array_column($this->admin('admin/gadget/new')->json('data.columns'), 'name');

        $this->assertSame(['title'], $names);
    }

    public function test_listing_derives_from_updates_but_excludes_sensitive_or_custom_columns(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            'id' => Definition::integer(),
            'title' => Definition::text(),
            'permissions' => Definition::json('permissions'),
            'password' => Definition::text(Presentation::Password),
            'creator_id' => Definition::integer(),
            'create_time' => Definition::dateTime()
        ]));

        $listNames = array_column($this->admin('admin/gadget')->json('data.columns'), 'name');
        $newNames = array_column($this->admin('admin/gadget/new')->json('data.columns'), 'name');

        $this->assertSame(['title'], $listNames);
        $this->assertSame(['title', 'permissions', 'password'], $newNames);
    }

    public function test_a_json_column_without_a_presentation_is_hidden_from_both_the_list_and_the_form(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            'id' => Definition::integer(),
            'title' => Definition::text(),
            'unrenderable' => Definition::json(),
            'attachments' => Definition::json(Presentation::Plain),
            'creator_id' => Definition::integer(),
            'create_time' => Definition::dateTime()
        ]));

        $listNames = array_column($this->admin('admin/gadget')->json('data.columns'), 'name');
        $newNames = array_column($this->admin('admin/gadget/new')->json('data.columns'), 'name');

        $this->assertSame(['title', 'attachments'], $listNames);
        $this->assertSame(['title', 'attachments'], $newNames);
    }

    public function test_the_auto_derived_listing_omits_the_enable_and_disable_columns_when_arrangeable(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget', enable: 'enable_time', disable: 'disable_time'), [
            'id' => Definition::integer(),
            'title' => Definition::text(),
            'enable_time' => Definition::dateTime(),
            'disable_time' => Definition::dateTime(),
            'creator_id' => Definition::integer(),
            'create_time' => Definition::dateTime()
        ]));

        $listNames = array_column($this->admin('admin/gadget')->json('data.columns'), 'name');
        $newNames = array_column($this->admin('admin/gadget/new')->json('data.columns'), 'name');

        $this->assertSame(['title'], $listNames);
        $this->assertSame(['title', 'enable_time', 'disable_time'], $newNames);
    }

    public function test_the_auto_derived_listing_joins_a_foreign_key_into_its_related_title(): void {
        $widget = $this->widget('Alpha');

        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            'id' => Definition::integer(),
            'title' => Definition::text(),
            'widget_id' => Definition::integer(),
            'creator_id' => Definition::integer(),
            'create_time' => Definition::dateTime()
        ]));

        Gadget::forceCreate(['title' => 'Beta', 'widget_id' => $widget->id]);

        $listResponse = $this->admin('admin/gadget');
        $listNames = array_column($listResponse->json('data.columns'), 'name');
        $newNames = array_column($this->admin('admin/gadget/new')->json('data.columns'), 'name');

        $this->assertSame(['title', 'widget_title'], $listNames);
        $this->assertSame('widget_id', $listResponse->json('data.columns.1.replaces'));
        $this->assertSame(['title', 'widget_id'], $newNames);
        $this->assertSame('Alpha', $listResponse->json('data.rows.0.widget_title'));
    }

    public function test_the_auto_derived_listing_keeps_a_foreign_key_without_a_belongs_to_relation(): void {
        app(MetadataRegistry::class)->register(DriveGadget::class, new StubDeclaration(new Metadata('drive-gadget'), [
            'title' => Definition::text(),
            'widget_id' => Definition::integer()
        ]));

        $this->assertSame(['title', 'widget_id'], array_column($this->admin('admin/drive-gadget')->json('data.columns'), 'name'));
    }

    public function test_reading_a_row_of_an_undeclared_model_reports_the_undeclared_model(): void {
        $gadget = DriveGadget::forceCreate(['title' => 'Alpha']);

        $this->admin("admin/drive-gadget/{$gadget->id}")->assertJson(['success' => false, 'code' => 500, 'error' => 'undeclared-model']);
    }

    public function test_the_page_size_defaults_to_ten_and_zero_means_everything(): void {
        foreach (range(1, 12) as $index) {
            $this->widget("W{$index}");
        }

        $this->assertCount(10, $this->admin('admin/widget')->json('data.rows'));
        $this->assertCount(12, $this->admin('admin/widget', ['size' => 0])->json('data.rows'));
        $this->assertCount(12, $this->admin('admin/widget', ['size' => 'abc'])->json('data.rows'));
    }

    public function test_the_page_size_falls_back_to_the_users_list_size_preference(): void {
        app(PreferenceService::class)->save(User::findOrFail(User::ROOT), ['listSize' => 5], false);

        foreach (range(1, 12) as $index) {
            $this->widget("W{$index}");
        }

        $this->assertCount(5, $this->admin('admin/widget')->json('data.rows'));
        $this->assertCount(3, $this->admin('admin/widget', ['size' => 3])->json('data.rows'));
    }

    public function test_the_list_response_carries_the_users_column_preference_for_the_route(): void {
        app(PreferenceService::class)->save(User::findOrFail(User::ROOT), ['column:widget' => ['title']], false);

        $this->widget('Alpha');

        $this->admin('admin/widget')->assertJsonPath('data.preference', ['title']);
    }

    public function test_the_list_response_preference_is_null_without_a_saved_value(): void {
        $this->widget('Alpha');

        $this->admin('admin/widget')->assertJsonPath('data.preference', null);
    }

    public function test_the_list_offers_the_update_columns_but_marks_only_the_list_columns_as_default(): void {
        $this->widget('Alpha');

        $columns = $this->admin('admin/widget')->json('data.columns');

        $this->assertSame(['title', 'trinkets_count', 'enable_time'], array_column($columns, 'name'));
        $this->assertSame([true, true, false], array_column($columns, 'default'));
    }

    public function test_the_get_and_new_responses_carry_the_form_preference_under_the_edit_key(): void {
        app(PreferenceService::class)->save(User::findOrFail(User::ROOT), ['column:widget-edit' => ['enable_time', 'title']], false);

        $widget = $this->widget('Alpha');

        $this->admin("admin/widget/{$widget->id}")->assertJsonPath('data.preference', ['enable_time', 'title']);
        $this->admin('admin/widget/new')->assertJsonPath('data.preference', ['enable_time', 'title']);
    }

    public function test_the_get_and_new_responses_ignore_the_column_preference_of_the_list(): void {
        app(PreferenceService::class)->save(User::findOrFail(User::ROOT), ['column:widget' => ['enable_time', 'title']], false);

        $widget = $this->widget('Alpha');

        $this->admin("admin/widget/{$widget->id}")->assertJsonPath('data.preference', null);
        $this->admin('admin/widget/new')->assertJsonPath('data.preference', null);
    }

    public function test_a_nested_get_and_new_read_the_hyphenated_preference_key(): void {
        $alpha = $this->widget('Alpha');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        app(PreferenceService::class)->save(User::findOrFail(User::ROOT), ['column:widget-trinket-edit' => ['amount', 'label']], false);

        $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}")->assertJsonPath('data.preference', ['amount', 'label']);
        $this->admin("admin/widget/{$alpha->id}/trinket/new")->assertJsonPath('data.preference', ['amount', 'label']);
    }

    public function test_the_get_and_new_responses_offer_the_update_columns_to_order(): void {
        $alpha = $this->widget('Alpha');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $this->admin("admin/widget/{$alpha->id}")->assertJsonPath('data.orderable', ['title', 'secret', 'enable_time']);
        $this->admin('admin/widget/new')->assertJsonPath('data.orderable', ['title', 'secret', 'enable_time']);
        $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}")->assertJsonPath('data.orderable', ['label', 'amount', 'ranking']);
    }

    public function test_the_get_response_carries_the_row_and_its_columns(): void {
        $widget = $this->widget('Alpha');

        $response = $this->admin("admin/widget/{$widget->id}");

        $response->assertJsonPath('data.title', 'Widget');
        $response->assertJsonPath('data.subtitle', 'Alpha');
        $response->assertJsonPath('data.data.title', 'Alpha');
        $response->assertJsonPath('data.actions.1.type', 'update');
        $response->assertJsonPath('data.actions.1.url', 'widget/{id}/update');
    }

    public function test_the_get_response_appends_the_auditings_readonly_in_the_other_section(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            ...Definitions::primaryKey(),
            'title' => Definition::text(),
            ...Definitions::auditings()
        ]));

        $gadget = Gadget::forceCreate(['title' => 'Alpha']);

        Gadget::query()->whereKey($gadget->id)->update(['creator_id' => User::ROOT, 'updater_id' => User::ROOT]);

        $username = User::findOrFail(User::ROOT)->username;

        $response = $this->admin("admin/gadget/{$gadget->id}");
        $columns = array_column($response->json('data.columns'), null, 'name');

        $this->assertSame(['title', 'creator', 'create_time', 'updater', 'update_time'], array_keys($columns));

        foreach (['creator', 'create_time', 'updater', 'update_time'] as $name) {
            $this->assertSame('other', $columns[$name]['section'], $name);
            $this->assertTrue($columns[$name]['readonly'], $name);
            $this->assertFalse($columns[$name]['writable'], $name);
        }

        $this->assertSame('plain', $columns['creator']['presentation']);
        $this->assertNull($columns['creator']['options']);
        $response->assertJsonPath('data.data.creator', $username);
        $response->assertJsonPath('data.data.updater', $username);
    }

    public function test_the_get_response_appends_only_the_declared_auditings(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            'title' => Definition::text(),
            ...Definitions::auditings(false)
        ]));

        $gadget = Gadget::forceCreate(['title' => 'Alpha']);

        $names = array_column($this->admin("admin/gadget/{$gadget->id}")->json('data.columns'), 'name');

        $this->assertSame(['title', 'creator', 'create_time'], $names);
    }

    public function test_the_get_response_appends_the_auditings_after_custom_updates(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), Definitions::auditings()));

        $widget = $this->widget('Alpha');

        $names = array_column($this->admin("admin/widget/{$widget->id}")->json('data.columns'), 'name');

        $this->assertSame(['title', 'secret', 'enable_time', 'creator', 'create_time', 'updater', 'update_time'], $names);
    }

    public function test_the_new_response_and_saving_leave_out_the_auditings(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            'title' => Definition::text(),
            ...Definitions::auditings()
        ]));

        $gadget = Gadget::forceCreate(['title' => 'Alpha']);
        $created = $gadget->refresh()->create_time->format('Y');

        $names = array_column($this->admin('admin/gadget/new')->json('data.columns'), 'name');

        $this->admin("admin/gadget/{$gadget->id}/update", ['title' => 'Beta', 'creator' => 'someone', 'creator_id' => 999, 'create_time' => '2000-01-01 00:00:00'])->assertJsonPath('success', true);

        $this->assertSame(['title'], $names);
        $this->assertSame('Beta', $gadget->refresh()->title);
        $this->assertNotSame(999, $gadget->creator_id);
        $this->assertSame($created, $gadget->create_time->format('Y'));
    }

    public function test_the_new_response_fills_every_column_with_null(): void {
        $response = $this->admin('admin/widget/new');

        $response->assertJsonPath('data.title', 'New Widget');
        $response->assertJsonPath('data.data.title', null);
        $response->assertJsonPath('data.data.secret', null);
        $response->assertJsonPath('data.actions.1.type', 'insert');
    }

    public function test_insert_creates_the_row_and_writes_an_audit_entry(): void {
        $response = $this->admin('admin/widget/insert', ['title' => 'Created', 'secret' => null, 'enable_time' => null]);

        $id = $response->json('data.id');

        $this->assertNotNull($id);
        $this->assertSame('Created', Widget::query()->findOrFail(intval($id))->title);
        $this->assertSame(1, ManipulationLog::query()->where('data_type', 'stub_widget')->count());
    }

    public function test_a_missing_key_is_a_validation_error(): void {
        $response = $this->admin('admin/widget/insert', ['title' => 'Created']);

        $response->assertJson(['success' => false, 'code' => 422, 'error' => 'validation-failed']);
        $this->assertArrayHasKey('secret', $response->json('fields'));
    }

    public function test_nothing_is_written_when_the_action_fails(): void {
        $response = $this->admin('admin/widget/insert', ['title' => null, 'secret' => null, 'enable_time' => null]);

        $response->assertJson(['success' => false, 'code' => 422, 'error' => 'validation-failed']);
        $this->assertSame(0, Widget::query()->count());
        $this->assertSame(0, ManipulationLog::query()->where('data_type', 'stub_widget')->count());
    }

    public function test_update_writes_only_the_declared_columns(): void {
        $widget = Widget::forceCreate(['title' => 'Alpha', 'ranking' => 3]);

        $this->admin("admin/widget/{$widget->id}/update", ['title' => 'Renamed', 'secret' => 'hidden', 'enable_time' => null, 'ranking' => 99]);

        $widget->refresh();

        $this->assertSame('Renamed', $widget->title);
        $this->assertSame('hidden', $widget->secret);
        $this->assertSame(3, $widget->ranking);
    }

    public function test_delete_removes_the_rows_and_reports_the_identifiers(): void {
        $first = $this->widget('Alpha');
        $second = $this->widget('Beta');

        $response = $this->admin('admin/widget/delete', ['id' => [$first->id, $second->id, $first->id]]);

        $this->assertSame([$first->id, $second->id], $response->json('data.id'));
        $this->assertSame(0, Widget::query()->count());
    }

    public function test_delete_refuses_when_an_identifier_is_unknown(): void {
        $widget = $this->widget('Alpha');

        $response = $this->admin('admin/widget/delete', ['id' => [$widget->id, 999999]]);

        $response->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
        $this->assertSame(1, Widget::query()->count());
    }

    public function test_delete_refuses_a_nested_array_identifier(): void {
        $widget = $this->widget('Alpha');

        $response = $this->admin('admin/widget/delete', ['id' => [[$widget->id], $widget->id]]);

        $response->assertJson(['success' => false, 'code' => 422, 'error' => 'validation-failed', 'fields' => ['id' => ['array']]]);
        $this->assertSame(1, Widget::query()->count());
    }

    public function test_delete_accepts_an_empty_selection(): void {
        $response = $this->admin('admin/widget/delete', ['id' => []]);

        $this->assertSame([], $response->json('data.id'));
    }

    public function test_a_nested_list_is_scoped_to_its_parent(): void {
        $alpha = $this->widget('Alpha');
        $beta = $this->widget('Beta');

        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);
        Trinket::forceCreate(['label' => 'theirs', 'widget_id' => $beta->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/trinket");

        $this->assertSame(['mine'], array_column($response->json('data.rows'), 'label'));
        $response->assertJsonPath('data.subtitle', 'Alpha');
        $response->assertJsonPath('data.context.widget_id', strval($alpha->id));
    }

    public function test_a_nested_lists_column_preference_uses_a_hyphenated_key(): void {
        $alpha = $this->widget('Alpha');

        app(PreferenceService::class)->save(User::findOrFail(User::ROOT), ['column:widget-trinket' => ['label']], false);

        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $this->admin("admin/widget/{$alpha->id}/trinket")->assertJsonPath('data.preference', ['label']);
    }

    public function test_a_nested_breadcrumb_renders_the_parent_path(): void {
        $alpha = $this->widget('Alpha');

        $response = $this->admin("admin/widget/{$alpha->id}/trinket");

        $this->assertSame([
            ['label' => null, 'path' => 'widget', 'title' => 'Widgets'],
            ['label' => 'Alpha', 'path' => "widget/{$alpha->id}/trinket", 'title' => 'Trinkets']
        ], $response->json('data.breadcrumbs'));
    }

    public function test_a_nested_get_reads_its_own_record(): void {
        $alpha = $this->widget('Alpha');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}");

        $response->assertJsonPath('data.subtitle', 'mine');
        $response->assertJsonPath('data.data.label', 'mine');
    }

    public function test_a_nested_update_writes_its_own_record(): void {
        $alpha = $this->widget('Alpha');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}/update", ['label' => 'renamed', 'amount' => null]);

        $this->assertSame('renamed', $trinket->refresh()->label);
    }

    public function test_a_movable_controller_lets_a_nested_update_move_the_row_to_another_parent(): void {
        Route::middleware(['envelope-api', 'user-api'])->prefix('admin/widget/{widget_id}/movable-trinket')->group(fn () => ActionRoutes::scan(MovableTrinketController::class));

        $alpha = $this->widget('Alpha');
        $beta = $this->widget('Beta');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $this->admin("admin/widget/{$alpha->id}/movable-trinket/{$trinket->id}/update", ['label' => 'moved', 'amount' => null, 'widget_id' => strval($beta->id)])->assertJsonPath('success', true);

        $this->assertSame($beta->id, $trinket->refresh()->widget_id);
    }

    public function test_a_nested_get_cannot_reach_another_parent(): void {
        $alpha = $this->widget('Alpha');
        $beta = $this->widget('Beta');

        $trinket = Trinket::forceCreate(['label' => 'theirs', 'widget_id' => $beta->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}");

        $response->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
    }

    public function test_a_nested_insert_takes_the_parent_from_the_route(): void {
        $alpha = $this->widget('Alpha');

        $response = $this->admin("admin/widget/{$alpha->id}/trinket/insert", ['label' => 'mine', 'amount' => null, 'widget_id' => 999999]);

        $this->assertSame($alpha->id, Trinket::query()->findOrFail(intval($response->json('data.id')))->widget_id);
    }

    public function test_a_readonly_column_is_not_writable_on_update(): void {
        $alpha = $this->widget('Alpha');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);
        $ranking = $trinket->refresh()->ranking;

        $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}/update", ['label' => 'mine', 'amount' => null, 'ranking' => 9999]);

        $this->assertSame($ranking, $trinket->refresh()->ranking);
    }

    public function test_a_row_action_is_hidden_when_its_condition_fails(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'locked', 'widget_id' => $alpha->id]);
        Trinket::forceCreate(['label' => 'open', 'widget_id' => $alpha->id]);

        $rows = $this->admin("admin/widget/{$alpha->id}/trinket")->json('data.rows');
        $actions = array_combine(array_column($rows, 'label'), array_column($rows, 'actions'));

        $this->assertSame(['edit', 'copy'], $actions['locked']);
        $this->assertSame(['edit', 'copy', 'delete'], $actions['open']);
    }

    public function test_a_guard_refuses_the_whole_delete_before_anything_is_removed(): void {
        $alpha = $this->widget('Alpha');

        $locked = Trinket::forceCreate(['label' => 'locked', 'widget_id' => $alpha->id]);
        $open = Trinket::forceCreate(['label' => 'open', 'widget_id' => $alpha->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/trinket/delete", ['id' => [$open->id, $locked->id]]);

        $response->assertJson(['success' => false, 'code' => 403, 'error' => 'permission-denied']);
        $this->assertSame(2, Trinket::query()->count());
    }

    public function test_copy_duplicates_the_row_and_its_declared_children(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'a', 'widget_id' => $alpha->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/copy");
        $copy = intval($response->json('data.id'));

        $response->assertJsonPath('success', true);
        $this->assertNotSame($alpha->id, $copy);
        $this->assertSame('Alpha', Widget::query()->findOrFail($copy)->title);
        $this->assertSame(1, Trinket::query()->where('widget_id', $copy)->count());
    }

    public function test_a_nested_copy_duplicates_its_own_record(): void {
        $alpha = $this->widget('Alpha');
        $trinket = Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/trinket/{$trinket->id}/copy");
        $copy = Trinket::query()->findOrFail(intval($response->json('data.id')));

        $this->assertNotSame($trinket->id, $copy->id);
        $this->assertSame('mine', $copy->label);
        $this->assertSame($alpha->id, $copy->widget_id);
    }

    public function test_a_guard_refusing_a_child_rolls_back_the_whole_copy(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'locked', 'widget_id' => $alpha->id]);

        $response = $this->admin("admin/widget/{$alpha->id}/copy");

        $response->assertJson(['success' => false, 'code' => 403, 'error' => 'permission-denied']);
        $this->assertSame(1, Widget::query()->count());
        $this->assertSame(1, Trinket::query()->count());
    }

    public function test_the_sort_listing_is_mounted_and_reachable(): void {
        $alpha = $this->widget('Alpha');
        $beta = $this->widget('Beta');

        $rows = $this->admin('admin/widget/sort')->json('data.rows');

        $this->assertSame([$alpha->id, $beta->id], array_column($rows, 'id'));
        $this->assertSame(['Alpha', 'Beta'], array_column($rows, 'title'));
    }

    public function test_sort_save_persists_the_requested_order(): void {
        $alpha = $this->widget('Alpha');
        $beta = $this->widget('Beta');

        $response = $this->admin('admin/widget/sort/save', ['order' => [$beta->id, $alpha->id]]);

        $response->assertJsonPath('success', true);
        $this->assertLessThan($alpha->refresh()->ranking, $beta->refresh()->ranking);
    }

    public function test_a_descending_default_sorting_puts_the_highest_ranking_first_on_the_sort_page(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', ranking: 'ranking')));

        $alpha = Widget::forceCreate(['title' => 'Alpha', 'ranking' => 10]);
        $beta = Widget::forceCreate(['title' => 'Beta', 'ranking' => 20]);

        $this->assertSame(['Beta', 'Alpha'], array_column($this->admin('admin/widget/sort')->json('data.rows'), 'title'));

        $this->admin('admin/widget/sort/save', ['order' => [$alpha->id, $beta->id]])->assertJsonPath('success', true);

        $this->assertGreaterThan($beta->refresh()->ranking, $alpha->refresh()->ranking);
    }

    public function test_both_sort_endpoints_are_hidden_when_the_resource_is_not_sortable(): void {
        $this->admin('admin/gizmo/sort')->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
        $this->admin('admin/gizmo/sort/save', ['order' => []])->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
    }

    public function test_the_sort_action_carries_its_translated_title_and_url(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $actions = $this->admin("admin/widget/{$alpha->id}/trinket")->json('data.actions.page');
        $sort = array_values(array_filter($actions, fn (array $action): bool => $action['type'] === 'sort'))[0];

        $this->assertSame('Sort', $sort['title']);
        $this->assertSame('widget/{widget_id}/trinket/sort', $sort['url']);
        $this->assertArrayNotHasKey('confirm', $sort);
    }

    public function test_the_arrange_listing_reports_the_enabled_state_and_sortable_flag(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', enable: 'enable_time', disable: 'disable_time')));

        $alpha = $this->widget('Alpha');
        $alpha->enable_time = now()->subDay();
        $alpha->save();

        $this->widget('Beta');

        $response = $this->admin('admin/widget/arrange');
        $rows = $response->json('data.rows');

        $this->assertSame(['Alpha', 'Beta'], array_column($rows, 'title'));
        $this->assertSame([true, false], array_column($rows, 'enabled'));
        $this->assertTrue($response->json('data.sortable'));
    }

    public function test_arrange_save_enables_the_requested_rows_and_disables_the_rest(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', enable: 'enable_time', disable: 'disable_time')));

        $alpha = $this->widget('Alpha');
        $alpha->enable_time = now()->subDay();
        $alpha->save();

        $beta = $this->widget('Beta');

        $response = $this->admin('admin/widget/arrange/save', ['enabled' => [$beta->id]]);

        $response->assertJsonPath('success', true);
        $this->assertNotNull($alpha->refresh()->disable_time);
        $this->assertNotNull($beta->refresh()->enable_time);
        $this->assertNull($beta->refresh()->disable_time);
    }

    public function test_the_list_leaves_out_the_sort_and_arrange_actions_the_controller_turns_off(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', enable: 'enable_time', disable: 'disable_time')));

        Route::middleware(['envelope-api', 'user-api'])->prefix('admin/widget')->group(fn () => ActionRoutes::scan(FixedOrderWidgetController::class));

        $response = $this->admin('admin/widget');
        $types = array_column($response->json('data.actions.page'), 'type');

        $this->assertNotContains('sort', $types);
        $this->assertNotContains('arrange', $types);
        $this->assertSame([], $response->json('data.features'));
    }

    public function test_the_list_offers_sort_and_arrange_when_the_controller_allows_them(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', enable: 'enable_time', disable: 'disable_time')));

        $response = $this->admin('admin/widget');
        $types = array_column($response->json('data.actions.page'), 'type');

        $this->assertContains('sort', $types);
        $this->assertContains('arrange', $types);
        $this->assertContains('arrange', $response->json('data.features'));
    }

    public function test_both_arrange_endpoints_are_hidden_when_the_resource_is_not_arrangeable(): void {
        $this->admin('admin/gizmo/arrange')->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
        $this->admin('admin/gizmo/arrange/save', ['enabled' => []])->assertJson(['success' => false, 'code' => 404, 'error' => 'data-not-found']);
    }

    public function test_import_template_falls_back_to_the_insert_columns(): void {
        $response = $this->admin('admin/widget/import/template');

        $response->assertJsonPath('data.title', 'Widget Import Template');
        $this->assertSame(['title', 'secret', 'enable_time'], array_column($response->json('data.columns'), 'name'));
        $response->assertJsonPath('data.rows', []);
    }

    public function test_declared_imports_replace_the_insert_columns(): void {
        Route::middleware(['envelope-api', 'user-api'])->prefix('admin/widget')->group(fn () => ActionRoutes::scan(ImportingWidgetController::class));

        $this->assertSame(['title'], array_column($this->admin('admin/widget/import/template')->json('data.columns'), 'name'));

        $response = $this->admin('admin/widget/import', ['rows' => [['row' => 2, 'values' => ['title' => 'Alpha', 'secret' => 'ignored']]]]);

        $response->assertJsonPath('data.count', 1);
        $this->assertNull(Widget::query()->sole()->secret);
    }

    public function test_the_writing_guards_cover_both_insert_and_import(): void {
        Route::middleware(['envelope-api', 'user-api'])->prefix('admin/widget')->group(fn () => ActionRoutes::scan(ImportingWidgetController::class));

        $this->admin('admin/widget/insert', ['title' => 'Forbidden', 'secret' => null, 'enable_time' => null])->assertJsonPath('fields.title', ['forbidden']);

        $this->admin('admin/widget/import', ['rows' => [['row' => 2, 'values' => ['title' => 'Forbidden']]]])
            ->assertJsonPath('rows', [['row' => 2, 'fields' => ['title' => ['forbidden']]]]);

        $this->assertSame(0, Widget::query()->count());
    }

    public function test_the_route_mount_moves_the_action_urls_without_a_mount_property(): void {
        Route::middleware(['envelope-api', 'user-api'])->prefix('admin')->group(fn () => ActionRoutes::mount('widget/{widget_id}/trinket', WidgetController::class));

        $alpha = $this->widget('Alpha');

        $response = $this->admin("admin/widget/{$alpha->id}/trinket");

        $this->assertSame(['widget/{widget_id}/trinket/{id}'], array_column(array_filter($response->json('data.actions.row'), fn (array $action): bool => $action['type'] === 'edit'), 'url'));
    }

    public function test_a_mount_moves_the_action_urls_of_the_controller(): void {
        Route::middleware(['envelope-api', 'user-api'])->prefix('admin/widget')->group(fn () => ActionRoutes::scan(MountedWidgetController::class));

        $this->widget('Alpha');

        $response = $this->admin('admin/widget');

        $this->assertSame(['widget/{widget_id}/trinket/{id}'], array_column(array_filter($response->json('data.actions.row'), fn (array $action): bool => $action['type'] === 'edit'), 'url'));
    }

    public function test_import_inserts_every_row(): void {
        $response = $this->admin('admin/widget/import', ['rows' => [
            ['row' => 2, 'values' => ['title' => 'Alpha']],
            ['row' => 3, 'values' => ['title' => 'Beta', 'enable_time' => '2026-01-02 03:04:05']]
        ]]);

        $response->assertJsonPath('data.count', 2);
        $this->assertSame(['Alpha', 'Beta'], Widget::query()->orderBy('id')->pluck('title')->all());
    }

    public function test_a_failed_import_rolls_back_every_row(): void {
        $response = $this->admin('admin/widget/import', ['rows' => [
            ['row' => 2, 'values' => ['title' => 'Alpha']],
            ['row' => 3, 'values' => ['title' => '']]
        ]]);

        $response->assertJson(['success' => false, 'code' => 422, 'error' => 'import-failed']);
        $response->assertJsonPath('rows', [['row' => 3, 'fields' => ['title' => ['required']]]]);
        $this->assertSame(0, Widget::query()->count());
    }

    public function test_a_nested_import_writes_into_the_parent_of_the_route(): void {
        $alpha = $this->widget('Alpha');

        $this->admin("admin/widget/{$alpha->id}/trinket/import", ['rows' => [['row' => 2, 'values' => ['label' => 'mine']]]])->assertJsonPath('data.count', 1);

        $this->assertSame($alpha->id, Trinket::query()->sole()->widget_id);
    }

    public function test_export_returns_the_declared_columns_only(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'a', 'widget_id' => $alpha->id]);

        $response = $this->admin('admin/widget/export');

        $response->assertJsonPath('data.title', 'Export Widgets');
        $this->assertSame(['title', 'trinkets_count'], array_column($response->json('data.columns'), 'name'));
        $response->assertJsonPath('data.rows.0.title', 'Alpha');
        $response->assertJsonPath('data.rows.0.trinkets_count', '1');
    }

    public function test_a_workbook_export_names_its_sheet_and_file(): void {
        $export = app(WidgetController::class)
            ->exporter('admin/widget', [])
            ->workbook('Widgets', 'Widgets of Alpha')
            ->export([]);

        $this->assertSame(['title' => 'Widgets of Alpha', 'sheet' => 'Widgets'], array_intersect_key($export, ['title' => true, 'sheet' => true]));
        $this->assertArrayNotHasKey('sheet', $this->admin('admin/widget/export')->json('data'));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function exportFallbackInputs(): array {
        return [
            'no requested columns' => [[]],
            'an empty requested list' => [['columns' => []]],
            'no requested column in the pool' => [['columns' => ['unknown']]]
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('exportFallbackInputs')]
    public function test_export_falls_back_to_the_list_columns(array $input): void {
        $alpha = $this->widget('Alpha');

        $names = array_column($this->admin("admin/widget/{$alpha->id}/trinket/export", $input)->json('data.columns'), 'name');

        $this->assertSame(['label', 'widget_title', 'amount'], $names);
    }

    public function test_export_outputs_the_requested_pool_columns_in_the_requested_order(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id, 'amount' => 3]);

        $response = $this->admin("admin/widget/{$alpha->id}/trinket/export", ['columns' => ['amount', 'unknown', 'label', 'ranking']]);

        $this->assertSame(['amount', 'label', 'ranking'], array_column($response->json('data.columns'), 'name'));
        $response->assertJsonPath('data.rows.0.amount', '3');
    }

    public function test_export_ignores_requested_columns_when_the_exports_are_declared(): void {
        $this->widget('Alpha');

        $names = array_column($this->admin('admin/widget/export', ['columns' => ['enable_time']])->json('data.columns'), 'name');

        $this->assertSame(['title', 'trinkets_count'], $names);
    }

    public function test_export_filters_on_an_optional_column_like_the_list_does(): void {
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget'), ['ranking' => Definition::integer()]));

        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'low', 'widget_id' => $alpha->id, 'ranking' => 1]);
        Trinket::forceCreate(['label' => 'high', 'widget_id' => $alpha->id, 'ranking' => 9]);

        $filters = ['filters' => ['ranking' => ['op' => 'between', 'from' => 5, 'to' => 10]]];

        $this->assertSame(['high'], array_column($this->admin("admin/widget/{$alpha->id}/trinket", $filters)->json('data.rows'), 'label'));
        $this->assertSame(['high'], array_column($this->admin("admin/widget/{$alpha->id}/trinket/export", $filters)->json('data.rows'), 'label'));
    }

    public function test_export_cannot_filter_on_a_hidden_column_named_in_the_exports(): void {
        Widget::forceCreate(['title' => 'Alpha', 'secret' => 'open']);
        Widget::forceCreate(['title' => 'Beta', 'secret' => 'sesame']);

        $rows = $this->admin('admin/widget/export', ['filters' => ['secret' => ['op' => 'contains', 'value' => 'sesame']]])->json('data.rows');

        $this->assertEqualsCanonicalizing(['Alpha', 'Beta'], array_column($rows, 'title'));
    }

    public function test_export_cannot_sort_by_a_hidden_column_named_in_the_exports(): void {
        Widget::forceCreate(['title' => 'Alpha', 'secret' => 'zzz']);
        Widget::forceCreate(['title' => 'Beta', 'secret' => 'aaa']);

        $ascending = $this->admin('admin/widget/export', ['sort' => [['name' => 'secret', 'direction' => 'asc']]])->json('data.rows');
        $descending = $this->admin('admin/widget/export', ['sort' => [['name' => 'secret', 'direction' => 'desc']]])->json('data.rows');

        $this->assertSame(array_column($ascending, 'title'), array_column($descending, 'title'));
    }

    public function test_an_empty_export_list_yields_no_columns(): void {
        Gadget::forceCreate(['title' => 'Alpha']);

        $response = $this->admin('admin/gadget/export');

        $response->assertJsonPath('data.columns', []);
        $response->assertJsonPath('data.rows', [[]]);
    }

    public function test_the_optionals_hook_widens_the_list_pool_without_touching_the_defaults(): void {
        app(MetadataRegistry::class)->register(Gizmo::class, new StubDeclaration(new Metadata('gizmo'), ['title' => Definition::text(), ...Definitions::auditings()]));

        Gizmo::forceCreate(['title' => 'Alpha']);

        $columns = $this->admin('admin/gizmo')->json('data.columns');

        $this->assertSame(['title', 'update_time'], array_column($columns, 'name'));
        $this->assertSame([true, false], array_column($columns, 'default'));
    }

    public function test_an_optional_column_that_cannot_be_searched_is_offered_only_when_marked(): void {
        app(MetadataRegistry::class)->register(Gizmo::class, new StubDeclaration(new Metadata('gizmo'), ['title' => Definition::text()]));

        Gizmo::forceCreate(['title' => 'Alpha']);

        $names = fn (array $column): array => array_column(
            (new class($column) extends GizmoController {

                /**
                 * @param array<string, mixed> $column
                 */
                public function __construct(private readonly array $column) {}

                protected function optionals(): array {
                    return [...parent::optionals(), $this->column];
                }

            })->exporter('admin/gizmo', [])->workbook('Gizmos', 'Gizmos')->export(['columns' => ['title', 'score']])['columns'],
            'name'
        );
        $score = ['name' => '+score', 'type' => 'integer', 'op' => null];

        $this->assertSame(['title'], $names($score));
        $this->assertSame(['title', 'score'], $names([...$score, 'optional' => true]));
    }

    public function test_the_optionals_hook_widens_the_export_pool(): void {
        app(MetadataRegistry::class)->register(Gizmo::class, new StubDeclaration(new Metadata('gizmo'), ['title' => Definition::text(), ...Definitions::auditings()]));

        Gizmo::forceCreate(['title' => 'Alpha']);

        $this->assertSame(['title'], array_column($this->admin('admin/gizmo/export')->json('data.columns'), 'name'));
        $this->assertSame(['update_time', 'title'], array_column($this->admin('admin/gizmo/export', ['columns' => ['update_time', 'title']])->json('data.columns'), 'name'));
    }

    public function test_the_export_action_carries_its_translated_title_and_url(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $actions = $this->admin("admin/widget/{$alpha->id}/trinket")->json('data.actions.page');
        $export = array_values(array_filter($actions, fn (array $action): bool => $action['type'] === 'export'))[0];

        $this->assertSame('Export', $export['title']);
        $this->assertSame('widget/{widget_id}/trinket/export', $export['url']);
        $this->assertArrayNotHasKey('confirm', $export);
    }

    public function test_the_copy_action_carries_its_translated_confirmation_and_url(): void {
        $alpha = $this->widget('Alpha');

        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $alpha->id]);

        $actions = $this->admin("admin/widget/{$alpha->id}/trinket")->json('data.actions.row');
        $copy = array_values(array_filter($actions, fn (array $action): bool => $action['type'] === 'copy'))[0];

        $this->assertSame('Copy', $copy['title']);
        $this->assertSame('Are you sure you want to copy?', $copy['confirm']);
        $this->assertSame('widget/{widget_id}/trinket/{id}/copy', $copy['url']);
    }

}

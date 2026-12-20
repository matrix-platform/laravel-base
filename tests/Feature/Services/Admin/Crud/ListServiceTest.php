<?php //>

namespace Tests\Feature\Services\Admin\Crud;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\Operation;
use MatrixPlatform\Support\Actor;
use MatrixPlatform\Support\AdminPermission;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\Gadget;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Trinket;
use Tests\Stubs\Widget;

class ListServiceTest extends FeatureTestCase {

    protected function setUp(): void {
        parent::setUp();

        $this->actAsRoot();
    }

    public function test_a_column_path_is_withheld_when_the_account_cannot_reach_its_group(): void {
        $this->useMenuFixtures('tabbed');
        $this->arrangeable();
        $this->widget('Alpha');

        $paths = function (array $permissions): array {
            app()->forgetInstance(Actor::class);
            app()->forgetInstance(AdminPermission::class);
            actor()->setUser(UserFactory::new()->createOne(['id' => 2000 + count($permissions), 'permissions' => $permissions]));

            $columns = (new ListService(Widget::class))->standalone(true)->columns([['name' => 'title', 'path' => 'widget/{id}/note'], ['name' => 'id', 'path' => 'widget/{id}/part']])->sorting(['title'])->list([])['columns'];

            return array_column($columns, 'path', 'name');
        };

        $this->assertSame(['title' => null, 'id' => 'widget/{id}/part'], $paths(['widget' => ['query' => true], 'widget/{widget_id}/part' => ['query' => true]]));
        $this->assertSame(['title' => 'widget/{id}/note', 'id' => 'widget/{id}/part'], $paths(['widget' => ['query' => true], 'widget/{widget_id}/part' => ['query' => true], 'widget/{widget_id}/note' => ['query' => true]]));
    }

    private function arrangeable(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', enable: 'enable_time', disable: 'disable_time'), [
            'title' => Definition::text()
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduled(mixed $value, string $op = 'eq'): array {
        return (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->sorting(['title'])
            ->list(['filters' => ['schedule' => ['op' => $op, 'value' => $value]]]);
    }

    private function gadgets(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget'), [
            'title' => Definition::text(),
            'widget_id' => Definition::integer()
        ]));
    }

    private function widget(string $title): Widget {
        return Widget::forceCreate(['title' => $title]);
    }

    private function widgets(): void {
        Widget::forceCreate(['title' => 'Alpha', 'enable_time' => now()->subDay()]);
        Widget::forceCreate(['title' => 'Alpine', 'enable_time' => now()->subDay(), 'disable_time' => now()->addDay()]);
        Widget::forceCreate(['title' => 'Beta']);
    }

    public function test_an_arrangeable_model_reports_the_enabled_state_and_hides_the_raw_schedule_fields(): void {
        $this->useMenuFixtures('crud');
        $this->arrangeable();

        $widget = $this->widget('Alpha');
        $widget->enable_time = now()->subDay();
        $widget->save();

        $this->widget('Beta');

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->list([]);

        $this->assertSame(['Alpha' => true, 'Beta' => false], array_column($result['rows'], 'enabled', 'title'));
        $this->assertArrayNotHasKey('enable_time', $result['rows'][0]);
        $this->assertArrayNotHasKey('disable_time', $result['rows'][0]);
        $this->assertSame(['id', 'title', 'enabled', 'actions'], array_keys($result['rows'][0]));
        $this->assertSame(['title'], array_column($result['columns'], 'name'));
        $this->assertSame(['arrange', 'schedule'], $result['features']);
    }

    public function test_an_arrangeable_model_without_the_update_permission_shows_the_switch_without_schedule(): void {
        app()->forgetScopedInstances();
        actor()->setUser(UserFactory::new()->createOne(['id' => 2000, 'permissions' => ['widget' => ['query' => true]]]));

        $this->useMenuFixtures('crud');
        $this->arrangeable();
        $this->widget('Alpha');

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->list([]);

        $this->assertSame(['arrange'], $result['features']);
        $this->assertContains('edit', array_column($result['actions']['row'], 'type'));
    }

    public function test_a_non_arrangeable_model_has_no_enabled_state_arrange_feature_or_filter(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text()]));

        $this->widget('Alpha');

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->list([]);

        $this->assertArrayNotHasKey('enabled', $result['rows'][0]);
        $this->assertSame([], $result['features']);
        $this->assertSame([], $result['filters']);
    }

    public function test_selects_adds_extra_fields_that_are_returned_in_rows(): void {
        $this->arrangeable();

        $widget = $this->widget('Alpha');
        $widget->ip = '10.0.0.1';
        $widget->save();

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->selects(['ip'])
            ->list([]);

        $this->assertSame('10.0.0.1', $result['rows'][0]['ip']);
        $this->assertSame(['title'], array_column($result['columns'], 'name'));
    }

    /**
     * @param list<string> $selects
     */
    private function listedSql(array $selects): string {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->selects($selects)
            ->list([]);

        DB::disableQueryLog();

        $this->assertSame('Alpha', $result['rows'][0]['title']);

        return strval(collect(DB::getQueryLog())->pluck('query')->last(fn (string $query): bool => str_contains($query, 'stub_widget')));
    }

    public function test_a_non_unique_sorting_is_settled_by_the_primary_key(): void {
        $this->arrangeable();

        $this->widget('Alpha');

        DB::enableQueryLog();

        (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->sorting(['title'])
            ->list([]);

        $sql = strval(collect(DB::getQueryLog())->pluck('query')->last(fn (string $query): bool => str_contains($query, 'stub_widget')));

        $this->assertStringEndsWith('order by "stub_widget"."title" asc, "stub_widget"."id" asc limit 10 offset 0', $sql);
    }

    public function test_selects_does_not_duplicate_a_field_already_in_columns(): void {
        $this->arrangeable();

        $this->widget('Alpha');

        $this->assertSame($this->listedSql([]), $this->listedSql(['title']));
    }

    public function test_an_arrangeable_model_offers_the_schedule_filter(): void {
        $this->arrangeable();

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->list([]);

        $this->assertCount(1, $result['filters']);

        $filter = $result['filters'][0];

        $this->assertSame('schedule', $filter['name']);
        $this->assertSame('Schedule', $filter['title']);
        $this->assertSame('eq', $filter['op']);
        $this->assertSame('select', $filter['presentation']);
        $this->assertFalse($filter['sortable']);
        $this->assertFalse($filter['writable']);
        $this->assertSame(['enabled', 'disabling', 'disabled', 'enabling', 'expired'], array_column($filter['options'], 'id'));
        $this->assertSame(['Enabled', 'Ending Soon', 'Not Enabled', 'Upcoming', 'Ended'], array_column($filter['options'], 'title'));
        $this->assertSame(['title'], array_column($result['columns'], 'name'));
    }

    public function test_the_schedule_filter_narrows_the_rows_before_counting(): void {
        $this->arrangeable();
        $this->widgets();

        $enabled = $this->scheduled('enabled');
        $disabled = $this->scheduled('disabled');

        $this->assertSame(['Alpha', 'Alpine'], array_column($enabled['rows'], 'title'));
        $this->assertSame([true, true], array_column($enabled['rows'], 'enabled'));
        $this->assertSame(2, $enabled['pagination']['total']);
        $this->assertSame(['Beta'], array_column($disabled['rows'], 'title'));
        $this->assertSame([false], array_column($disabled['rows'], 'enabled'));
        $this->assertSame(1, $disabled['pagination']['total']);
        $this->assertSame(['Alpine'], array_column($this->scheduled('disabling')['rows'], 'title'));
    }

    public function test_the_schedule_filter_intersects_the_other_filters(): void {
        $this->arrangeable();
        $this->widgets();

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'title', 'op' => 'contains']])
            ->list(['filters' => ['schedule' => ['op' => 'eq', 'value' => 'disabling'], 'title' => ['op' => 'contains', 'value' => 'Al']]]);

        $this->assertSame(['Alpine'], array_column($result['rows'], 'title'));
    }

    public function test_an_empty_or_mismatched_schedule_filter_is_ignored(): void {
        $this->arrangeable();
        $this->widgets();

        $this->assertSame(3, $this->scheduled(null)['pagination']['total']);
        $this->assertSame(3, $this->scheduled('')['pagination']['total']);
        $this->assertSame(3, $this->scheduled('enabled', 'neq')['pagination']['total']);
    }

    public function test_an_unknown_schedule_value_is_refused(): void {
        $this->arrangeable();

        $this->refuses('invalid-filter-value', fn () => $this->scheduled('everything'));
        $this->refuses('invalid-filter-value', fn () => $this->scheduled(['enabled']));
    }

    public function test_the_schedule_filter_is_ignored_on_a_non_arrangeable_model(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text()]));

        $this->widgets();

        $this->assertSame(3, $this->scheduled('enabled')['pagination']['total']);
    }

    public function test_the_schedule_filter_survives_a_joined_column(): void {
        $this->arrangeable();

        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget', enable: 'enable_time', disable: 'disable_time'), [
            'title' => Definition::text(),
            'widget_id' => Definition::integer()
        ]));

        $widget = Widget::forceCreate(['title' => 'Alpha', 'enable_time' => now()->subDay()]);

        Gadget::forceCreate(['title' => 'on', 'widget_id' => $widget->id, 'enable_time' => now()->subDay()]);
        Gadget::forceCreate(['title' => 'off', 'widget_id' => $widget->id]);

        $result = (new ListService(Gadget::class))
            ->standalone(true)
            ->columns(['title', 'widget.title'])
            ->list(['filters' => ['schedule' => ['op' => 'eq', 'value' => 'enabled']]]);

        $this->assertSame(['on'], array_column($result['rows'], 'title'));
    }

    /**
     * @param list<string|array<string, mixed>> $columns
     * @param list<string|array<string, mixed>> $optionals
     * @return array<string, mixed>
     */
    private function pooled(array $columns, array $optionals, mixed $input = []): array {
        return (new ListService(Widget::class))
            ->standalone(true)
            ->columns($columns)
            ->optionals($optionals)
            ->sorting(['title'])
            ->list($input);
    }

    public function test_the_list_columns_come_first_in_their_own_order_followed_by_the_optional_columns(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        $result = $this->pooled(['title', 'count(trinkets)'], ['ip', 'title', 'enable_time']);

        $this->assertSame(['title', 'trinkets_count', 'ip', 'enable_time'], array_column($result['columns'], 'name'));
        $this->assertSame([true, true, false, false], array_column($result['columns'], 'default'));
    }

    public function test_the_list_columns_keep_their_own_order_even_when_the_optional_columns_order_them_differently(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        $result = $this->pooled(['title', 'ip'], ['enable_time', 'ip', 'disable_time', 'title']);

        $this->assertSame(['title', 'ip', 'enable_time', 'disable_time'], array_column($result['columns'], 'name'));
        $this->assertSame([true, true, false, false], array_column($result['columns'], 'default'));
    }

    public function test_a_column_on_both_sides_keeps_the_list_definition(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        $result = $this->pooled([['name' => 'title', 'title' => 'Heading']], ['*title']);

        $this->assertSame(['Heading'], array_column($result['columns'], 'title'));
        $this->assertSame([false], array_column($result['columns'], 'required'));
    }

    public function test_the_optional_columns_leave_out_what_a_list_cannot_render(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), [
            'gallery' => Definition::composite('gallery')
        ]));

        $result = $this->pooled(['title'], ['secret', '+ghost', 'payload', 'gallery', 'ip:password', 'trinket_id:hidden', 'translated:custom-editor', 'ranking']);

        $this->assertSame(['title', 'ranking'], array_column($result['columns'], 'name'));
    }

    public function test_an_optional_virtual_column_with_an_explicit_op_is_pooled_for_filtering(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        $result = $this->pooled(['title'], [
            ['name' => '+ghost', 'type' => 'text', 'op' => 'contains'],
            ['name' => '+shadow', 'type' => 'text', 'op' => null],
            ['name' => '+phantom', 'type' => 'text']
        ]);

        $this->assertSame(['title', 'ghost'], array_column($result['columns'], 'name'));
        $this->assertSame([true, false], array_column($result['columns'], 'default'));
        $this->assertSame('contains', $result['columns'][1]['op']);
    }

    public function test_a_virtual_filter_is_handed_to_its_handler(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        Widget::forceCreate(['title' => 'Alpha']);
        Widget::forceCreate(['title' => 'Beta']);

        $received = null;

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title', ['name' => '+note', 'type' => 'text', 'op' => 'contains']])
            ->filterUsing('note', function (Builder $query, array $filter) use (&$received): void {
                $received = $filter;

                $query->where('title', $filter['value']);
            })
            ->list(['filters' => ['note' => ['op' => 'contains', 'value' => 'Beta']]]);

        $this->assertSame(['Beta'], array_column($result['rows'], 'title'));
        $this->assertSame(['op' => 'contains', 'value' => 'Beta'], $received);
    }

    public function test_a_handlers_or_condition_stays_inside_the_parent(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        $mine = $this->widget('Mine');
        $theirs = $this->widget('Theirs');

        Trinket::forceCreate(['label' => 'shared', 'widget_id' => $mine->id]);
        Trinket::forceCreate(['label' => 'shared', 'widget_id' => $theirs->id]);

        $result = (new ListService(Trinket::class))
            ->params(['widget_id' => strval($mine->id)])
            ->columns(['label', ['name' => '+note', 'type' => 'text', 'op' => 'contains']])
            ->filterUsing('note', fn (Builder $query, array $filter) => $query->where('label', 'none')->orWhere('label', $filter['value']))
            ->list(['filters' => ['note' => ['op' => 'contains', 'value' => 'shared']]]);

        $this->assertSame([$mine->id], array_column($result['rows'], 'widget_id'));
    }

    public function test_a_virtual_filter_without_a_handler_is_left_out_instead_of_failing(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        Widget::forceCreate(['title' => 'Alpha']);

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title', ['name' => '+note', 'type' => 'text', 'op' => 'contains']])
            ->list(['filters' => ['note' => ['op' => 'contains', 'value' => 'x']]]);

        $this->assertSame(['Alpha'], array_column($result['rows'], 'title'));
    }

    public function test_a_handler_replaces_the_default_condition_of_a_stored_column(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        Widget::forceCreate(['title' => 'Alpha']);
        Widget::forceCreate(['title' => 'Beta']);

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'title', 'op' => 'eq']])
            ->filterUsing('title', fn (Builder $query) => $query->where('title', 'Alpha'))
            ->list(['filters' => ['title' => ['op' => 'eq', 'value' => 'Beta']]]);

        $this->assertSame(['Alpha'], array_column($result['rows'], 'title'));
    }

    public function test_an_optional_column_on_a_section_is_left_out_but_a_list_column_on_a_section_stays(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), [
            'enable_time' => Definition::dateTime(section: 'other')
        ]));

        $result = $this->pooled(['title', 'enable_time'], [['name' => 'ip', 'section' => 'seo'], 'disable_time', 'enable_time', 'title']);

        $this->assertSame(['title', 'enable_time', 'disable_time'], array_column($result['columns'], 'name'));
    }

    public function test_an_audit_column_offered_as_optional_is_pooled_despite_its_section(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), [
            'title' => Definition::text(),
            ...Definitions::auditings()
        ]));

        $this->widget('Alpha');

        $result = $this->pooled(['title'], [['name' => 'ip', 'section' => 'seo'], 'title', 'update_time']);

        $this->assertSame(['title', 'update_time'], array_column($result['columns'], 'name'));
        $this->assertSame([true, false], array_column($result['columns'], 'default'));
        $this->assertArrayHasKey('update_time', $result['rows'][0]);
    }

    public function test_a_json_column_stays_optional_once_its_presentation_is_declared(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        $result = $this->pooled(['title'], ['payload:plain', 'title']);

        $this->assertSame(['title', 'payload'], array_column($result['columns'], 'name'));
    }

    public function test_the_first_joined_list_column_of_a_relation_replaces_its_foreign_key(): void {
        $this->gadgets();

        $result = (new ListService(Gadget::class))
            ->standalone(true)
            ->columns(['widget.title', 'widget.ip', 'title'])
            ->optionals(['widget_id', 'title'])
            ->list([]);

        $this->assertSame(['widget_title', 'widget_ip', 'title'], array_column($result['columns'], 'name'));
        $this->assertSame(['widget_id', null, null], array_column($result['columns'], 'replaces'));
    }

    public function test_a_foreign_key_among_the_list_columns_is_not_replaced(): void {
        $this->gadgets();

        $result = (new ListService(Gadget::class))
            ->standalone(true)
            ->columns(['title', 'widget_id', 'widget.title'])
            ->optionals(['widget_id', 'title'])
            ->list([]);

        $this->assertSame(['title', 'widget_id', 'widget_title'], array_column($result['columns'], 'name'));
        $this->assertSame([null, null, null], array_column($result['columns'], 'replaces'));
    }

    public function test_a_nested_lists_optional_columns_leave_out_the_parents_foreign_key(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        $widget = $this->widget('Alpha');
        Trinket::forceCreate(['label' => 'mine', 'widget_id' => $widget->id]);

        $result = (new ListService(Trinket::class))
            ->params(['widget_id' => strval($widget->id)])
            ->columns(['label'])
            ->optionals(['widget_id', 'label', 'amount'])
            ->list([]);

        $this->assertSame(['label', 'amount'], array_column($result['columns'], 'name'));
        $this->assertSame($widget->id, $result['rows'][0]['widget_id']);
    }

    public function test_a_nested_lists_foreign_key_stays_when_it_is_a_list_column(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        $widget = $this->widget('Alpha');

        $result = (new ListService(Trinket::class))
            ->params(['widget_id' => strval($widget->id)])
            ->columns(['label', 'widget_id'])
            ->optionals(['widget_id', 'label'])
            ->list([]);

        $this->assertSame(['label', 'widget_id'], array_column($result['columns'], 'name'));
    }

    public function test_an_arrangeable_list_marks_the_defaults_after_dropping_the_schedule_columns(): void {
        $this->arrangeable();

        $result = $this->pooled(['title'], ['title', 'enable_time', 'disable_time', 'ip']);

        $this->assertSame(['title', 'ip'], array_column($result['columns'], 'name'));
        $this->assertSame([true, false], array_column($result['columns'], 'default'));
    }

    public function test_an_optional_column_is_carried_in_the_rows_and_can_be_sorted_by(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['trinket_id' => Definition::integer()]));

        Widget::forceCreate(['title' => 'Alpha', 'trinket_id' => 5]);
        Widget::forceCreate(['title' => 'Beta', 'trinket_id' => 17]);

        $result = $this->pooled(['title'], ['trinket_id'], ['sort' => [['name' => 'trinket_id', 'direction' => 'desc']]]);

        $this->assertSame(['Beta' => 17, 'Alpha' => 5], array_column($result['rows'], 'trinket_id', 'title'));
    }

    public function test_a_date_typed_optional_column_drops_the_time_component_from_the_rows(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        $this->useDateFormats('Y-m-d', 'Y-m-d H:i:s');

        Widget::forceCreate(['title' => 'Alpha', 'enable_time' => '2026-08-12 15:30:00']);

        $rows = $this->pooled(['title'], [['name' => 'enable_time', 'type' => 'date']])['rows'];

        $this->assertSame('2026-08-12', $rows[0]['enable_time']);
    }

    public function test_an_optional_column_can_be_filtered_but_a_hidden_one_cannot(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['trinket_id' => Definition::integer()]));

        Widget::forceCreate(['title' => 'Alpha', 'trinket_id' => 5, 'secret' => 'open']);
        Widget::forceCreate(['title' => 'Beta', 'trinket_id' => 17, 'secret' => 'sesame']);

        $byTrinket = $this->pooled(['title'], ['trinket_id'], ['filters' => ['trinket_id' => ['op' => 'between', 'from' => 10, 'to' => 20]]]);
        $bySecret = $this->pooled(['title'], ['secret'], ['filters' => ['secret' => ['op' => 'contains', 'value' => 'sesame']]]);

        $this->assertSame(['Beta'], array_column($byTrinket['rows'], 'title'));
        $this->assertSame(['Alpha', 'Beta'], array_column($bySecret['rows'], 'title'));
    }

    public function test_a_mount_replaces_the_derived_prefix_for_action_urls_and_their_menu_nodes(): void {
        $this->useMenuFixtures('crud');
        $this->gadgets();

        Gadget::forceCreate(['title' => 'Cog']);

        $derived = (new ListService(Gadget::class))
            ->standalone(true)
            ->columns(['title'])
            ->list([]);

        $mounted = (new ListService(Gadget::class))
            ->standalone(true)
            ->mount('widget/{widget_id}/trinket')
            ->columns(['title'])
            ->pageActions(['arrange'])
            ->rowActions(['edit'])
            ->list([]);

        $this->assertSame([], $derived['actions']['row']);
        $this->assertSame(['widget/{widget_id}/trinket/arrange'], array_column($mounted['actions']['page'], 'url'));
        $this->assertSame(['widget/{widget_id}/trinket/{id}'], array_column($mounted['actions']['row'], 'url'));
        $this->assertSame(['edit'], $mounted['rows'][0]['actions']);
    }

    public function test_a_given_log_action_is_not_appended_again(): void {
        $this->useMenuFixtures('crud');

        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));

        $this->widget('Alpha');

        $actions = fn (string|Operation $log): mixed => (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->rowActions([$log, 'edit'])
            ->list([])['rows'][0]['actions'];

        $this->assertSame(['log', 'edit'], $actions('log'));
        $this->assertSame(['log', 'edit'], $actions(new Operation('log')));
    }

    public function test_without_optionals_every_column_is_a_default(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title', 'count(trinkets)'])
            ->list([]);

        $this->assertSame(['title', 'trinkets_count'], array_column($result['columns'], 'name'));
        $this->assertSame([true, true], array_column($result['columns'], 'default'));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function counted(array $input): array {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        return (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title', ['name' => 'count(trinkets)', 'op' => 'between'], 'a_count=count(trinkets[label^=a])', 'amount_sum=sum(trinkets.amount)'])
            ->sorting(['title'])
            ->list($input);
    }

    private function countedWidgets(): void {
        $alpha = $this->widget('Alpha');
        $gamma = $this->widget('Gamma');

        $this->widget('Beta');

        Trinket::forceCreate(['label' => 'apple', 'amount' => 5, 'widget_id' => $alpha->id]);
        Trinket::forceCreate(['label' => 'banana', 'amount' => 7, 'widget_id' => $alpha->id]);
        Trinket::forceCreate(['label' => 'avocado', 'amount' => 1, 'widget_id' => $gamma->id]);
    }

    /**
     * @return list<string>
     */
    private function loggedQueries(Closure $run): array {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $run();

        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }

    public function test_a_paged_listing_fills_the_aggregates_of_the_page_with_the_same_values(): void {
        $this->countedWidgets();

        $rows = null;
        $queries = $this->loggedQueries(function () use (&$rows): void {
            $rows = $this->counted(['page' => 1, 'size' => 10])['rows'];
        });

        $expected = [
            'Alpha' => [2, 1, 12],
            'Beta' => [0, null, null],
            'Gamma' => [1, 1, 1]
        ];

        $this->assertSame($expected, array_combine(array_column($rows, 'title'), array_map(fn (array $row): array => [$row['trinkets_count'], $row['a_count'], $row['amount_sum']], $rows)));
        $this->assertSame($rows, $this->counted(['page' => 0, 'size' => 0])['rows']);

        $paged = array_values(array_filter($queries, fn (string $query): bool => str_contains($query, 'from "stub_widget"') && str_contains($query, 'limit')));

        $this->assertCount(1, $paged);
        $this->assertStringNotContainsString('group by', $paged[0]);
        $this->assertCount(1, array_filter($queries, fn (string $query): bool => str_contains($query, 'group by') && str_contains($query, ' in (')));
    }

    public function test_sorting_by_an_aggregate_still_joins_it_before_paging(): void {
        $this->countedWidgets();

        $rows = $this->counted(['page' => 1, 'size' => 10, 'sort' => [['name' => 'trinkets_count', 'direction' => 'desc']]])['rows'];

        $this->assertSame(['Alpha', 'Gamma', 'Beta'], array_column($rows, 'title'));
        $this->assertSame([2, 1, 0], array_column($rows, 'trinkets_count'));
    }

    public function test_filtering_by_an_aggregate_still_joins_it_before_paging(): void {
        $this->countedWidgets();

        $rows = $this->counted(['page' => 1, 'size' => 10, 'filters' => ['trinkets_count' => ['op' => 'between', 'from' => 1, 'to' => 5]]])['rows'];

        $this->assertSame(['Alpha', 'Gamma'], array_column($rows, 'title'));
        $this->assertSame([12, 1], array_column($rows, 'amount_sum'));
    }

    public function test_an_empty_page_does_not_query_the_aggregates(): void {
        $this->countedWidgets();

        $rows = null;
        $queries = $this->loggedQueries(function () use (&$rows): void {
            $rows = $this->counted(['page' => 9, 'size' => 10])['rows'];
        });

        $this->assertSame([], $rows);
        $this->assertSame([], array_values(array_filter($queries, fn (string $query): bool => str_contains($query, 'group by'))));
    }

}

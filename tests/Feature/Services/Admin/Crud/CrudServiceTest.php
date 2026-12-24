<?php //>

namespace Tests\Feature\Services\Admin\Crud;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Exceptions\ServiceException;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\ManipulationType;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\GetService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\NewService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use stdClass;
use Tests\FeatureTestCase;
use Tests\Stubs\CappedWidget;
use Tests\Stubs\Gizmo;
use Tests\Stubs\LooseWidget;
use Tests\Stubs\PremiumWidget;
use Tests\Stubs\Relic;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Trinket;
use Tests\Stubs\Widget;

class CrudServiceTest extends FeatureTestCase {

    protected function setUp(): void {
        parent::setUp();

        $this->actAsRoot();

        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget')));
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));
        app(MetadataRegistry::class)->register(Gizmo::class, new StubDeclaration(new Metadata('gizmo')));
        app(MetadataRegistry::class)->register(PremiumWidget::class, new StubDeclaration(new Metadata('widget')));
    }

    /**
     * @param list<string> $labels
     */
    private function trinkets(int $widget, array $labels): void {
        foreach ($labels as $label) {
            Trinket::forceCreate(['label' => $label, 'widget_id' => $widget]);
        }
    }

    private function widgets(): Widget {
        return Widget::forceCreate(['title' => 'Alpha']);
    }

    public function test_a_scope_narrows_the_listing(): void {
        $widget = $this->widgets();

        $this->trinkets($widget->id, ['keep', 'drop']);

        $rows = (new ListService(Trinket::class))
            ->standalone(true)
            ->columns(['label'])
            ->scope(fn (Builder $query) => $query->where('label', 'keep'))
            ->list([])['rows'];

        $this->assertSame(['keep'], array_column($rows, 'label'));
    }

    public function test_a_conditional_scope_is_skipped_when_the_condition_is_false(): void {
        $widget = $this->widgets();

        $this->trinkets($widget->id, ['keep', 'drop']);

        $rows = (new ListService(Trinket::class))
            ->standalone(true)
            ->columns(['label'])
            ->when(false, fn (Builder $query) => $query->where('label', 'keep'))
            ->list([])['rows'];

        $this->assertCount(2, $rows);
    }

    public function test_the_identifier_value_reaches_the_row_without_appearing_in_the_payload(): void {
        $widget = $this->widgets();

        $result = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->list([]);

        $this->assertNotContains('id', array_column($result['columns'], 'name'));
        $this->assertSame($widget->id, $result['rows'][0]['id']);
    }

    public function test_the_identifier_value_reaches_a_single_record_without_appearing_in_the_payload(): void {
        $widget = $this->widgets();

        $result = (new GetService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->get($widget->id);

        $this->assertNotContains('id', array_column($result['columns'], 'name'));
        $this->assertSame($widget->id, $result['data']['id']);
    }

    public function test_a_repeated_column_name_keeps_only_the_first_definition(): void {
        $columns = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['*title'])
            ->columns(['title'])
            ->list([])['columns'];
        $titles = array_values(array_filter($columns, fn (array $column): bool => $column['name'] === 'title'));

        $this->assertCount(1, $titles);
        $this->assertTrue($titles[0]['required']);
    }

    public function test_a_column_declared_first_keeps_its_place_when_declared_again(): void {
        $columns = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['ip'])
            ->columns(['title', 'ip', 'enable_time'])
            ->list([])['columns'];

        $this->assertSame(['ip', 'title', 'enable_time'], array_column($columns, 'name'));
    }

    public function test_a_repeated_column_is_still_resolved_and_refused_when_invalid(): void {
        $this->refuses('invalid-column-expression', fn () => (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->columns(['title=nothing.label']));
    }

    public function test_the_identifier_key_stays_protected_unless_declared_as_a_column(): void {
        $widget = $this->widgets();

        (new UpdateService(Widget::class))
            ->standalone(true)
            ->columns(['*title'])
            ->update($widget->id, ['title' => 'renamed', 'id' => 999999]);

        $this->assertTrue(Widget::query()->whereKey($widget->id)->exists());
        $this->assertFalse(Widget::query()->whereKey(999999)->exists());
        $this->assertSame('renamed', Widget::query()->sole()->title);
    }

    public function test_an_explicit_identifier_column_can_overwrite_the_key(): void {
        $widget = $this->widgets();

        (new UpdateService(Widget::class))
            ->standalone(true)
            ->columns(['*title', 'id'])
            ->update($widget->id, ['title' => 'renamed', 'id' => 999999]);

        $this->assertFalse(Widget::query()->whereKey($widget->id)->exists());
        $this->assertTrue(Widget::query()->whereKey(999999)->exists());
        $this->assertSame('renamed', Widget::query()->sole()->title);
    }

    public function test_an_aliased_identifier_column_is_still_usable(): void {
        $widget = $this->widgets();
        $rows = (new ListService(Widget::class))->standalone(true)->columns(['key=id'])->list([])['rows'];

        $this->assertSame(strval($widget->id), strval($rows[0]['key']));
    }

    public function test_a_locked_column_is_stored_but_never_offered_for_editing(): void {
        $columns = (new ListService(Widget::class))
            ->standalone(true)
            ->columns(['=title'])
            ->list([])['columns'];

        $this->assertFalse($columns[0]['writable']);
        $this->assertTrue($columns[0]['locked']);
        $this->assertTrue($columns[0]['required']);
        $this->assertFalse($columns[0]['readonly']);

        (new InsertService(Widget::class))
            ->standalone(true)
            ->columns(['=title'])
            ->insert(['title' => 'Locked']);

        $this->assertSame('Locked', Widget::query()->sole()->title);
    }

    public function test_a_readonly_column_is_not_writable_but_not_locked_either(): void {
        $columns = (new ListService(Widget::class))->standalone(true)->columns(['!title'])->list([])['columns'];

        $this->assertFalse($columns[0]['writable']);
        $this->assertFalse($columns[0]['locked']);
    }

    public function test_a_locked_column_still_rejects_a_missing_value(): void {
        $this->expectException(ValidationException::class);

        (new InsertService(Widget::class))
            ->standalone(true)
            ->columns(['=title'])
            ->insert([]);
    }

    public function test_the_payload_carries_the_full_column_shape(): void {
        $columns = (new ListService(Widget::class))->standalone(true)->columns(['title'])->list([])['columns'];

        $this->assertSame([
            'name', 'title', 'translatable', 'type', 'format', 'presentation', 'group', 'hint', 'locked', 'op',
            'options', 'path', 'placeholder', 'props', 'remark', 'readonly', 'required', 'rule', 'section', 'sortable',
            'writable', 'default', 'replaces'
        ], array_keys($columns[0]));
    }

    public function test_the_payload_carries_the_section_a_definition_declared(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text(section: 'other')]));

        $columns = (new ListService(Widget::class))->standalone(true)->columns(['title'])->list([])['columns'];

        $this->assertSame('other', $columns[0]['section']);
    }

    public function test_the_payload_carries_the_props_a_definition_declared(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text(props: ['maxlength' => 20])]));

        $columns = (new ListService(Widget::class))->standalone(true)->columns(['title'])->list([])['columns'];

        $this->assertSame(['maxlength' => 20], $columns[0]['props']);
    }

    public function test_a_virtual_non_readonly_column_is_still_writable(): void {
        $columns = (new ListService(Widget::class))->standalone(true)->columns(['+title'])->list([])['columns'];

        $this->assertTrue($columns[0]['writable']);
    }

    public function test_a_required_virtual_column_rejects_a_missing_value(): void {
        $this->expectException(ValidationException::class);

        (new InsertService(Widget::class))
            ->standalone(true)
            ->columns(['*title', ['name' => '+nickname', 'required' => true]])
            ->insert(['title' => 'Plain']);
    }

    public function test_an_optional_virtual_column_may_be_left_out(): void {
        (new InsertService(Widget::class))
            ->standalone(true)
            ->columns(['*title', ['name' => '+nickname', 'rule' => ['max:3']]])
            ->insert(['title' => 'Plain']);

        $this->assertSame('Plain', Widget::query()->sole()->title);
    }

    public function test_a_virtual_column_enforces_its_declared_rule(): void {
        $this->expectException(ValidationException::class);

        (new InsertService(Widget::class))
            ->standalone(true)
            ->columns(['*title', ['name' => '+nickname', 'rule' => ['max:3']]])
            ->insert(['title' => 'Plain', 'nickname' => 'too long']);
    }

    public function test_a_virtual_column_assign_writes_the_validated_value_on_insert(): void {
        $columns = [['name' => '+label', 'assign' => fn (Widget $widget, mixed $value) => $widget->setAttribute('title', strtoupper(strval($value)))]];

        (new InsertService(Widget::class))
            ->standalone(true)
            ->columns($columns)
            ->insert(['label' => 'shout']);

        $this->assertSame('SHOUT', Widget::query()->sole()->title);
    }

    public function test_a_virtual_column_assign_writes_the_validated_value_on_update(): void {
        $widget = $this->widgets();
        $columns = [['name' => '+label', 'assign' => fn (Widget $widget, mixed $value) => $widget->setAttribute('title', strtoupper(strval($value)))]];

        (new UpdateService(Widget::class))
            ->standalone(true)
            ->columns($columns)
            ->update($widget->id, ['label' => 'renamed']);

        $this->assertSame('RENAMED', Widget::query()->sole()->title);
    }

    public function test_a_readonly_virtual_column_is_neither_validated_nor_assigned(): void {
        $widget = $this->widgets();
        $columns = [['name' => '+label', 'readonly' => true, 'required' => true, 'assign' => fn (Widget $widget) => $widget->setAttribute('title', 'assigned')]];

        (new UpdateService(Widget::class))
            ->standalone(true)
            ->columns(['*title', ...$columns])
            ->update($widget->id, ['title' => 'kept', 'label' => 'ignored']);

        $this->assertSame('kept', Widget::query()->sole()->title);
    }

    public function test_a_joined_column_is_never_writable_even_when_not_virtual(): void {
        $columns = (new ListService(Trinket::class))->standalone(true)->columns(['widget.title'])->list([])['columns'];

        $this->assertFalse($columns[0]['writable']);
    }

    public function test_a_drive_image_column_with_an_array_rule_reports_itself_as_multiple(): void {
        $columns = (new ListService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'payload', 'rule' => ['array', 'max:3'], 'type' => 'drive-image']])
            ->list([])['columns'];

        $this->assertTrue($columns[0]['multiple']);
        $this->assertSame(3, $columns[0]['max']);
    }

    public function test_a_drive_image_column_without_an_array_rule_is_not_multiple(): void {
        $columns = (new ListService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'payload', 'type' => 'drive-image']])
            ->list([])['columns'];

        $this->assertFalse($columns[0]['multiple']);
        $this->assertNull($columns[0]['max']);
    }

    public function test_the_format_matches_the_declared_column_type(): void {
        config(['matrix.date-format' => 'Y-m-d', 'matrix.datetime-format' => 'Y-m-d H:i:s']);

        $columns = (new ListService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'enable_time', 'type' => 'date'], 'disable_time'])
            ->list([])['columns'];

        $this->assertSame('YYYY-MM-DD', $columns[0]['format']);
        $this->assertSame('YYYY-MM-DD HH:mm:ss', $columns[1]['format']);
    }

    public function test_a_date_typed_column_drops_the_time_component_from_the_response(): void {
        $widget = Widget::forceCreate(['title' => 'Alpha', 'enable_time' => '2026-08-12 15:30:00']);

        $rows = (new ListService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'enable_time', 'type' => 'date']])
            ->list([])['rows'];
        $data = (new GetService(Widget::class))
            ->standalone(true)
            ->columns([['name' => 'enable_time', 'type' => 'date']])
            ->get($widget->id)['data'];

        $this->assertSame('2026-08-12', $rows[0]['enable_time']);
        $this->assertSame('2026-08-12', $data['enable_time']);
    }

    public function test_relation_options_are_resolved_into_the_payload(): void {
        $widget = $this->widgets();

        $columns = (new ListService(Trinket::class))->standalone(true)->columns(['widget_id'])->list([])['columns'];
        $options = $columns[0]['options'];

        $this->assertIsArray($options);
        $this->assertSame($widget->id, $options[0]->id);
    }

    public function test_an_accessor_is_not_reported_as_a_row_value(): void {
        Gizmo::forceCreate(['title' => 'quiet']);

        $rows = (new ListService(Gizmo::class))->standalone(true)->columns(['title'])->list([])['rows'];

        $this->assertArrayHasKey('title', $rows[0]);
        $this->assertArrayNotHasKey('shout', $rows[0]);
    }

    public function test_a_model_without_default_attributes_reports_an_empty_object(): void {
        $context = (new ListService(Trinket::class))->standalone(true)->columns(['label'])->list([])['context'];

        $this->assertInstanceOf(stdClass::class, $context);
    }

    public function test_the_list_context_carries_every_route_parameter_for_nested_row_actions(): void {
        $widget = Widget::forceCreate(['title' => 'Alpha']);

        $context = (new ListService(Trinket::class))->params(['realm_id' => '7', 'widget_id' => strval($widget->id)])->columns(['label'])->list([])['context'];

        $this->assertSame('7', $context['realm_id']);
        $this->assertEquals($widget->id, $context['widget_id']);
    }

    public function test_a_hidden_attribute_never_reaches_the_editor(): void {
        $widget = Widget::forceCreate(['title' => 'Alpha', 'secret' => 'classified']);

        $data = (new GetService(Widget::class))->standalone(true)->columns(['title', 'secret'])->get($widget->id)['data'];

        $this->assertArrayHasKey('title', $data);
        $this->assertArrayNotHasKey('secret', $data);
    }

    public function test_a_required_column_and_an_optional_one_get_different_prefixes(): void {
        try {
            (new InsertService(Widget::class))
                ->standalone(true)
                ->columns(['*title', 'secret'])
                ->insert([]);
        } catch (ValidationException $exception) {
            $errors = $exception->validator->failed();

            $this->assertArrayHasKey('Required', $errors['title']);
            $this->assertArrayHasKey('Present', $errors['secret']);

            return;
        }

        $this->fail('the insert was expected to be rejected');
    }

    public function test_a_declared_rule_replaces_the_derived_one(): void {
        try {
            (new InsertService(Widget::class))
                ->standalone(true)
                ->columns([['name' => 'title', 'rule' => ['numeric']]])
                ->insert(['title' => 'words']);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('Numeric', $exception->validator->failed()['title']);

            return;
        }

        $this->fail('the insert was expected to be rejected');
    }

    public function test_a_unique_column_on_a_soft_deleting_model_ignores_deleted_rows(): void {
        app(MetadataRegistry::class)->register(Relic::class, new StubDeclaration(new Metadata('relic'), ['label' => Definition::text(required: true, unique: true)]));

        $deleted = Relic::forceCreate(['label' => 'amulet']);

        $deleted->delete();

        $id = (new InsertService(Relic::class))
            ->standalone(true)
            ->columns(['label'])
            ->insert(['label' => 'amulet'])['id'];

        $this->assertSame('amulet', Relic::query()->findOrFail(intval($id))->label);
    }

    public function test_a_unique_column_on_a_soft_deleting_model_still_rejects_a_live_duplicate(): void {
        app(MetadataRegistry::class)->register(Relic::class, new StubDeclaration(new Metadata('relic'), ['label' => Definition::text(required: true, unique: true)]));

        Relic::forceCreate(['label' => 'amulet']);

        try {
            (new InsertService(Relic::class))
                ->standalone(true)
                ->columns(['label'])
                ->insert(['label' => 'amulet']);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('Unique', $exception->validator->failed()['label']);

            return;
        }

        $this->fail('the insert was expected to be rejected');
    }

    public function test_a_unique_column_on_a_model_without_soft_deletes_compares_every_row(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text(unique: true)]));

        $this->widgets();

        try {
            (new InsertService(Widget::class))
                ->standalone(true)
                ->columns(['title'])
                ->insert(['title' => 'Alpha']);
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('Unique', $exception->validator->failed()['title']);

            return;
        }

        $this->fail('the insert was expected to be rejected');
    }

    public function test_a_readonly_column_never_takes_the_input(): void {
        $id = (new InsertService(User::class))
            ->standalone(true)
            ->columns(['*username', '!disabled', '!phone'])
            ->insert(['username' => 'reader', 'disabled' => true, 'phone' => '0912345678'])['id'];

        $user = User::query()->findOrFail(intval($id));

        $this->assertFalse($user->disabled);
        $this->assertNull($user->phone);
    }

    public function test_a_readonly_column_does_not_have_to_be_sent(): void {
        $id = (new InsertService(Trinket::class))
            ->standalone(true)
            ->columns(['*label', '!amount'])
            ->insert(['label' => 'a'])['id'];

        $this->assertNull(Trinket::query()->findOrFail(intval($id))->amount);
    }

    public function test_a_joined_column_is_neither_required_nor_written(): void {
        $widget = $this->widgets();

        $this->trinkets($widget->id, ['mine']);

        $trinket = Trinket::query()->firstOrFail();

        (new UpdateService(Trinket::class))
            ->standalone(true)
            ->columns(['*label', 'widget.title'])
            ->update($trinket->id, ['label' => 'renamed']);

        $this->assertSame('renamed', $trinket->refresh()->label);
        $this->assertSame('Alpha', $widget->refresh()->title);
    }

    public function test_cascade_deletes_the_children_one_row_at_a_time(): void {
        $widget = $this->widgets();
        $deleted = [];

        $this->trinkets($widget->id, ['a', 'b']);

        Trinket::deleted(function (Trinket $trinket) use (&$deleted): void {
            $deleted[] = $trinket->label;
        });

        (new DeleteService(Widget::class))
            ->standalone(true)
            ->cascade(['trinkets', 'sole'])
            ->delete(['id' => $widget->id]);

        $this->assertSame(['a', 'b'], $deleted);
        $this->assertSame(0, Trinket::query()->count());
        $this->assertSame(0, Widget::query()->count());
    }

    public function test_cascade_delete_reaches_grandchildren(): void {
        $widget = $this->widgets();
        $child = Trinket::forceCreate(['label' => 'child', 'widget_id' => $widget->id]);

        Trinket::forceCreate(['label' => 'grandchild', 'trinket_id' => $child->id]);

        (new DeleteService(Widget::class))
            ->standalone(true)
            ->cascade(['trinkets.trinkets', 'sole'])
            ->delete(['id' => $widget->id]);

        $this->assertSame(0, Trinket::query()->count());
    }

    public function test_cascade_delete_merges_chains_that_branch_below_the_first_level(): void {
        $widget = $this->widgets();
        $child = Trinket::forceCreate(['label' => 'child', 'widget_id' => $widget->id]);

        Trinket::forceCreate(['label' => 'grandchild', 'trinket_id' => $child->id]);
        Trinket::forceCreate(['label' => 'owned', 'owner_id' => $child->id, 'owner_type' => Trinket::class]);

        (new DeleteService(Widget::class))
            ->standalone(true)
            ->cascade(['trinkets.trinkets', 'trinkets.owned', 'sole'])
            ->delete(['id' => $widget->id]);

        $this->assertSame(0, Trinket::query()->count());
        $this->assertSame(0, Widget::query()->count());
    }

    public function test_deleting_without_cascade_is_refused_when_an_uncascaded_relation_has_rows(): void {
        $widget = $this->widgets();

        $this->trinkets($widget->id, ['a', 'b']);

        try {
            (new DeleteService(Widget::class))->standalone(true)->delete(['id' => $widget->id]);
        } catch (ServiceException $exception) {
            $this->assertSame('data-in-use', $exception->getError());
            $this->assertSame(['count' => 2], $exception->getExtra());
            $this->assertSame(1, Widget::query()->count());

            return;
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_deleting_is_refused_when_a_relation_declared_on_a_parent_class_has_rows(): void {
        $widget = PremiumWidget::forceCreate(['title' => 'Premium']);

        $this->trinkets($widget->id, ['a']);

        try {
            (new DeleteService(PremiumWidget::class))->standalone(true)->delete(['id' => $widget->id]);
        } catch (ServiceException $exception) {
            $this->assertSame('data-in-use', $exception->getError());
            $this->assertSame(['count' => 1], $exception->getExtra());
            $this->assertSame(1, PremiumWidget::query()->count());

            return;
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_a_delete_the_database_refuses_says_the_record_is_still_used(): void {
        $widget = Widget::forceCreate(['title' => 'w']);

        DB::statement('create table stub_pin (widget_id bigint references stub_widget (id))');
        DB::statement('insert into stub_pin (widget_id) values (?)', [$widget->id]);

        try {
            DB::transaction(fn (): array => (new DeleteService(Widget::class))->standalone(true)->delete(['id' => $widget->id]));
        } catch (ServiceException $exception) {
            $this->assertSame('data-referenced', $exception->getError());

            return;
        } finally {
            DB::statement('drop table stub_pin');
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_a_relation_marked_unreferenced_does_not_block_a_delete(): void {
        app(MetadataRegistry::class)->register(LooseWidget::class, new StubDeclaration(new Metadata('widget')));

        $widget = LooseWidget::forceCreate(['title' => 'Loose']);

        $this->trinkets($widget->id, ['a']);

        (new DeleteService(LooseWidget::class))->standalone(true)->delete(['id' => $widget->id]);

        $this->assertSame(0, LooseWidget::query()->count());
        $this->assertSame(1, Trinket::query()->count());
    }

    public function test_a_referencing_relation_with_a_limit_is_still_counted_in_full(): void {
        app(MetadataRegistry::class)->register(CappedWidget::class, new StubDeclaration(new Metadata('widget')));

        $widget = CappedWidget::forceCreate(['title' => 'Capped']);

        $this->trinkets($widget->id, ['a', 'b', 'c']);

        try {
            (new DeleteService(CappedWidget::class))->standalone(true)->delete(['id' => $widget->id]);
        } catch (ServiceException $exception) {
            $this->assertSame('data-in-use', $exception->getError());
            $this->assertSame(['count' => 3], $exception->getExtra());

            return;
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_cascade_delete_still_checks_an_uncascaded_relation_on_a_cascaded_child(): void {
        $widget = $this->widgets();
        $child = Trinket::forceCreate(['label' => 'child', 'widget_id' => $widget->id]);

        Trinket::forceCreate(['label' => 'grandchild', 'trinket_id' => $child->id]);

        try {
            (new DeleteService(Widget::class))
                ->standalone(true)
                ->cascade(['trinkets', 'sole'])
                ->delete(['id' => $widget->id]);
        } catch (ServiceException $exception) {
            $this->assertSame('data-in-use', $exception->getError());
            $this->assertSame(['count' => 1], $exception->getExtra());
            $this->assertSame(1, Widget::query()->count());
            $this->assertSame(2, Trinket::query()->count());

            return;
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_deleting_several_records_is_refused_when_any_of_them_is_referenced(): void {
        $clean = $this->widgets();
        $referenced = $this->widgets();

        $this->trinkets($referenced->id, ['a', 'b']);

        try {
            (new DeleteService(Widget::class))->standalone(true)->delete(['id' => [$clean->id, $referenced->id]]);
        } catch (ServiceException $exception) {
            $this->assertSame('data-in-use', $exception->getError());
            $this->assertSame(['count' => 2], $exception->getExtra());
            $this->assertSame(2, Widget::query()->count());

            return;
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_a_refused_delete_reports_the_first_referencing_relation(): void {
        $widget = $this->widgets();

        Trinket::forceCreate(['label' => 'owned', 'owner_id' => $widget->id, 'owner_type' => Widget::class]);
        $this->trinkets($widget->id, ['a', 'b', 'c']);

        try {
            (new DeleteService(Widget::class))->standalone(true)->delete(['id' => $widget->id]);
        } catch (ServiceException $exception) {
            $this->assertSame(['count' => 1], $exception->getExtra());

            return;
        }

        $this->fail('the delete was expected to be refused');
    }

    public function test_a_morph_row_of_another_type_does_not_block_a_delete(): void {
        $widget = $this->widgets();

        Trinket::forceCreate(['label' => 'owned', 'owner_id' => $widget->id, 'owner_type' => Trinket::class]);

        (new DeleteService(Widget::class))->standalone(true)->delete(['id' => $widget->id]);

        $this->assertSame(0, Widget::query()->count());
    }

    public function test_deleting_several_records_counts_each_relation_once(): void {
        $queries = function (int $total): int {
            $ids = [];

            for ($index = 0; $index < $total; $index++) {
                $ids[] = $this->widgets()->id;
            }

            DB::flushQueryLog();
            DB::enableQueryLog();

            (new DeleteService(Widget::class))->standalone(true)->delete(['id' => $ids]);

            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'count(*)')));
        };

        $this->assertSame($queries(1), $queries(3));
    }

    public function test_cascade_delete_counts_each_relation_of_the_children_once(): void {
        $queries = function (int $total): int {
            $widget = $this->widgets();

            $this->trinkets($widget->id, array_map(fn (int $index): string => "child-{$index}", range(1, $total)));

            DB::flushQueryLog();
            DB::enableQueryLog();

            (new DeleteService(Widget::class))
                ->standalone(true)
                ->cascade(['trinkets', 'sole'])
                ->delete(['id' => $widget->id]);

            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'count(*)')));
        };

        $this->assertSame($queries(1), $queries(3));
    }

    public function test_cascade_delete_reaches_a_morph_relation(): void {
        $widget = $this->widgets();

        Trinket::forceCreate(['label' => 'owned', 'owner_id' => $widget->id, 'owner_type' => Widget::class]);

        (new DeleteService(Widget::class))
            ->standalone(true)
            ->cascade(['owned'])
            ->delete(['id' => $widget->id]);

        $this->assertSame(0, Trinket::query()->count());
    }

    public function test_cascade_delete_refuses_a_relation_it_would_walk_backwards(): void {
        $widget = $this->widgets();

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('invalid-cascade-relation');

        (new DeleteService(Widget::class))
            ->standalone(true)
            ->cascade(['tagged'])
            ->delete(['id' => $widget->id]);
    }

    /**
     * @param array<string, Definition> $definitions
     * @param array<string, mixed> $input
     * @return array<string, array<string, mixed>>
     */
    private function failedRules(array $definitions, array $input): array {
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label'), ['label' => Definition::text(), ...$definitions]));

        try {
            (new InsertService(Trinket::class))
                ->standalone(true)
                ->columns(['label', ...array_keys($definitions)])
                ->insert(['label' => 'probe', ...$input]);
        } catch (ValidationException $exception) {
            return $exception->validator->failed();
        }

        return [];
    }

    public function test_an_integer_wider_than_the_column_is_refused_before_it_reaches_postgresql(): void {
        $failed = $this->failedRules(['amount' => Definition::integer()], ['amount' => '99999999999']);

        $this->assertArrayHasKey('Between', $failed['amount']);
    }

    public function test_an_integer_rule_that_declares_its_own_ceiling_keeps_it(): void {
        $failed = $this->failedRules(['amount' => Definition::integer(rule: ['integer', 'max:5'])], ['amount' => '6']);

        $this->assertSame(['Max'], array_keys($failed['amount']));
    }

    public function test_a_ceiling_alone_does_not_lift_the_storage_floor(): void {
        $this->assertArrayHasKey('Between', $this->failedRules(['amount' => Definition::integer(rule: ['integer', 'max:100'])], ['amount' => '-99999999999'])['amount']);
        $this->assertArrayHasKey('Between', $this->failedRules(['weight' => Definition::float(rule: ['numeric', 'max:100'])], ['weight' => '-1e400'])['weight']);
    }

    public function test_a_declared_floor_and_ceiling_replace_the_storage_range(): void {
        DB::beginTransaction();

        try {
            $this->failedRules(['amount' => Definition::integer(rule: ['integer', 'min:0', 'max:9223372036854775807'])], ['amount' => '99999999999']);
        } catch (QueryException) {
            DB::rollBack();

            $this->addToAssertionCount(1);

            return;
        }

        DB::rollBack();

        $this->fail('a declared bigint range was expected to pass validation and reach the int4 column');
    }

    public function test_an_infinite_float_is_refused_and_an_underflowing_one_is_stored_as_zero(): void {
        $failed = $this->failedRules(['weight' => Definition::float()], ['weight' => '1e400']);

        $this->assertArrayHasKey('Between', $failed['weight']);

        $this->assertSame([], $this->failedRules(['weight' => Definition::float()], ['weight' => '1e-400']));
        $this->assertSame(0.0, floatval(Trinket::query()->where('label', 'probe')->value('weight')));
    }

    public function test_a_removal_record_excludes_the_joined_columns(): void {
        $this->useRequestFrom('198.51.100.7', 'Probe/1.0');

        $trinket = Trinket::forceCreate(['label' => 'pin']);
        $widget = Widget::forceCreate(['title' => 'Alpha', 'trinket_id' => $trinket->id]);

        (new DeleteService(Widget::class))
            ->standalone(true)
            ->columns(['pinned.label'])
            ->delete(['id' => $widget->id]);

        $before = ManipulationLog::query()
            ->where('data_type', 'stub_widget')
            ->where('type', ManipulationType::Deleted)
            ->sole()
            ->before;
        $keys = is_array($before) ? array_keys($before) : [];

        sort($keys);

        $this->assertSame(['ip', 'ranking', 'title', 'trinket_id'], $keys);
    }

    public function test_the_new_form_offers_the_given_actions(): void {
        $this->useMenuFixtures('crud');

        $actions = (new NewService(Widget::class))
            ->standalone(true)
            ->columns(['title'])
            ->actions(['insert'])
            ->new()['actions'];

        $this->assertSame(['insert'], array_column($actions, 'type'));
    }

}

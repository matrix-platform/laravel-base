<?php //>

namespace Tests\Feature\Columns;

use Illuminate\Database\Eloquent\Model;
use MatrixPlatform\Columns\Column;
use MatrixPlatform\Columns\ColumnResolver;
use MatrixPlatform\Columns\ColumnType;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Options\BundleOptions;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Columns\Options\RelationOptions;
use MatrixPlatform\Columns\Options\StaticOptions;
use MatrixPlatform\Columns\Presentation;
use MatrixPlatform\Columns\Syntax\ColumnParser;
use MatrixPlatform\Models\User;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use MatrixPlatform\Support\PermissionTree;
use MatrixPlatform\Support\Resources;
use Tests\FeatureTestCase;
use Tests\Stubs\Gadget;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Trinket;
use Tests\Stubs\Widget;

class ColumnResolverTest extends FeatureTestCase {

    protected function setUp(): void {
        parent::setUp();

        $this->useMenuFixtures('authority');

        $this->declare([]);

        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label')));
    }

    /**
     * @param array<string, Definition> $definitions
     */
    private function declare(array $definitions): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), $definitions));
    }

    /**
     * @param string|array<string, mixed> $column
     */
    private function resolve(string|array $column, ?Model $root = null): Column {
        return app(ColumnResolver::class)->resolve((new ColumnParser())->parse($column), $root === null ? new Widget() : $root);
    }

    public function test_a_declared_title_names_a_column_no_bundle_names(): void {
        $this->declare(['nickname' => Definition::text(title: 'Nickname')]);

        $this->assertSame('Nickname', $this->resolve('nickname')->title);
    }

    public function test_a_bundle_title_wins_over_the_declared_one(): void {
        $this->declare(['create_time' => Definition::dateTime(title: 'ignored')]);

        $this->assertSame(i18n('model/default.create_time'), $this->resolve('create_time')->title);
    }

    public function test_the_section_a_definition_declares_reaches_the_column(): void {
        $this->declare(['title' => Definition::text(section: 'other')]);

        $this->assertSame('other', $this->resolve('title')->section);
    }

    public function test_a_given_section_overrides_the_declared_one(): void {
        $this->declare(['title' => Definition::text(section: 'other')]);

        $this->assertSame('given', $this->resolve(['name' => 'title', 'section' => 'given'])->section);
    }

    public function test_a_declared_class_string_provider_is_resolved_to_an_instance(): void {
        $this->declare(['title' => Definition::json('permissions', [], PermissionTree::class)]);

        $column = $this->resolve('title');

        $this->assertInstanceOf(PermissionTree::class, $column->options);
        $this->assertSame('authority', $column->options->options()[0]->id);
    }

    public function test_a_column_with_no_cast_falls_back_to_text(): void {
        $this->assertSame(ColumnType::Text, $this->resolve('title')->type);
    }

    public function test_a_datetime_cast_becomes_a_datetime_column(): void {
        $this->assertSame(ColumnType::DateTime, $this->resolve('enable_time')->type);
    }

    public function test_a_hashed_cast_becomes_text_with_a_password_presentation(): void {
        $column = $this->resolve('password', new User());

        $this->assertSame(ColumnType::Text, $column->type);
        $this->assertSame(Presentation::Password, $column->presentation);
    }

    public function test_an_array_cast_becomes_json(): void {
        $model = new class extends Widget {
            /**
             * @return array<string, string>
             */
            protected function casts(): array {
                return ['content' => 'array'];
            }
        };

        app(MetadataRegistry::class)->register($model::class, new StubDeclaration(new Metadata('widget')));

        $this->assertSame(ColumnType::Json, $this->resolve('content', $model)->type);
    }

    public function test_a_declaration_wins_over_the_cast(): void {
        $this->declare(['title' => Definition::integer()]);

        $this->assertSame(ColumnType::Integer, $this->resolve('title')->type);
    }

    public function test_a_declaration_carries_presentation_and_rule(): void {
        $this->declare(['title' => Definition::text(Presentation::Password, ['max:50'])]);

        $column = $this->resolve('title');

        $this->assertSame(Presentation::Password, $column->presentation);
        $this->assertSame(['max:50'], $column->rule);
    }

    public function test_a_declaration_rule_can_be_deferred_to_a_closure(): void {
        $this->declare(['title' => Definition::text(null, fn (): array => ['max:' . cfg('admin.token-idle-minutes')])]);

        $this->assertSame(['max:' . cfg('admin.token-idle-minutes')], $this->resolve('title')->rule);
    }

    public function test_a_column_rule_overrides_the_declaration_rule(): void {
        $this->declare(['title' => Definition::text(null, ['max:50'])]);

        $this->assertSame(['numeric'], $this->resolve(['name' => 'title', 'rule' => ['numeric']])->rule);
    }

    public function test_a_column_rule_keeps_a_deferred_declaration_rule_from_running(): void {
        $this->declare(['title' => Definition::text(null, fn (): array => error('unreachable'))]);

        $this->assertSame(['numeric'], $this->resolve(['name' => 'title', 'rule' => ['numeric']])->rule);
    }

    public function test_the_dsl_overrides_the_declaration(): void {
        $this->declare(['title' => Definition::integer()]);

        $this->assertSame(ColumnType::Boolean, $this->resolve('title:boolean')->type);
    }

    public function test_a_plain_declaration_leaves_every_flag_off(): void {
        $this->declare(['title' => Definition::text()]);

        $column = $this->resolve('title');

        $this->assertFalse($column->required);
        $this->assertFalse($column->unique);
        $this->assertFalse($column->translatable);
        $this->assertFalse($column->virtual);
        $this->assertNull($column->variantGroup);
        $this->assertSame([], $column->props);
    }

    public function test_a_declaration_carries_its_flags_group_and_props(): void {
        $this->declare([
            'title' => Definition::text(translatable: true, required: true, unique: true, props: ['rows' => 3]),
            'payload' => Definition::composite('menu-data')
        ]);

        $column = $this->resolve('title');

        $this->assertTrue($column->required);
        $this->assertTrue($column->unique);
        $this->assertTrue($column->translatable);
        $this->assertSame(['rows' => 3], $column->props);
        $this->assertSame('menu-data', $this->resolve('payload')->variantGroup);
    }

    public function test_a_declaration_can_mark_a_column_virtual_without_a_plus_prefix(): void {
        $this->declare(['title' => Definition::text(virtual: true)]);

        $this->assertTrue($this->resolve('title')->virtual);
    }

    public function test_an_aggregate_wins_over_the_declaration(): void {
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label'), [
            'ranking' => Definition::integer()
        ]));

        $this->assertSame(ColumnType::Float, $this->resolve('avg(trinkets.ranking)')->type);
    }

    public function test_an_expression_reads_the_declaration_of_the_terminal_model(): void {
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label'), [
            'ranking' => Definition::integer()
        ]));

        $this->assertSame(ColumnType::Integer, $this->resolve('trinkets.ranking')->type);
    }

    public function test_an_explicit_type_wins_over_everything(): void {
        $this->assertSame(ColumnType::Boolean, $this->resolve('enable_time:boolean')->type);
    }

    public function test_an_aggregate_decides_the_type_before_the_cast(): void {
        $this->assertSame(ColumnType::Float, $this->resolve('avg(trinkets.ranking)')->type);
        $this->assertSame(ColumnType::Integer, $this->resolve('sum(trinkets.ranking)')->type);
    }

    public function test_a_sum_takes_the_type_of_the_summed_field(): void {
        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label'), ['ranking' => Definition::float()]));

        $this->assertSame(ColumnType::Float, $this->resolve('sum(trinkets.ranking)')->type);
    }

    public function test_a_count_aggregate_is_an_integer_shown_as_a_count(): void {
        $column = $this->resolve('count(trinkets)');

        $this->assertSame(ColumnType::Integer, $column->type);
        $this->assertSame(Presentation::Count, $column->presentation);
    }

    public function test_a_count_drills_into_its_relation_unless_the_path_is_switched_off(): void {
        $this->useMenuFixtures('crud');

        app(MetadataRegistry::class)->register(Trinket::class, new StubDeclaration(new Metadata('trinket', 'label', 'widget')));

        $this->assertSame('widget/{id}/trinket', $this->resolve('count(trinkets)')->path);
        $this->assertSame('', $this->resolve(['name' => 'count(trinkets)', 'path' => false])->path);
        $this->assertSame('', $this->resolve(['name' => 'count(trinkets)', 'path' => ''])->path);
    }

    public function test_a_relation_column_takes_its_type_from_the_terminal_model(): void {
        $this->assertSame(ColumnType::DateTime, $this->resolve('widget.enable_time', new Trinket())->type);
    }

    public function test_an_uncast_integer_column_needs_a_declaration(): void {
        $this->assertSame(ColumnType::Text, $this->resolve('ranking')->type);

        $this->declare(['ranking' => Definition::integer()]);

        $this->assertSame(ColumnType::Integer, $this->resolve('ranking')->type);
    }

    public function test_a_title_comes_from_the_model_bundle(): void {
        $this->assertSame('Widget Title', $this->resolve('title')->title);
    }

    public function test_a_title_falls_back_to_the_default_bundle(): void {
        $expected = array_get_value(app(Resources::class)->getI18nBundle('model/default'), 'enable_time');

        $this->assertIsString($expected);
        $this->assertSame($expected, $this->resolve('enable_time')->title);
    }

    public function test_a_title_falls_back_to_the_braced_name(): void {
        $this->assertSame('{secret}', $this->resolve('secret')->title);
    }

    public function test_a_title_is_looked_up_by_output_name(): void {
        $this->assertSame('Trinkets', $this->resolve('count(trinkets)')->title);
    }

    public function test_the_placeholder_remark_and_hint_come_from_suffixed_keys(): void {
        $column = $this->resolve('title');

        $this->assertSame('Type a title', $column->placeholder);
        $this->assertSame('Shown in the list', $column->remark);
        $this->assertSame('Keep it short', $column->hint);
    }

    public function test_the_alias_bundle_overrides_the_table_bundle_key_by_key(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('gizmo')));

        $column = $this->resolve('title');

        $this->assertSame('Keep it shorter', $column->hint);
        $this->assertSame('Widget Title', $column->title);
    }

    public function test_a_named_bundle_becomes_a_bundle_option_provider(): void {
        $this->assertInstanceOf(BundleOptions::class, $this->resolve('title:text:status')->options);
    }

    public function test_an_id_column_finds_its_relation(): void {
        $this->assertInstanceOf(RelationOptions::class, $this->resolve('widget_id', new Trinket())->options);
    }

    public function test_an_id_column_offers_the_disabled_relation_the_record_currently_points_at(): void {
        app(MetadataRegistry::class)->register(Gadget::class, new StubDeclaration(new Metadata('gadget', 'title', enable: 'enable_time', disable: 'disable_time')));

        $draft = Gadget::forceCreate(['title' => 'draft', 'enable_time' => null, 'disable_time' => null]);
        $record = (new Trinket())->forceFill(['gadget_id' => $draft->id]);
        $options = $this->resolve('gadget_id', new Trinket())->options;

        $this->assertNotNull($options);
        $this->assertSame([], $options->options());
        $this->assertSame(['draft'], array_map(fn (Option $option): string => $option->title, $options->options($record)));
    }

    public function test_an_id_column_pointing_at_an_undeclared_model_is_refused(): void {
        $this->expectExceptionMessage('undeclared-model');

        $this->resolve('gadget_id', new Trinket());
    }

    public function test_a_path_through_something_that_is_not_a_relation_is_refused(): void {
        $this->expectExceptionMessage('invalid-column-expression');

        $this->resolve('title.label');
    }

    public function test_a_column_on_an_undeclared_model_is_refused(): void {
        $this->expectExceptionMessage('undeclared-model');

        $this->resolve('title', new Gadget());
    }

    public function test_an_id_column_without_a_relation_has_no_options(): void {
        $this->assertNull($this->resolve('trinket_id')->options);
    }

    public function test_a_column_with_options_is_presented_as_a_select(): void {
        $this->assertSame(Presentation::Select, $this->resolve('title:text:status')->presentation);
    }

    public function test_a_select_keeps_its_own_data_type(): void {
        $column = $this->resolve('widget_id:integer', new Trinket());

        $this->assertSame(ColumnType::Integer, $column->type);
        $this->assertSame(Presentation::Select, $column->presentation);
    }

    public function test_a_multi_select_is_not_downgraded_to_a_select(): void {
        $this->assertSame(Presentation::MultiSelect, $this->resolve('title:multi-select:status')->presentation);
    }

    public function test_a_hidden_column_resolves_nothing(): void {
        $column = $this->resolve('title:hidden');

        $this->assertSame('{title}', $column->title);
        $this->assertNull($column->placeholder);
        $this->assertNull($column->options);
        $this->assertNull($column->op);
        $this->assertFalse($column->sortable);
    }

    public function test_a_hidden_column_keeps_a_given_title(): void {
        $this->assertSame('Given', $this->resolve(['name' => 'title:hidden', 'title' => 'Given'])->title);
    }

    public function test_a_hidden_column_with_an_operator_resolves_everything(): void {
        $column = $this->resolve(['name' => 'title:hidden:status', 'op' => 'in']);

        $this->assertSame('Widget Title', $column->title);
        $this->assertInstanceOf(BundleOptions::class, $column->options);
        $this->assertSame(Presentation::Hidden, $column->presentation);
    }

    public function test_the_default_operator_follows_both_axes(): void {
        $this->assertSame('contains', $this->resolve('title')->op);
        $this->assertSame('between', $this->resolve('enable_time')->op);
        $this->assertSame('eq', $this->resolve('disabled', new User())->op);
        $this->assertSame('in', $this->resolve('title:text:status')->op);
    }

    public function test_a_virtual_column_is_neither_filterable_nor_sortable_by_default(): void {
        $column = $this->resolve('+title');

        $this->assertNull($column->op);
        $this->assertFalse($column->sortable);
    }

    public function test_a_declared_virtual_column_is_neither_filterable_nor_sortable_by_default(): void {
        $this->declare(['title' => Definition::text(virtual: true)]);

        $column = $this->resolve('title');

        $this->assertNull($column->op);
        $this->assertFalse($column->sortable);
    }

    public function test_a_virtual_column_keeps_an_explicit_operator(): void {
        $this->assertSame('contains', $this->resolve(['name' => '+title', 'op' => 'contains'])->op);
    }

    public function test_an_explicit_null_operator_is_kept(): void {
        $this->assertNull($this->resolve(['name' => 'title', 'op' => null])->op);
    }

    public function test_an_explicit_null_sortable_is_recomputed(): void {
        $this->assertTrue($this->resolve(['name' => 'title', 'sortable' => null])->sortable);
    }

    public function test_a_boolean_column_is_not_sortable_by_default(): void {
        $this->assertFalse($this->resolve('disabled', new User())->sortable);
    }

    public function test_a_boolean_column_uses_the_boolean_option_bundle(): void {
        $column = $this->resolve('disabled', new User());
        $options = $column->options === null ? [] : $column->options->options();
        $found = app(Resources::class)->getI18nBundle('options/boolean');
        $bundle = $found === null ? [] : $found;

        $this->assertSame(Presentation::Select, $column->presentation);
        $this->assertSame(array_keys($bundle), array_map(fn (Option $option): int|string => $option->id, $options));
        $this->assertSame(array_values($bundle), array_map(fn (Option $option): string => $option->title, $options));
    }

    public function test_an_explicit_option_provider_wins_over_the_boolean_default(): void {
        $options = new StaticOptions([]);
        $column = $this->resolve(['name' => 'disabled', 'options' => $options], new User());

        $this->assertSame($options, $column->options);
    }

    public function test_a_custom_widget_name_survives_resolution(): void {
        $this->assertSame('permissions', $this->resolve('title:permissions')->presentation);
    }

}

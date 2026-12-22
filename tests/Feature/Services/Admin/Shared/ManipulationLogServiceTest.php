<?php //>

namespace Tests\Feature\Services\Admin\Shared;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Columns\Options\OptionProvider;
use MatrixPlatform\Exceptions\ServiceException;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\ManipulationLog;
use MatrixPlatform\Models\Menu;
use MatrixPlatform\Models\Operator;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Services\Admin\Shared\ManipulationLogService;
use MatrixPlatform\Support\MenuLocks;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use Tests\Factories\GroupFactory;
use Tests\Factories\MemberFactory;
use Tests\Factories\UserFactory;
use Tests\Factories\VendorFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\Keepsake;
use Tests\Stubs\KeepsakeController;
use Tests\Stubs\Relic;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Widget;
use Tests\Stubs\WidgetController;

class ManipulationLogServiceTest extends FeatureTestCase {

    /**
     * @param Router $router
     */
    protected function defineRoutes($router): void {
        $router->middleware(['envelope-api', 'user-api'])
            ->prefix('admin')
            ->group(function (): void {
                ActionRoutes::mount('keepsake', KeepsakeController::class);
                ActionRoutes::mount('widget', WidgetController::class);
            });
    }

    protected function setUp(): void {
        parent::setUp();

        $this->useMenuFixtures('base crud keepsake');

        $this->actAsRoot();
    }

    private function declareRelicColumn(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['relic_id' => Definition::integer()]));
        app(MetadataRegistry::class)->register(Relic::class, new StubDeclaration(new Metadata('relic', 'label')));
    }

    private function service(): ManipulationLogService {
        return app(ManipulationLogService::class);
    }

    public function test_the_rows_cover_create_update_and_delete_newest_first(): void {
        $group = GroupFactory::new()->createOne(['title__tw' => 'A', 'title__en' => 'A']);

        $group->title__tw = 'B';
        $group->save();
        $group->delete();

        $rows = $this->service()->query('group', $group->id, 1, 20)['rows'];

        $this->assertSame(['Deleted', 'Updated', 'Created'], $rows->pluck('type')->all());
    }

    public function test_the_update_row_carries_the_before_and_after_diff(): void {
        $group = GroupFactory::new()->createOne(['title__tw' => 'A', 'title__en' => 'A']);

        $group->title__tw = 'B';
        $group->save();

        $rows = $this->service()->query('group', $group->id, 1, 20)['rows'];
        $updated = $rows->firstWhere('type', 'Updated');

        $this->assertSame('A', $updated['before']['title__tw']);
        $this->assertSame('B', $updated['after']['title__tw']);
    }

    public function test_a_child_menu_history_is_read_through_the_children_prefix_only(): void {
        $root = MenuLocks::release(fn (): Menu => Menu::forceCreate(['title__tw' => 'x', 'title__en' => 'x', 'ranking' => 1]));
        $child = MenuLocks::release(fn (): Menu => Menu::forceCreate(['parent_id' => $root->id, 'title__tw' => 'x', 'title__en' => 'x', 'ranking' => 1]));

        app()->forgetScopedInstances();
        actor()->setUser(UserFactory::new()->createOne(['id' => 1001, 'permissions' => ['menu' => ['query' => true], 'menu/{parent_id}/children' => ['query' => true]]]));

        $this->assertSame(1, $this->service()->query('menu/{parent_id}/children', $child->id, 1, 10)['pagination']['total']);
        $this->refuses('data-not-found', fn () => $this->service()->query('menu', $child->id, 1, 10));
        $this->refuses('data-not-found', fn () => $this->service()->query('menu/{parent_id}/children', $root->id, 1, 10));
    }

    public function test_a_hard_deleted_record_still_reports_its_full_history(): void {
        $group = GroupFactory::new()->createOne();
        $id = $group->id;

        $group->delete();

        $this->assertNull(Group::query()->find($id));
        $this->assertSame(['Deleted', 'Created'], $this->service()->query('group', $id, 1, 20)['rows']->pluck('type')->all());
    }

    public function test_a_record_outside_a_global_scope_of_the_model_reports_no_history(): void {
        app(MetadataRegistry::class)->register(Keepsake::class, new StubDeclaration(new Metadata('keepsake', 'label')));

        $hidden = Keepsake::forceCreate(['label' => 'hidden', 'ranking' => 1]);

        try {
            $this->service()->query('keepsake', $hidden->id, 1, 20);

            $this->fail('the history of a record outside the scope was reported');
        } catch (ServiceException $exception) {
            $this->assertSame('data-not-found', $exception->getError());
        }
    }

    public function test_a_soft_deleted_record_still_reports_its_history(): void {
        app(MetadataRegistry::class)->register(Keepsake::class, new StubDeclaration(new Metadata('keepsake', 'label')));

        $shown = Keepsake::forceCreate(['label' => 'shown', 'ranking' => 1]);

        $shown->delete();

        $this->assertSame(['Deleted', 'Created'], $this->service()->query('keepsake', $shown->id, 1, 20)['rows']->pluck('type')->all());
    }

    public function test_pagination_limits_the_returned_rows_and_reports_the_total(): void {
        $group = GroupFactory::new()->createOne(['title__tw' => 'A', 'title__en' => 'A']);

        $group->title__tw = 'B';
        $group->save();

        $result = $this->service()->query('group', $group->id, 1, 1);

        $this->assertCount(1, $result['rows']);
        $this->assertSame(['page' => 1, 'size' => 1, 'total' => 2], $result['pagination']);
    }

    public function test_the_create_time_is_formatted_like_the_rest_of_the_admin_api(): void {
        $group = GroupFactory::new()->createOne();

        $row = $this->service()->query('group', $group->id, 1, 20)['rows']->first();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['create_time']);
    }

    public function test_each_row_reports_the_username_and_type_of_its_own_creator(): void {
        $alice = UserFactory::new()->createOne(['username' => 'alice']);
        $bob = UserFactory::new()->createOne(['username' => 'bob']);

        $group = GroupFactory::new()->createOne(['title__tw' => 'A', 'title__en' => 'A']);
        $group->title__tw = 'B';
        $group->save();

        $rows = $this->service()->query('group', $group->id, 1, 20)['rows'];

        ManipulationLog::query()->whereKey($rows->firstWhere('type', 'Created')['id'])->update(['creator_id' => $alice->id]);
        ManipulationLog::query()->whereKey($rows->firstWhere('type', 'Updated')['id'])->update(['creator_id' => $bob->id]);

        $rows = $this->service()->query('group', $group->id, 1, 20)['rows'];

        $this->assertSame('alice', $rows->firstWhere('type', 'Created')['creator']);
        $this->assertSame('User', $rows->firstWhere('type', 'Created')['creator_type']);
        $this->assertSame('bob', $rows->firstWhere('type', 'Updated')['creator']);
        $this->assertSame('User', $rows->firstWhere('type', 'Updated')['creator_type']);
    }

    public function test_a_row_created_by_a_member_or_vendor_still_resolves_its_creator(): void {
        $member = MemberFactory::new()->createOne(['username' => 'the-member']);
        $vendor = VendorFactory::new()->createOne(['username' => 'the-vendor']);

        $group = GroupFactory::new()->createOne(['title__tw' => 'A', 'title__en' => 'A']);
        $group->title__tw = 'B';
        $group->save();

        $rows = $this->service()->query('group', $group->id, 1, 20)['rows'];

        ManipulationLog::query()->whereKey($rows->firstWhere('type', 'Created')['id'])->update(['creator_id' => $member->id]);
        ManipulationLog::query()->whereKey($rows->firstWhere('type', 'Updated')['id'])->update(['creator_id' => $vendor->id]);

        $rows = $this->service()->query('group', $group->id, 1, 20)['rows'];

        $this->assertSame('the-member', $rows->firstWhere('type', 'Created')['creator']);
        $this->assertSame('Member', $rows->firstWhere('type', 'Created')['creator_type']);
        $this->assertSame('the-vendor', $rows->firstWhere('type', 'Updated')['creator']);
        $this->assertSame('Vendor', $rows->firstWhere('type', 'Updated')['creator_type']);
    }

    public function test_a_row_with_no_creator_reports_a_null_creator(): void {
        $group = GroupFactory::new()->createOne();
        $rowId = $this->service()->query('group', $group->id, 1, 20)['rows']->first()['id'];

        ManipulationLog::query()->whereKey($rowId)->update(['creator_id' => null]);

        $row = $this->service()->query('group', $group->id, 1, 20)['rows']->first();

        $this->assertNull($row['creator_id']);
        $this->assertNull($row['creator']);
        $this->assertNull($row['creator_type']);
    }

    public function test_the_options_carry_the_relation_choices_recorded_in_the_page(): void {
        $this->declareRelicColumn();

        $before = Relic::forceCreate(['label' => 'before']);
        $after = Relic::forceCreate(['label' => 'after']);

        Relic::forceCreate(['label' => 'unused']);

        $widget = Widget::forceCreate(['title' => 'Alpha', 'relic_id' => $before->id]);

        $widget->relic_id = $after->id;
        $widget->save();

        $options = $this->service()->query('widget', $widget->id, 1, 20)['options'];

        $this->assertSame(['relic_id'], array_keys($options));
        $this->assertSame(['before', 'after'], array_map(fn (Option $option): string => $option->title, $options['relic_id']));
    }

    public function test_a_column_with_no_recorded_value_carries_no_options(): void {
        $this->declareRelicColumn();

        Relic::forceCreate(['label' => 'unused']);

        $widget = Widget::forceCreate(['title' => 'Alpha']);

        $this->assertSame([], $this->service()->query('widget', $widget->id, 1, 20)['options']);
    }

    public function test_the_options_keep_the_ancestors_of_a_recorded_value(): void {
        $provider = new class implements OptionProvider {

            /**
             * @return list<Option>
             */
            public function options(?Model $model = null, bool $trashed = false, bool $historic = false): array {
                return [
                    new Option([new Option([], 2, 0, 'other'), new Option([], 3, 1, 'recorded')], 1, 0, 'group', selectable: false),
                    new Option([], 4, 1, 'sibling')
                ];
            }

        };

        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['relic_id' => Definition::integer(options: $provider)]));

        $widget = Widget::forceCreate(['title' => 'Alpha', 'relic_id' => 3]);
        $options = $this->service()->query('widget', $widget->id, 1, 20)['options']['relic_id'];

        $this->assertSame(['group'], array_map(fn (Option $option): string => $option->title, $options));
        $this->assertSame(['recorded'], array_map(fn (Option $option): string => $option->title, $options[0]->children));
        $this->assertFalse($options[0]->selectable);
    }

    public function test_the_options_still_name_a_relation_that_was_soft_deleted_after_the_change(): void {
        $this->declareRelicColumn();

        $relic = Relic::forceCreate(['label' => 'gone']);
        $widget = Widget::forceCreate(['title' => 'Alpha', 'relic_id' => $relic->id]);

        $relic->delete();

        $options = $this->service()->query('widget', $widget->id, 1, 20)['options']['relic_id'];

        $this->assertSame(['gone'], array_map(fn (Option $option): string => $option->title, $options));
        $this->assertTrue($options[0]->deleted);
    }

    public function test_a_model_without_option_columns_reports_no_options(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text()]));

        $widget = Widget::forceCreate(['title' => 'Alpha']);

        $this->assertSame([], $this->service()->query('widget', $widget->id, 1, 20)['options']);
    }

    public function test_the_options_ask_for_the_names_as_recorded_without_the_current_state(): void {
        $provider = new class implements OptionProvider {

            /**
             * @return list<Option>
             */
            public function options(?Model $model = null, bool $trashed = false, bool $historic = false): array {
                return [new Option([], 1, 0, $trashed && $historic ? 'as recorded' : 'annotated')];
            }

        };

        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['relic_id' => Definition::integer(options: $provider)]));

        $widget = Widget::forceCreate(['title' => 'Alpha', 'relic_id' => 1]);
        $options = $this->service()->query('widget', $widget->id, 1, 20)['options']['relic_id'];

        $this->assertSame(['as recorded'], array_map(fn (Option $option): string => $option->title, $options));
    }

    public function test_the_options_leave_out_the_auditings(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), ['title' => Definition::text(), ...Definitions::auditings()]));

        $widget = Widget::forceCreate(['title' => 'Alpha']);

        $this->assertSame([], $this->service()->query('widget', $widget->id, 1, 20)['options']);
    }

    public function test_a_model_without_a_declaration_is_refused(): void {
        $widget = Widget::forceCreate(['title' => 'Alpha']);

        $this->refuses('undeclared-model', fn () => $this->service()->query('widget', $widget->id, 1, 20));
        $this->refuses('undeclared-model', fn () => $this->service()->query('widget', $widget->id + 1, 1, 20));
    }

    public function test_resolving_creators_runs_a_single_query_no_matter_how_many_rows_there_are(): void {
        $group = GroupFactory::new()->createOne(['title__tw' => 'A', 'title__en' => 'A']);

        foreach (['B', 'C', 'D', 'E'] as $title) {
            $group->title__tw = $title;
            $group->save();
        }

        $table = (new Operator())->getTable();
        $operatorQueries = 0;

        DB::listen(function ($query) use (&$operatorQueries, $table) {
            if (str_contains($query->sql, $table)) {
                $operatorQueries++;
            }
        });

        $this->service()->query('group', $group->id, 1, 20);

        $this->assertSame(1, $operatorQueries);
    }

}

<?php //>

namespace Tests\Feature\Columns\Options;

use Closure;
use Illuminate\Routing\Router;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Options\BundleOptions;
use MatrixPlatform\Columns\Options\LookupOptions;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Exceptions\ServiceException;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Services\Admin\Crud\CrudService;
use MatrixPlatform\Services\Admin\Crud\ExportService;
use MatrixPlatform\Services\Admin\Crud\GetService;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\NewService;
use MatrixPlatform\Services\Admin\Shared\LookupService;
use MatrixPlatform\Services\Admin\Shared\ManipulationLogService;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\Keepsake;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Widget;
use Tests\Stubs\WidgetController;

class LookupOptionsTest extends FeatureTestCase {

    /**
     * @var array<string, Keepsake>
     */
    private array $keepsakes = [];

    /**
     * @param Router $router
     */
    protected function defineRoutes($router): void {
        $router->middleware(['envelope-api', 'user-api'])
            ->prefix('admin')
            ->group(fn () => ActionRoutes::mount('widget', WidgetController::class));
    }

    protected function setUp(): void {
        parent::setUp();

        $this->useMenuFixtures('base crud');
        $this->actAsRoot();

        app(MetadataRegistry::class)->register(Keepsake::class, new StubDeclaration(new Metadata('keepsake', 'label')));
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), [
            'relic_id' => Definition::integer(options: new LookupOptions(Keepsake::class, ['label'])),
            'secret' => Definition::text(options: new BundleOptions('boolean'))
        ]));

        foreach (['Apple', 'apple pie', 'Banana', 'hidden', '100%_off', 'Cherry'] as $label) {
            $this->keepsakes[$label] = Keepsake::forceCreate(['label' => $label, 'ranking' => 1]);
        }

        $this->keepsakes['Cherry']->delete();
    }

    /**
     * @param list<Option> $options
     * @return list<string>
     */
    private function titles(array $options): array {
        return array_map(fn (Option $option): string => $option->title, $options);
    }

    private function lookup(int $limit = 20): LookupOptions {
        return new LookupOptions(Keepsake::class, ['label'], $limit);
    }

    private function refused(string $field, string $code, Closure $call): void {
        try {
            $call();

            $this->fail('the call was accepted');
        } catch (ServiceException $exception) {
            $this->assertSame([$field => [$code]], array_get_value($exception->getExtra(), 'fields'));
        }
    }

    /**
     * @template T of CrudService
     * @param class-string<T> $service
     * @param list<string> $columns
     * @return T
     */
    private function widgets(string $service, array $columns = ['title', 'relic_id']): CrudService {
        return (new $service(Widget::class))->standalone(true)->columns($columns);
    }

    public function test_a_search_matches_the_listed_columns_within_the_model_scope(): void {
        $this->assertSame(['Apple', 'apple pie'], $this->titles($this->lookup()->search(' APP ')));
        $this->assertSame([], $this->titles($this->lookup()->search('hidden')));
        $this->assertSame([], $this->titles($this->lookup()->search('cherry')));
        $this->assertSame(['100%_off'], $this->titles($this->lookup()->search('%_')));
        $this->assertSame(['100%_off', 'Apple'], $this->titles($this->lookup(2)->search('')));
    }

    public function test_a_search_leaves_out_records_that_are_switched_off(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget', enable: 'enable_time', disable: 'disable_time')));

        Widget::forceCreate(['title' => 'on', 'enable_time' => now()->subDay()]);
        Widget::forceCreate(['title' => 'off']);

        $this->assertSame(['on'], $this->titles((new LookupOptions(Widget::class, ['title']))->search('')));
    }

    public function test_find_and_titled_read_only_the_rows_asked_for(): void {
        $cherry = $this->keepsakes['Cherry']->id;

        $this->assertSame([], $this->lookup()->find([$cherry]));
        $this->assertTrue($this->lookup()->find([$cherry], true)[0]->deleted);
        $this->assertSame([], $this->lookup()->find([$this->keepsakes['hidden']->id], true));
        $this->assertSame([$this->keepsakes['Apple']->id], array_map(fn (Option $option): int|string => $option->id, $this->lookup()->titled('Apple')));
        $this->assertSame([], $this->lookup()->titled('apple'));
        $this->assertSame([], $this->lookup()->options());
    }

    public function test_a_form_carries_only_the_selected_option(): void {
        $widget = Widget::forceCreate(['title' => 'w', 'relic_id' => $this->keepsakes['Apple']->id]);

        $blank = $this->widgets(NewService::class)->new([]);
        $edit = $this->widgets(GetService::class)->get(strval($widget->id));

        $this->assertSame(['lookup', [], 'widget'], [$blank['columns'][1]['presentation'], $blank['columns'][1]['options'], $blank['columns'][1]['lookup']]);
        $this->assertArrayNotHasKey('lookup', $blank['columns'][0]);
        $this->assertSame(['Apple'], $this->titles($edit['columns'][1]['options']));
    }

    public function test_a_list_names_only_the_values_on_its_page(): void {
        Widget::forceCreate(['title' => 'w', 'relic_id' => $this->keepsakes['Banana']->id]);

        $listed = $this->widgets(ListService::class)->list([]);

        $this->assertSame(['Banana'], $this->titles($listed['columns'][1]['options']));
    }

    public function test_a_saved_value_must_be_found_within_the_scope(): void {
        $insert = fn (int $relic): mixed => $this->widgets(InsertService::class)->insert(['title' => 'w', 'relic_id' => $relic]);

        $this->refused('relic_id', 'in', fn () => $insert($this->keepsakes['hidden']->id));
        $this->refused('relic_id', 'in', fn () => $insert(999999));

        $insert($this->keepsakes['Apple']->id);

        $this->assertSame($this->keepsakes['Apple']->id, Widget::query()->sole()->relic_id);
    }

    public function test_an_export_names_the_values_and_an_import_finds_them_by_title(): void {
        Widget::forceCreate(['title' => 'w', 'relic_id' => $this->keepsakes['Cherry']->id]);

        $exported = $this->widgets(ExportService::class)->export([]);

        $this->assertSame('Cherry', $exported['rows'][0]['relic_id']);

        $importer = $this->widgets(ImportService::class, ['*title', 'relic_id']);

        $this->assertNull($importer->template()['columns'][1]['options']);

        $importer->import(['rows' => [['row' => 2, 'values' => ['title' => 'v', 'relic_id' => 'Banana']]]]);

        $this->assertSame($this->keepsakes['Banana']->id, Widget::query()->where('title', 'v')->sole()->relic_id);

        try {
            $this->widgets(ImportService::class, ['*title', 'relic_id'])->import(['rows' => [['row' => 2, 'values' => ['title' => 'x', 'relic_id' => 'hidden']]]]);

            $this->fail('a value outside the scope was imported');
        } catch (ServiceException $exception) {
            $this->assertSame([['row' => 2, 'fields' => ['relic_id' => ['in']]]], $exception->getExtra()['rows']);
        }
    }

    public function test_the_search_endpoint_borrows_the_resource_permission(): void {
        $service = app(LookupService::class);

        $this->assertSame(['Apple', 'apple pie'], $this->titles($service->query('widget', 'relic_id', 'app')));
        $this->refused('name', 'in', fn () => $service->query('widget', 'title', 'w'));
        $this->refused('name', 'in', fn () => $service->query('widget', 'secret', 'y'));
        $this->refused('name', 'in', fn () => $service->query('widget', 'missing', 'w'));

        app()->forgetScopedInstances();
        actor()->setUser(UserFactory::new()->createOne(['id' => 5000, 'permissions' => ['widget' => ['insert' => true]]]));

        $this->assertSame(['Banana'], $this->titles(app(LookupService::class)->query('widget', 'relic_id', 'ban')));

        app()->forgetScopedInstances();
        actor()->setUser(UserFactory::new()->createOne(['id' => 5001, 'permissions' => []]));

        try {
            app(LookupService::class)->query('widget', 'relic_id', 'ban');

            $this->fail('a user without the resource permission searched it');
        } catch (ServiceException $exception) {
            $this->assertSame('permission-denied', $exception->getError());
        }
    }

    public function test_the_history_names_only_the_recorded_values(): void {
        $widget = Widget::forceCreate(['title' => 'w', 'relic_id' => $this->keepsakes['Apple']->id]);

        $widget->relic_id = $this->keepsakes['Cherry']->id;
        $widget->save();

        $options = app(ManipulationLogService::class)->query('widget', $widget->id, 1, 20)['options'];

        $this->assertEqualsCanonicalizing(['Apple', 'Cherry'], $this->titles($options['relic_id']));
    }

}

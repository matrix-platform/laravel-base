<?php //>

namespace Tests\Feature\Services\Admin\Crud;

use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use LogicException;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Options\LookupOptions;
use MatrixPlatform\Jobs\ExportJob;
use MatrixPlatform\Models\Export;
use MatrixPlatform\Models\ExportStatus;
use MatrixPlatform\Models\User;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Services\Admin\Crud\ExportService;
use MatrixPlatform\Support\ExportWriter;
use MatrixPlatform\Support\Metadata;
use MatrixPlatform\Support\MetadataRegistry;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Stubs\Keepsake;
use Tests\Stubs\KeepsakeController;
use Tests\Stubs\OwnKeepsakeController;
use Tests\Stubs\StubDeclaration;
use Tests\Stubs\Widget;
use ZipArchive;

class ExportQueueTest extends FeatureTestCase {

    /**
     * @param Router $router
     */
    protected function defineRoutes($router): void {
        $router->middleware(['envelope-api', 'user-api'])
            ->prefix('admin')
            ->group(function (): void {
                ActionRoutes::mount('keepsake', KeepsakeController::class);
                ActionRoutes::mount('own-keepsake', OwnKeepsakeController::class);
            });
    }

    protected function setUp(): void {
        parent::setUp();

        $this->useMenuFixtures('base crud keepsake');
        $this->actAsRoot();

        Storage::fake(config()->string('matrix.export-disk'));

        app(MetadataRegistry::class)->register(Keepsake::class, new StubDeclaration(new Metadata('keepsake', 'label'), [
            'label' => Definition::text()
        ]));
    }

    /**
     * @return array<string, list<list<string>>>
     */
    private function sheetsOf(string $path): array {
        $reader = new Reader();
        $sheets = [];

        $reader->open($path);

        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];

            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = array_values(array_map(fn (mixed $value): string => is_scalar($value) ? strval($value) : '', $row->toArray()));
            }

            $sheets[$sheet->getName()] = $rows;
        }

        $reader->close();

        return $sheets;
    }

    private function keepsakes(int $count, string $label = 'k'): void {
        Keepsake::query()->insert(array_map(fn (int $index): array => ['label' => sprintf('%s%05d', $label, $index), 'ranking' => $index, 'create_time' => now()], range(1, $count)));
    }

    public function test_a_sync_export_reads_every_row_across_cursor_batches(): void {
        $this->keepsakes(2500);

        $rows = (new ExportService(Keepsake::class))
            ->standalone(true)
            ->columns(['label'])
            ->export([])['rows'];

        $this->assertCount(2500, $rows);
        $this->assertSame(['k00001', 'k02500'], [$rows[0]['label'], $rows[2499]['label']]);
    }

    public function test_lookup_names_are_read_once_per_batch(): void {
        app(MetadataRegistry::class)->register(Widget::class, new StubDeclaration(new Metadata('widget'), [
            'relic_id' => Definition::integer(options: new LookupOptions(Keepsake::class, ['label']))
        ]));

        $this->keepsakes(3);

        $ids = Keepsake::query()
            ->orderBy('id')
            ->pluck('id')
            ->all();

        foreach (range(0, 8) as $index) {
            Widget::forceCreate(['title' => "w{$index}", 'relic_id' => $ids[$index % 3]]);
        }

        $lookups = 0;

        DB::listen(function ($query) use (&$lookups): void {
            $lookups += str_contains($query->sql, 'stub_relic') ? 1 : 0;
        });

        $rows = (new ExportService(Widget::class))
            ->standalone(true)
            ->columns(['title', 'relic_id'])
            ->export([])['rows'];

        $this->assertSame(['k00001', 'k00002', 'k00003', 'k00001'], array_slice(array_column($rows, 'relic_id'), 0, 4));
        $this->assertSame(1, $lookups);
    }

    public function test_a_large_export_is_queued_for_its_user_and_unit(): void {
        Queue::fake();
        config(['matrix.export-sync-limit' => 2]);

        $this->keepsakes(3);

        $user = User::query()->findOrFail(User::ROOT);

        app()->forgetScopedInstances();

        $response = $this->withToken($user->createToken())->postJson('admin/keepsake/export', ['filters' => []]);

        $response->assertJsonPath('data.queued', true);

        $export = Export::query()->sole();

        $this->assertSame(['keepsake', ExportStatus::Queued, User::ROOT], [$export->prefix, $export->status, $export->creator_id]);
        $this->assertSame($export->id, $response->json('data.id'));
        Queue::assertPushed(ExportJob::class, fn (ExportJob $job): bool => $job->id === $export->id);

        config(['matrix.export-sync-limit' => 3]);

        app()->forgetScopedInstances();

        $this->withToken($user->createToken())
            ->postJson('admin/keepsake/export')
            ->assertJsonCount(3, 'data.rows');
    }

    public function test_a_large_export_stays_synchronous_when_the_queue_is_off(): void {
        Queue::fake();
        config(['matrix.export-queue' => false, 'matrix.export-sync-limit' => 2]);

        $this->keepsakes(3);

        $user = User::query()->findOrFail(User::ROOT);

        app()->forgetScopedInstances();

        $this->withToken($user->createToken())
            ->postJson('admin/keepsake/export')
            ->assertJsonCount(3, 'data.rows');

        $this->assertSame(0, Export::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_the_job_writes_the_file_within_the_model_scope(): void {
        $this->keepsakes(2);
        Keepsake::forceCreate(['label' => 'hidden', 'ranking' => 9]);

        $export = new Export();

        $export->forceFill(['prefix' => 'keepsake', 'params' => [], 'input' => [], 'title' => 'Keepsakes', 'status' => ExportStatus::Queued])->save();

        app()->forgetScopedInstances();
        actor()->setUser(UserFactory::new()->createOne(['id' => 5000]));
        (new ExportJob($export->id))->handle();

        $export->refresh();

        $this->assertSame([ExportStatus::Done, 2], [$export->status, $export->row_count]);

        $path = Storage::disk(config()->string('matrix.export-disk'))->path(strval($export->path));

        $this->assertSame(['Data' => [['{label}'], ['k00001'], ['k00002']]], $this->sheetsOf($path));
    }

    public function test_the_job_runs_as_the_user_who_asked_for_it(): void {
        $owner = UserFactory::new()->createOne(['id' => 5001]);

        Keepsake::forceCreate(['label' => 'u5001-mine', 'ranking' => 1]);
        Keepsake::forceCreate(['label' => 'u5002-theirs', 'ranking' => 2]);

        $export = new Export();

        $export->forceFill(['prefix' => 'own-keepsake', 'params' => [], 'input' => [], 'title' => 'Mine', 'status' => ExportStatus::Queued])->save();

        Export::query()
            ->whereKey($export->id)
            ->update(['creator_id' => $owner->id]);

        app()->forgetScopedInstances();
        actor()->setUser(UserFactory::new()->createOne(['id' => 5002]));
        (new ExportJob($export->id))->handle();

        $path = Storage::disk(config()->string('matrix.export-disk'))->path(strval($export->refresh()->path));

        $this->assertSame(['Data' => [['{label}'], ['u5001-mine']]], $this->sheetsOf($path));
    }

    public function test_the_job_fails_cleanly_when_the_resource_is_gone(): void {
        $export = new Export();

        $export->forceFill(['prefix' => 'missing', 'params' => [], 'input' => [], 'title' => 'Gone', 'status' => ExportStatus::Queued])->save();

        $this->withoutExceptionHandling();
        (new ExportJob($export->id))->handle();

        $this->assertSame(ExportStatus::Failed, $export->refresh()->status);
    }

    public function test_a_writer_starts_a_new_sheet_with_the_titles_once_one_is_full(): void {
        $path = tempnam(sys_get_temp_dir(), 'sheets');
        $writer = new ExportWriter(strval($path), 2);

        $writer->open(['name']);

        foreach (['a', 'b', 'c', '=1+1', '007'] as $value) {
            $writer->add([$value]);
        }

        $writer->close();

        $this->assertSame([
            'Data' => [['name'], ['a'], ['b']],
            'Data 2' => [['name'], ['c'], ['=1+1']],
            'Data 3' => [['name'], ['007']]
        ], $this->sheetsOf(strval($path)));

        $zip = new ZipArchive();

        $zip->open(strval($path));

        $this->assertStringNotContainsString('<f>', strval($zip->getFromName('xl/worksheets/sheet2.xml')));

        $zip->close();
        unlink(strval($path));
    }

    public function test_users_list_and_download_only_their_own_recent_exports(): void {
        $disk = Storage::disk(config()->string('matrix.export-disk'));
        $mine = UserFactory::new()->createOne(['id' => 5001]);
        $other = UserFactory::new()->createOne(['id' => 5002]);
        $made = function (User $owner, string $title, int $days) use ($disk): Export {
            $export = new Export();

            $export->forceFill([
                'prefix' => 'keepsake',
                'params' => [],
                'input' => [],
                'title' => $title,
                'status' => ExportStatus::Done,
                'row_count' => 1,
                'path' => "exports/{$title}.xlsx"
            ])->save();
            Export::query()
                ->whereKey($export->id)
                ->update(['create_time' => now()->subDays($days), 'creator_id' => $owner->id]);
            $disk->put("exports/{$title}.xlsx", 'xlsx');

            return $export;
        };

        $recent = $made($mine, 'recent', 1);
        $made($mine, 'old', 8);
        $foreign = $made($other, 'foreign', 1);
        $token = $mine->createToken();

        app()->forgetScopedInstances();

        $this->withToken($token)
            ->postJson('admin/user/exports')
            ->assertJsonPath('data.*.title', ['recent']);
        $this->withToken($token)
            ->get("admin/user/exports/{$recent->id}/download")
            ->assertOk()
            ->assertDownload();
        $this->withToken($token)
            ->get("admin/user/exports/{$foreign->id}/download")
            ->assertNotFound();

        $this->artisanCommand('matrix:prune-exports')->assertSuccessful();

        $this->assertSame(['recent', 'foreign'], Export::query()->orderBy('id')->pluck('title')->all());
        $this->assertFalse($disk->exists('exports/old.xlsx'));
    }

    public function test_an_export_whose_worker_died_is_marked_failed(): void {
        $made = function (ExportStatus $status): Export {
            $export = new Export();

            $export->forceFill(['prefix' => 'keepsake', 'params' => [], 'input' => [], 'title' => 'Dead', 'status' => $status])->save();

            return $export;
        };

        $running = $made(ExportStatus::Running);
        $done = $made(ExportStatus::Done);

        (new ExportJob($running->id))->failed(new LogicException('killed'));
        (new ExportJob($done->id))->failed(null);

        $this->assertSame([ExportStatus::Failed, 'killed'], [$running->refresh()->status, $running->error]);
        $this->assertSame(ExportStatus::Done, $done->refresh()->status);
    }

}

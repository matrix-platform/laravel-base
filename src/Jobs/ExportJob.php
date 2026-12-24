<?php //>

namespace MatrixPlatform\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Storage;
use LogicException;
use MatrixPlatform\Http\Controllers\Admin\CrudController;
use MatrixPlatform\Models\Export;
use MatrixPlatform\Models\ExportStatus;
use MatrixPlatform\Models\User;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Support\CurrentUnit;
use MatrixPlatform\Support\ExportWriter;
use Throwable;

class ExportJob implements ShouldQueue {

    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(public int $id) {
        $this->afterCommit();
    }

    /**
     * Called by the queue when the worker was killed or timed out, which leaves handle() no chance to say so.
     */
    public function failed(?Throwable $exception): void {
        $export = Export::query()->find($this->id);

        if ($export instanceof Export && in_array($export->status, [ExportStatus::Queued, ExportStatus::Running], true)) {
            $export->forceFill(['status' => ExportStatus::Failed, 'error' => $exception?->getMessage()])->save();
        }
    }

    public function handle(): void {
        $export = Export::query()->find($this->id);

        if (!$export instanceof Export || $export->status !== ExportStatus::Queued) {
            return;
        }

        $export->status = ExportStatus::Running;
        $export->save();

        $file = tempnam(sys_get_temp_dir(), 'matrix-export');

        try {
            $this->assume($export);

            $count = $this->controller($export)
                ->exporter($export->prefix, $export->params)
                ->write($export->input, new ExportWriter(strval($file)));
            $path = "exports/{$export->id}.xlsx";
            $stream = fopen(strval($file), 'r');

            if ($stream === false) {
                throw new LogicException('The export file cannot be read back');
            }

            Storage::disk(config()->string('matrix.export-disk'))->writeStream($path, $stream);
            fclose($stream);

            $export->forceFill(['status' => ExportStatus::Done, 'row_count' => $count, 'path' => $path])->save();
        } catch (Throwable $exception) {
            $export->forceFill(['status' => ExportStatus::Failed, 'error' => $exception->getMessage()])->save();

            report($exception);
        } finally {
            if (is_string($file) && is_file($file)) {
                unlink($file);
            }
        }
    }

    private function assume(Export $export): void {
        app()->forgetScopedInstances();

        actor()->setUser(User::query()->findOrFail($export->creator_id));

        if ($export->unit_id === null) {
            request()->headers->remove(CurrentUnit::HEADER);
        } else {
            request()->headers->set(CurrentUnit::HEADER, strval($export->unit_id));
        }
    }

    private function controller(Export $export): CrudController {
        $class = ActionRoutes::controller($export->prefix);
        $controller = $class === null ? null : app($class);

        if (!$controller instanceof CrudController) {
            throw new LogicException("No resource is mounted at {$export->prefix}");
        }

        return $controller;
    }

}

<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use MatrixPlatform\Attributes\Action;
use MatrixPlatform\Http\Controllers\BaseController;
use MatrixPlatform\Models\Export;
use MatrixPlatform\Models\ExportStatus;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportController extends BaseController {

    #[Action(scope: 'raw', transaction: false)]
    public function download(Request $request): StreamedResponse {
        $export = $this->owned()
            ->whereKey(intval($request->route('id')))
            ->first();

        if (!$export instanceof Export || $export->status !== ExportStatus::Done || $export->path === null) {
            error('data-not-found', 404);
        }

        return Storage::disk(config()->string('matrix.export-disk'))->download($export->path, "{$export->title}_{$export->create_time->format('YmdHis')}.xlsx");
    }

    /**
     * @return list<array<string, mixed>>
     */
    #[Action('')]
    public function list(): array {
        return array_values($this->owned()
            ->orderByDesc('id')
            ->get()
            ->map(fn (Export $export): array => [
                'id' => $export->id,
                'title' => $export->title,
                'status' => strtolower($export->status->name),
                'row_count' => $export->row_count,
                'create_time' => $export->create_time->format(config()->string('matrix.datetime-format'))
            ])
            ->all());
    }

    /**
     * @return Builder<Export>
     */
    private function owned(): Builder {
        return Export::query()
            ->where('creator_id', actor()->requireUser()->id)
            ->where('create_time', '>=', now()->subDays(config()->integer('matrix.export-retention-days')));
    }

}

<?php //>

namespace MatrixPlatform\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use MatrixPlatform\Models\Export;

class PruneExportsCommand extends Command {

    protected $description = 'Delete exports and their files once they pass the retention period';

    protected $signature = 'matrix:prune-exports';

    public function handle(): int {
        $disk = Storage::disk(config()->string('matrix.export-disk'));
        $count = 0;

        Export::query()
            ->where('create_time', '<', now()->subDays(config()->integer('matrix.export-retention-days')))
            ->lazyById()
            ->each(function (Export $export) use ($disk, &$count): void {
                if ($export->path !== null) {
                    $disk->delete($export->path);
                }

                $export->delete();
                $count++;
            });

        $this->info("Pruned {$count} exports");

        return self::SUCCESS;
    }

}

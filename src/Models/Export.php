<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $prefix
 * @property array<string, mixed> $params
 * @property array<string, mixed> $input
 * @property string $title
 * @property ?int $unit_id
 * @property ExportStatus $status
 * @property ?int $row_count
 * @property ?string $path
 * @property ?string $error
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
class Export extends BaseModel {

    const TRACEABLE = false;

    protected $table = 'base_export';

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'input' => 'array',
            'params' => 'array',
            'status' => ExportStatus::class
        ];
    }

}

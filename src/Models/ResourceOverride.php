<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Support\Carbon;
use MatrixPlatform\Models\Casts\HoldsSettings;
use MatrixPlatform\Models\Casts\SealedSettings;
use MatrixPlatform\Support\Secrets;

/**
 * @property int $id
 * @property string $bundle
 * @property array<string, mixed> $data
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
class ResourceOverride extends BaseModel implements HoldsSettings {

    protected $table = 'base_resource_override';

    public function settingsBundle(): string {
        return $this->bundle;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'data' => SealedSettings::class
        ];
    }

    protected function redacted(array $snapshot): array {
        $data = array_get_value($snapshot, 'data');

        if (is_array($data)) {
            $snapshot['data'] = app(Secrets::class)->mask($this->bundle, $data, SealedSettings::decode($this->getRawOriginal('data')), SealedSettings::decode($this->getAttributes()['data']));
        }

        return $snapshot;
    }

}

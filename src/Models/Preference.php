<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Support\Carbon;
use MatrixPlatform\Models\Casts\HoldsSettings;
use MatrixPlatform\Models\Casts\SealedSettings;

/**
 * @property int $id
 * @property IdentityType $identity_type
 * @property int $identity_id
 * @property array<string, mixed> $data
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
class Preference extends BaseModel implements HoldsSettings {

    const TRACEABLE = false;

    protected $attributes = [
        'data' => '{}'
    ];

    protected $table = 'base_preference';

    public function settingsBundle(): string {
        return 'cfg/preference-' . strtolower($this->identity_type->value);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'data' => SealedSettings::class,
            'identity_type' => IdentityType::class
        ];
    }

}

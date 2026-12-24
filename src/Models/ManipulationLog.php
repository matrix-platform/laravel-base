<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Support\Carbon;
use LogicException;
use MatrixPlatform\Attributes\Declared;
use MatrixPlatform\Models\Declarations\ManipulationLogDeclaration;
use MatrixPlatform\Models\Generators\CreatorAddress;
use MatrixPlatform\Models\Generators\CreatorEndpoint;
use MatrixPlatform\Models\Generators\CreatorUnit;

/**
 * @property int $id
 * @property ManipulationType $type
 * @property ?string $endpoint
 * @property ?string $ip
 * @property string $data_type
 * @property string $data_id
 * @property-read ?array<string, mixed> $before
 * @property-write array<string, mixed>|object|null $before
 * @property-read ?array<string, mixed> $after
 * @property-write array<string, mixed>|object|null $after
 * @property ?int $unit_id
 * @property ?int $creator_id
 * @property Carbon $create_time
 */
#[Declared(ManipulationLogDeclaration::class)]
class ManipulationLog extends BaseModel {

    const TRACEABLE = false;
    const UPDATED_AT = null;
    const UPDATED_BY = null;

    protected static function booted(): void {
        parent::booted();

        static::updating(fn () => throw new LogicException('Manipulation logs are append-only and cannot be updated'));
        static::deleting(fn () => throw new LogicException('Manipulation logs are append-only and cannot be deleted'));
    }

    protected array $generators = [
        'endpoint' => CreatorEndpoint::class,
        'ip' => CreatorAddress::class,
        'unit_id' => CreatorUnit::class
    ];

    protected $table = 'base_manipulation_log';

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'after' => 'array',
            'before' => 'array',
            'type' => ManipulationType::class
        ];
    }

}

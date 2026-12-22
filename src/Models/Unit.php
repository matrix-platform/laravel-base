<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use MatrixPlatform\Attributes\Declared;
use MatrixPlatform\Models\Concerns\GuardedByDelegation;
use MatrixPlatform\Models\Declarations\UnitDeclaration;
use MatrixPlatform\Support\UnitLocks;
use MatrixPlatform\Support\UnitTree;

/**
 * @property int $id
 * @property ?int $parent_id
 * @property ?string $title__tw
 * @property ?string $title__en
 * @property ?array<string, mixed> $data
 * @property ?Carbon $enable_time
 * @property ?Carbon $disable_time
 * @property int $ranking
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
#[Declared(UnitDeclaration::class)]
class Unit extends BaseModel {

    use GuardedByDelegation;

    protected static function booted(): void {
        parent::booted();

        static::creating(UnitLocks::creating(...));
        static::deleting(UnitLocks::deleting(...));
        static::updating(UnitLocks::updating(...));
        static::deleted(fn () => app()->forgetInstance(UnitTree::class));
        static::saved(fn () => app()->forgetInstance(UnitTree::class));
    }

    protected $table = 'base_unit';

    /**
     * @return HasMany<Unit, $this>
     */
    public function children(): HasMany {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<GroupUnit, $this>
     */
    public function groupUnits(): HasMany {
        return $this->hasMany(GroupUnit::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function parent(): BelongsTo {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<UserUnit, $this>
     */
    public function userUnits(): HasMany {
        return $this->hasMany(UserUnit::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'data' => 'array',
            'disable_time' => 'datetime',
            'enable_time' => 'datetime'
        ];
    }

}

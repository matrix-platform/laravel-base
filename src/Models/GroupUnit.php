<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use MatrixPlatform\Attributes\Declared;
use MatrixPlatform\Models\Casts\PermissionMap;
use MatrixPlatform\Models\Concerns\GuardedByDelegation;
use MatrixPlatform\Models\Declarations\GroupUnitDeclaration;

/**
 * @property int $id
 * @property int $group_id
 * @property int $unit_id
 * @property-read array<string, array<string, bool>> $permissions
 * @property-write array<string, mixed>|object|null $permissions
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
#[Declared(GroupUnitDeclaration::class)]
class GroupUnit extends BaseModel {

    use GuardedByDelegation;

    protected $attributes = [
        'permissions' => '{}'
    ];

    protected $table = 'base_group_unit';

    /**
     * @return BelongsTo<Group, $this>
     */
    public function group(): BelongsTo {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'permissions' => PermissionMap::class
        ];
    }

}

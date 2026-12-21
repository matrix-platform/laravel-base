<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use MatrixPlatform\Attributes\Declared;
use MatrixPlatform\Models\Casts\PermissionMap;
use MatrixPlatform\Models\Concerns\AssignsGroups;
use MatrixPlatform\Models\Declarations\UserUnitDeclaration;

/**
 * @property int $id
 * @property int $user_id
 * @property int $unit_id
 * @property list<int>|null $group_ids
 * @property-read array<string, array<string, bool>> $permissions
 * @property-write array<string, mixed>|object|null $permissions
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
#[Declared(UserUnitDeclaration::class)]
class UserUnit extends BaseModel {

    use AssignsGroups;

    protected $attributes = [
        'permissions' => '{}'
    ];

    protected $table = 'base_user_unit';

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo {
        return $this->belongsTo(Unit::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'group_ids' => 'array',
            'permissions' => PermissionMap::class
        ];
    }

}

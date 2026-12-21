<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use MatrixPlatform\Attributes\Declared;
use MatrixPlatform\Models\Builders\UserBuilder;
use MatrixPlatform\Models\Casts\PermissionMap;
use MatrixPlatform\Models\Concerns\AssignsGroups;
use MatrixPlatform\Models\Declarations\UserDeclaration;
use MatrixPlatform\Support\PermissionSources;

/**
 * @property int $id
 * @property string $username
 * @property ?string $password
 * @property ?string $name
 * @property ?string $mail
 * @property ?string $phone
 * @property list<int>|null $group_ids
 * @property ?string $secret
 * @property ?Carbon $confirmed_time
 * @property-read array<string, array<string, bool>> $permissions
 * @property-write array<string, mixed>|object|null $permissions
 * @property ?Carbon $enable_time
 * @property ?Carbon $disable_time
 * @property bool $disabled
 * @property ?int $creator_id
 * @property Carbon $create_time
 * @property ?int $updater_id
 * @property ?Carbon $update_time
 */
#[Declared(UserDeclaration::class)]
class User extends BaseModel {

    use AssignsGroups;

    const ROOT = 1;

    /**
     * @param iterable<int, ?int> $ids
     * @return array<int, string>
     */
    public static function usernames(iterable $ids): array {
        $unique = collect($ids)
            ->filter()
            ->unique()
            ->values();

        return $unique->isEmpty() ? [] : self::query()->whereIn('id', $unique)->pluck('username', 'id')->all();
    }

    protected $attributes = [
        'disabled' => false,
        'group_ids' => '[]',
        'permissions' => '{}'
    ];

    protected $hidden = [
        'password',
        'secret'
    ];

    protected $table = 'base_user';

    protected array $untraceable = ['password', 'secret'];

    public function createToken(): string {
        return AuthToken::issue(IdentityType::User, $this->id);
    }

    /**
     * @return list<int>
     */
    public function groupIds(?int $unit = null): array {
        if (config('matrix.units') !== true) {
            return $this->group_ids ?: [];
        }

        $ids = $this->group_ids ?: [];

        if ($unit !== null) {
            foreach (app(PermissionSources::class)->of($this, $unit) as $source) {
                if ($source['kind'] === 'group' && $source['group'] !== null) {
                    $ids[] = $source['group']->id;
                }
            }
        } else {
            foreach ($this->userUnits()->get(['group_ids']) as $assignment) {
                array_push($ids, ...$assignment->group_ids ?: []);
            }
        }

        $ids = array_values(array_unique($ids));

        sort($ids);

        return $ids;
    }

    /**
     * @return Collection<int, Group>
     */
    public function groups(?int $unit = null): Collection {
        $ids = $this->groupIds($unit);

        if ($ids === []) {
            return new Collection();
        }

        return Group::query()
            ->whereKey($ids)
            ->orderBy('id')
            ->get();
    }

    public function hasMfaEnabled(): bool {
        return $this->confirmed_time !== null;
    }

    public function inGroup(int $id, ?int $unit = null): bool {
        return in_array($id, $this->groupIds($unit), true);
    }

    /**
     * @return HasMany<UserLog, $this>
     */
    public function logins(): HasMany {
        return $this->logs()->where('type', UserLogType::Login);
    }

    /**
     * @return HasMany<UserLog, $this>
     */
    public function logs(): HasMany {
        return $this->hasMany(UserLog::class);
    }

    public function newEloquentBuilder($query): UserBuilder {
        return new UserBuilder($query);
    }

    /**
     * @return HasMany<UserUnit, $this>
     */
    public function userUnits(): HasMany {
        return $this->hasMany(UserUnit::class);
    }

    /**
     * @param array<string, mixed>|null $content
     */
    public function writeLog(UserLogType $type, ?array $content = null): void {
        $log = new UserLog();

        $log->user_id = $this->id;
        $log->type = $type;
        $log->content = $content;

        $log->save();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array {
        return [
            'confirmed_time' => 'datetime',
            'disable_time' => 'datetime',
            'disabled' => 'boolean',
            'enable_time' => 'datetime',
            'group_ids' => 'array',
            'password' => 'hashed',
            'permissions' => PermissionMap::class,
            'secret' => 'encrypted'
        ];
    }

}

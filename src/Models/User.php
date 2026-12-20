<?php //>

namespace MatrixPlatform\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use MatrixPlatform\Attributes\Declared;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\Builders\UserBuilder;
use MatrixPlatform\Models\Casts\PermissionMap;
use MatrixPlatform\Models\Declarations\UserDeclaration;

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

    /**
     * @param list<int> $ids
     */
    public function assignGroups(array $ids): bool {
        $existing = $this->groupQuery($ids)
            ->pluck('id')
            ->all();

        if (array_diff($ids, $existing, $this->getOriginal('group_ids') ?: []) !== []) {
            return false;
        }

        $this->setAttribute('group_ids', $existing);

        return true;
    }

    public function createToken(): string {
        return AuthToken::issue(IdentityType::User, $this->id);
    }

    /**
     * @return Collection<int, Group>
     */
    public function groups(): Collection {
        $ids = $this->groupIds();

        if ($ids === []) {
            return new Collection();
        }

        return $this->groupQuery($ids)->get();
    }

    public function hasMfaEnabled(): bool {
        return $this->confirmed_time !== null;
    }

    public function inGroup(int $id): bool {
        return in_array($id, $this->groupIds(), true);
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

    /**
     * @return list<int>
     */
    private function groupIds(): array {
        return $this->group_ids ?: [];
    }

    /**
     * @param list<int> $ids
     * @return BaseBuilder<Group>
     */
    private function groupQuery(array $ids): BaseBuilder {
        return Group::query()
            ->whereKey($ids)
            ->orderBy('id');
    }

}

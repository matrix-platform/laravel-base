<?php //>

namespace MatrixPlatform\Support;

use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;

class UnitDelegation {

    public static function guard(): void {
        if (app(self::class)->restricted()) {
            error('permission-denied', 403);
        }
    }

    /**
     * @var array<string, array<string, bool>>|null
     */
    private ?array $grants = null;

    /**
     * @var list<int>|null
     */
    private ?array $groupIds = null;

    /**
     * @var list<array{kind: string, group: ?\MatrixPlatform\Models\Group, unit: ?int, permissions: array<string, array<string, bool>>}>|null
     */
    private ?array $sources = null;

    /**
     * @param list<int> $before
     * @param list<int> $after
     */
    public function allowsGroups(array $before, array $after): bool {
        return array_diff($after, $before, $this->groupIds()) === [];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function allowsPermissions(array $before, array $after): bool {
        return $this->within($after, array_replace_recursive($before, $this->grants()));
    }

    public function covers(User $user): bool {
        foreach ($this->unitsAddingPermissions($user) as $unit) {
            if (!$this->within($this->permissions($user, $unit), $this->permissions(actor()->requireUser(), $unit))) {
                return false;
            }
        }

        return true;
    }

    public function manages(int $userId): bool {
        return $userId !== actor()->requireUser()->id
            && AdminLevel::of($userId) === AdminLevel::Regular
            && UserUnit::query()->where('user_id', $userId)->whereIn('unit_id', $this->reach())->exists();
    }

    /**
     * @return list<int>
     */
    public function reach(): array {
        return app(CurrentUnit::class)->subtree();
    }

    public function restricted(): bool {
        $user = actor()->user();

        return config('matrix.units') === true && $user !== null && AdminLevel::of($user->id) === AdminLevel::Regular;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function grants(): array {
        if ($this->grants === null) {
            $this->grants = array_replace_recursive([], ...array_column($this->sources(), 'permissions'));
        }

        return $this->grants;
    }

    /**
     * @return list<int>
     */
    private function groupIds(): array {
        if ($this->groupIds === null) {
            $this->groupIds = [];

            foreach ($this->sources() as $source) {
                if ($source['kind'] === 'group' && $source['group'] !== null) {
                    $this->groupIds[] = $source['group']->id;
                }
            }
        }

        return $this->groupIds;
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function permissions(User $user, int $unit): array {
        return array_replace_recursive([], ...array_column(app(PermissionSources::class)->of($user, $unit), 'permissions'));
    }

    /**
     * @return list<array{kind: string, group: ?\MatrixPlatform\Models\Group, unit: ?int, permissions: array<string, array<string, bool>>}>
     */
    private function sources(): array {
        if ($this->sources === null) {
            $this->sources = app(PermissionSources::class)->of(actor()->requireUser(), app(CurrentUnit::class)->id());
        }

        return $this->sources;
    }

    /**
     * @return list<int>
     */
    private function unitsAddingPermissions(User $user): array {
        $tree = app(UnitTree::class);
        $assigned = UserUnit::query()
            ->where('user_id', $user->id)
            ->pluck('unit_id')
            ->all();
        $extended = GroupUnit::query()
            ->distinct()
            ->pluck('unit_id')
            ->all();
        $workable = array_merge([], ...array_map(fn (int $id): array => $tree->subtree($id), $assigned));

        return array_values(array_unique([...$assigned, ...array_intersect($extended, $workable)]));
    }

    /**
     * @param array<string, mixed> $permissions
     * @param array<string, mixed> $limit
     */
    private function within(array $permissions, array $limit): bool {
        foreach ($permissions as $path => $actions) {
            foreach (is_array($actions) ? $actions : [] as $action => $granted) {
                if ($granted === true && !isset($limit[$path][$action])) {
                    return false;
                }
            }
        }

        return true;
    }

}

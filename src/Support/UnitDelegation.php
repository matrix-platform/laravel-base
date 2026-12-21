<?php //>

namespace MatrixPlatform\Support;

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
        $grants = $this->grants();

        foreach ($after as $path => $actions) {
            foreach (is_array($actions) ? $actions : [] as $action => $granted) {
                if ($granted === true && !isset($before[$path][$action]) && !isset($grants[$path][$action])) {
                    return false;
                }
            }
        }

        return true;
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
     * @return list<array{kind: string, group: ?\MatrixPlatform\Models\Group, unit: ?int, permissions: array<string, array<string, bool>>}>
     */
    private function sources(): array {
        if ($this->sources === null) {
            $this->sources = app(PermissionSources::class)->of(actor()->requireUser(), app(CurrentUnit::class)->id());
        }

        return $this->sources;
    }

}

<?php //>

namespace MatrixPlatform\Services\Admin;

use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\User;
use MatrixPlatform\Support\AdminLevel;
use MatrixPlatform\Support\AdminPermission;
use MatrixPlatform\Support\Menus;
use MatrixPlatform\Support\PermissionSources;
use MatrixPlatform\Support\PermissionTree;
use MatrixPlatform\Support\Subject;
use MatrixPlatform\Support\UnitDelegation;
use MatrixPlatform\Support\UnitTree;

class EffectivePermissionService {

    public function __construct(private Subject $subject) {}

    /**
     * @return array{username: string, breadcrumbs: list<array{title: string, path: ?string}>, all: bool, unit: ?int, units: list<array{id: int, parent_id: ?int, title: ?string}>, rows: list<array<string, mixed>>}
     */
    public function describe(User $user, mixed $unit): array {
        $tree = app(UnitTree::class);
        $delegation = app(UnitDelegation::class);
        $units = $delegation->restricted() ? array_values(array_intersect($tree->active(), $delegation->reach())) : $tree->active();
        $selected = $this->selected($unit, $units, $user);
        $all = AdminLevel::of($user->id) !== AdminLevel::Regular;

        return [
            'username' => $user->username,
            'breadcrumbs' => $this->breadcrumbs($user),
            'all' => $all,
            'unit' => $selected,
            'units' => $tree->describe($units),
            'rows' => $all ? [] : $this->rows($user, $selected)
        ];
    }

    /**
     * @return list<array{title: string, path: ?string}>
     */
    private function breadcrumbs(User $user): array {
        $menus = app(Menus::class);
        $menu = app(AdminPermission::class)->getCurrentMenu();
        $crumbs = [];

        while ($menu !== null) {
            $crumbs[] = ['title' => $menu->title(), 'path' => $menu->tag === null ? null : str_replace('{id}', strval($user->id), $menu->path)];

            $menu = $menus->above($menu);
        }

        return array_reverse($crumbs);
    }

    /**
     * @return list<array{path: string, title: ?string, action: string, sources: list<array{kind: string, group: ?string, unit: ?string}>}>
     */
    private function rows(User $user, ?int $unit): array {
        $sources = app(PermissionSources::class)->of($user, $unit);
        $tree = app(UnitTree::class);
        $menus = app(Menus::class);
        $rows = [];

        foreach (app(PermissionTree::class)->grants() as $path => $actions) {
            foreach (array_keys($actions) as $action) {
                $granting = array_values(array_filter($sources, fn (array $source): bool => isset($source['permissions'][$path][$action]) && $source['permissions'][$path][$action] === true));

                if ($granting === []) {
                    continue;
                }

                $rows[] = [
                    'path' => $path,
                    'title' => $menus->node($path)?->title(),
                    'action' => i18n("permission.{$action}"),
                    'sources' => array_map(fn (array $source): array => [
                        'kind' => $source['kind'],
                        'group' => $source['group'] === null ? null : $this->subject->title($source['group']),
                        'unit' => $this->unitTitle($tree, $source['unit'])
                    ], $granting)
                ];
            }
        }

        return $rows;
    }

    /**
     * @param list<int> $ordered
     */
    private function selected(mixed $unit, array $ordered, User $user): ?int {
        if ($unit === null || $unit === '') {
            $assigned = array_values(array_intersect($ordered, $user->userUnits()->pluck('unit_id')->all()));
            $first = $assigned === [] ? $ordered : $assigned;

            return $first === [] ? null : $first[0];
        }

        $keys = BaseBuilder::keys($unit);

        if ($keys === null || !in_array($keys[0], $ordered, true)) {
            invalid('unit_id', 'in');
        }

        return $keys[0];
    }

    private function unitTitle(UnitTree $tree, ?int $id): ?string {
        $unit = $id === null ? null : $tree->unit($id);

        return $unit === null ? null : $this->subject->title($unit);
    }

}

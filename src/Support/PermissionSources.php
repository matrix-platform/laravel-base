<?php //>

namespace MatrixPlatform\Support;

use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;

class PermissionSources {

    /**
     * @return list<array{kind: string, group: ?Group, unit: ?int, permissions: array<string, array<string, bool>>}>
     */
    public function of(User $user, ?int $unit): array {
        $lineage = $unit === null ? [] : app(UnitTree::class)->lineage($unit);
        $assignments = $lineage === [] ? [] : UserUnit::query()
            ->where('user_id', $user->id)
            ->whereIn('unit_id', $lineage)
            ->orderBy('id')
            ->get()
            ->all();
        $held = [];

        foreach ($user->group_ids ?: [] as $id) {
            $held[$id][] = null;
        }

        foreach ($assignments as $assignment) {
            foreach ($assignment->group_ids ?: [] as $id) {
                $held[$id][] = $assignment->unit_id;
            }
        }

        $groups = $held === [] ? [] : Group::query()
            ->whereKey(array_keys($held))
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();
        $sources = [];

        foreach ($groups as $group) {
            foreach (array_unique($held[$group->id]) as $at) {
                $sources[] = ['kind' => 'group', 'group' => $group, 'unit' => $at, 'permissions' => $group->permissions];
            }
        }

        foreach ($groups === [] || $lineage === [] ? [] : GroupUnit::query()->whereIn('group_id', array_keys($groups))->whereIn('unit_id', $lineage)->orderBy('id')->get() as $row) {
            $sources[] = ['kind' => 'group-unit', 'group' => $groups[$row->group_id], 'unit' => $row->unit_id, 'permissions' => $row->permissions];
        }

        $sources[] = ['kind' => 'user', 'group' => null, 'unit' => null, 'permissions' => $user->permissions];

        foreach ($assignments as $assignment) {
            $sources[] = ['kind' => 'user-unit', 'group' => null, 'unit' => $assignment->unit_id, 'permissions' => $assignment->permissions];
        }

        return $sources;
    }

}

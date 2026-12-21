<?php //>

namespace MatrixPlatform\Models\Concerns;

use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\Group;

trait AssignsGroups {

    /**
     * @param list<int> $ids
     */
    public function assignGroups(array $ids): bool {
        $existing = Group::query()
            ->whereKey($ids)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if (array_diff($ids, $existing, $this->getOriginal('group_ids') ?: []) !== []) {
            return false;
        }

        $this->setAttribute('group_ids', $existing);

        return true;
    }

    public function guardGroups(): void {
        $ids = BaseBuilder::keys($this->getAttribute('group_ids'));

        if ($ids === null || !$this->assignGroups($ids)) {
            invalid('group_ids', 'in');
        }
    }

}

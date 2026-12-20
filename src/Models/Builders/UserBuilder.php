<?php //>

namespace MatrixPlatform\Models\Builders;

use MatrixPlatform\Models\User;

/**
 * @extends BaseBuilder<User>
 */
class UserBuilder extends BaseBuilder {

    public function whereEnabled(): static {
        return $this->where('disabled', false)->whereActive();
    }

    /**
     * @param list<int> $ids
     */
    public function whereInGroups(array $ids): static {
        if ($ids === []) {
            return $this->whereRaw('1 = 0');
        }

        $column = $this->qualifyColumn('group_ids');

        return $this->where(function (self $query) use ($column, $ids): void {
            foreach ($ids as $id) {
                $query->orWhereJsonContains($column, $id);
            }
        });
    }

}

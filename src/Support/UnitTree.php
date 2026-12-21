<?php //>

namespace MatrixPlatform\Support;

use MatrixPlatform\Models\Unit;

class UnitTree {

    /**
     * @var list<int>|null
     */
    private ?array $active = null;

    /**
     * @var array<int, list<int>>|null
     */
    private ?array $children = null;

    /**
     * @var array<int, Unit>|null
     */
    private ?array $units = null;

    /**
     * @return list<int>
     */
    public function active(): array {
        if ($this->active === null) {
            $this->active = array_values(array_intersect($this->ordered(), Unit::query()->whereActive()->pluck('id')->all()));
        }

        return $this->active;
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, parent_id: ?int, title: ?string}>
     */
    public function describe(array $ids): array {
        $subject = app(Subject::class);
        $units = $this->units();

        return array_map(fn (int $id): array => ['id' => $id, 'parent_id' => $units[$id]->parent_id, 'title' => $subject->title($units[$id])], $ids);
    }

    /**
     * @return list<int>
     */
    public function lineage(int $id): array {
        $units = $this->units();
        $lineage = [];
        $current = $id;

        while ($current !== null && array_key_exists($current, $units) && !in_array($current, $lineage, true)) {
            array_unshift($lineage, $current);

            $current = $units[$current]->parent_id;
        }

        return $lineage;
    }

    /**
     * @return list<int>
     */
    public function ordered(): array {
        $ordered = [];

        foreach ($this->units() as $id => $unit) {
            if ($unit->parent_id === null) {
                array_push($ordered, ...$this->subtree($id));
            }
        }

        return $ordered;
    }

    /**
     * @return list<int>
     */
    public function subtree(int $id): array {
        if (!array_key_exists($id, $this->units())) {
            return [];
        }

        $subtree = [$id];
        $children = $this->children();

        foreach (array_key_exists($id, $children) ? $children[$id] : [] as $child) {
            array_push($subtree, ...$this->subtree($child));
        }

        return $subtree;
    }

    public function unit(int $id): ?Unit {
        $units = $this->units();

        return array_key_exists($id, $units) ? $units[$id] : null;
    }

    /**
     * @return array<int, list<int>>
     */
    private function children(): array {
        if ($this->children === null) {
            $this->children = [];

            foreach ($this->units() as $id => $unit) {
                if ($unit->parent_id !== null) {
                    $this->children[$unit->parent_id][] = $id;
                }
            }
        }

        return $this->children;
    }

    /**
     * @return array<int, Unit>
     */
    private function units(): array {
        if ($this->units === null) {
            $this->units = [];

            foreach (Unit::query()->orderBy('ranking')->orderBy('id')->get() as $unit) {
                $this->units[$unit->id] = $unit;
            }
        }

        return $this->units;
    }

}

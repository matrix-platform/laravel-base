<?php //>

namespace MatrixPlatform\Columns\Options;

use Illuminate\Database\Eloquent\Model;
use MatrixPlatform\Support\Subject;
use MatrixPlatform\Support\UnitDelegation;
use MatrixPlatform\Support\UnitTree;

class UnitOptions implements OptionProvider {

    /**
     * @return list<Option>
     */
    public function options(?Model $model = null, bool $trashed = false, bool $historic = false): array {
        $tree = app(UnitTree::class);
        $delegation = app(UnitDelegation::class);
        $selected = $model?->getAttribute('unit_id');
        $ids = $delegation->restricted() ? array_values(array_intersect($tree->active(), $delegation->reach())) : $tree->active();

        if (is_int($selected) && !in_array($selected, $ids, true)) {
            $ids[] = $selected;
        }

        $options = [];

        foreach (array_values(array_intersect($tree->ordered(), $ids)) as $ranking => $id) {
            $unit = $tree->unit($id);

            if ($unit !== null) {
                $options[] = new Option([], $id, $ranking, str_repeat("\u{3000}", count($tree->lineage($id)) - 1) . app(Subject::class)->title($unit));
            }
        }

        return $options;
    }

}

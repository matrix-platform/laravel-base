<?php //>

namespace MatrixPlatform\Http\Controllers\Admin\Concerns;

use Illuminate\Database\Eloquent\Model;

trait UniquePerUnit {

    private function guardUniqueUnit(Model $model, string $owner): void {
        $taken = $model->newQuery()
            ->where($owner, $model->getAttribute($owner))
            ->where('unit_id', $model->getAttribute('unit_id'))
            ->whereKeyNot($model->getKey())
            ->exists();

        if ($taken) {
            invalid('unit_id', 'unique');
        }
    }

}

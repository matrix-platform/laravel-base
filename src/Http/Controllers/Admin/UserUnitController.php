<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use MatrixPlatform\Http\Controllers\Admin\Concerns\UniquePerUnit;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\PermissionTree;
use MatrixPlatform\Support\UnitDelegation;

class UserUnitController extends CrudController {

    use UniquePerUnit;

    protected string $model = UserUnit::class;

    protected function visibility(): ?Closure {
        $delegation = app(UnitDelegation::class);

        if (!$delegation->restricted()) {
            return null;
        }

        $reach = $delegation->reach();

        return function (Builder $query) use ($reach): void {
            $query->whereIn($query->qualifyColumn('unit_id'), $reach);
        };
    }

    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return parent::writing($service)
            ->guard(app(PermissionTree::class)->filter())
            ->guard(fn (UserUnit $model) => $model->guardGroups())
            ->guard(fn (UserUnit $model) => $this->guardUniqueUnit($model, 'user_id'))
            ->guard($this->guardDelegation(...));
    }

    private function guardDelegation(UserUnit $model): void {
        $delegation = app(UnitDelegation::class);

        if (!$delegation->restricted()) {
            return;
        }

        if (!in_array($model->unit_id, $delegation->reach(), true)) {
            invalid('unit_id', 'in');
        }

        if (!$delegation->allowsGroups(BaseBuilder::keys($model->getOriginal('group_ids')) ?: [], $model->group_ids ?: [])) {
            invalid('group_ids', 'in');
        }

        $granted = $model->getOriginal('permissions');

        if (!$delegation->allowsPermissions(is_array($granted) ? $granted : [], $model->permissions)) {
            invalid('permissions', 'in');
        }
    }

}

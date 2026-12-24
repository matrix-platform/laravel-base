<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use MatrixPlatform\Http\Controllers\Admin\Concerns\UniquePerUnit;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\AdminLevel;
use MatrixPlatform\Support\PermissionTree;
use MatrixPlatform\Support\StagedContext;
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
            $query->whereIn($query->qualifyColumn('unit_id'), $reach)
                ->where($query->qualifyColumn('user_id'), '!=', actor()->requireUser()->id)
                ->where($query->qualifyColumn('user_id'), '>=', AdminLevel::Regular->minimumManageableId());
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

        $this->guardManaged($model, $delegation);

        if (!in_array($model->unit_id, $delegation->reach(), true)) {
            invalid('unit_id', 'in');
        }

        $sameUnit = !$model->isDirty('unit_id');
        $groupIds = $sameUnit ? BaseBuilder::keys($model->getOriginal('group_ids')) : null;
        $permissions = $sameUnit ? $model->getOriginal('permissions') : null;

        if (!$delegation->allowsGroups($groupIds ?: [], $model->group_ids ?: [])) {
            invalid('group_ids', 'in');
        }

        if (!$delegation->allowsPermissions(is_array($permissions) ? $permissions : [], $model->permissions)) {
            invalid('permissions', 'in');
        }
    }

    private function guardManaged(UserUnit $model, UnitDelegation $delegation): void {
        $userId = $model->getAttribute('user_id');
        $unsaved = $userId === null;

        if (!$unsaved && !$this->savedWithAccount(intval($userId)) && !$delegation->manages(intval($userId))) {
            error('data-not-found', 404);
        }
    }

    private function savedWithAccount(int $userId): bool {
        $account = app(StagedContext::class)->model;

        return $account instanceof User && $account->id === $userId;
    }

}

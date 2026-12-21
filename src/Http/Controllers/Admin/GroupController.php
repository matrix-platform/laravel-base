<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use MatrixPlatform\Http\Controllers\Admin\Concerns\StagesChildren;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\User;
use MatrixPlatform\Models\UserUnit;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\PermissionTree;

class GroupController extends CrudController {

    use StagesChildren;

    protected string $model = Group::class;

    protected array $sorting = [
        'title'
    ];

    protected function onDelete(DeleteService $service): DeleteService {
        return parent::onDelete($service)->cascade(['groupUnits'])->guard(function (Group $model): void {
            $count = User::query()->whereInGroups([$model->id])->count() + UserUnit::query()->whereJsonContains('group_ids', $model->id)->count();

            if ($count > 0) {
                error('data-in-use', extra: ['count' => $count]);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function staged(): array {
        return config('matrix.units') === true ? ['units' => 'group/{group_id}/unit'] : [];
    }

    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return parent::writing($service)->guard(app(PermissionTree::class)->filter());
    }

}

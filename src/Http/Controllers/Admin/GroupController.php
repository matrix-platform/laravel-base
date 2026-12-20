<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\PermissionTree;

class GroupController extends CrudController {

    protected string $model = Group::class;

    protected array $sorting = [
        'title'
    ];

    protected function onDelete(DeleteService $service): DeleteService {
        return parent::onDelete($service)->guard(function (Group $model): void {
            $count = User::query()->whereInGroups([$model->id])->count();

            if ($count > 0) {
                error('data-in-use', extra: ['count' => $count]);
            }
        });
    }

    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return parent::writing($service)->guard(app(PermissionTree::class)->filter());
    }

}

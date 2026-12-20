<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Model;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\PermissionTree;

class GroupController extends CrudController {

    protected string $model = Group::class;

    protected array $sorting = [
        'title'
    ];

    protected function onDelete(DeleteService $service): DeleteService {
        return parent::onDelete($service)->guard(function (Model $model): void {
            $count = User::query()->whereJsonContains('group_ids', $model->getKey())->count();

            if ($count > 0) {
                error('data-in-use', extra: ['count' => $count]);
            }
        });
    }

    protected function onInsert(InsertService $service): InsertService {
        return parent::onInsert($service)->guard(app(PermissionTree::class)->filter());
    }

    protected function onUpdate(UpdateService $service): UpdateService {
        return parent::onUpdate($service)->guard(app(PermissionTree::class)->filter());
    }

}

<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use MatrixPlatform\Http\Controllers\Admin\Concerns\UniquePerUnit;
use MatrixPlatform\Models\GroupUnit;
use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;
use MatrixPlatform\Support\PermissionTree;

class GroupUnitController extends CrudController {

    use UniquePerUnit;

    protected string $model = GroupUnit::class;

    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return parent::writing($service)
            ->guard(app(PermissionTree::class)->filter())
            ->guard(fn (GroupUnit $model) => $this->guardUniqueUnit($model, 'group_id'));
    }

}

<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use MatrixPlatform\Models\Unit;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Support\UnitLocks;

class UnitChildrenController extends TreeController {

    protected string $locks = UnitLocks::class;

    protected string $model = Unit::class;

    protected function onDelete(DeleteService $service): DeleteService {
        return parent::onDelete($service)->cascade(['groupUnits']);
    }

}

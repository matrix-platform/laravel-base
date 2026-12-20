<?php //>

namespace Tests\Stubs;

use MatrixPlatform\Services\Admin\Crud\ImportService;
use MatrixPlatform\Services\Admin\Crud\InsertService;
use MatrixPlatform\Services\Admin\Crud\UpdateService;

class ImportingWidgetController extends WidgetController {

    protected ?array $imports = [
        '*title'
    ];

    protected function writing(InsertService|UpdateService|ImportService $service): InsertService|UpdateService|ImportService {
        return parent::writing($service)->guard(fn (Widget $widget) => $widget->title === 'Forbidden' && invalid('title', 'forbidden'));
    }

}

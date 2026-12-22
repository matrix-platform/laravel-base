<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Illuminate\Http\Request;
use MatrixPlatform\Attributes\Action;
use MatrixPlatform\Columns\Options\Option;
use MatrixPlatform\Http\Controllers\BaseController;
use MatrixPlatform\Services\Admin\Shared\LookupService;

class LookupController extends BaseController {

    public function __construct(private LookupService $service) {}

    /**
     * @return list<Option>
     */
    #[Action]
    public function query(Request $request): array {
        $request->validate([
            'prefix' => ['required', 'string'],
            'name' => ['required', 'string'],
            'keyword' => ['nullable', 'string', 'max:100']
        ]);

        return $this->service->query($request->string('prefix')->value(), $request->string('name')->value(), $request->string('keyword')->value());
    }

}

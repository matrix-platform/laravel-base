<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use MatrixPlatform\Services\Admin\Crud\ArrangeService;
use MatrixPlatform\Services\Admin\Crud\DeleteService;
use MatrixPlatform\Services\Admin\Crud\GetService;
use MatrixPlatform\Services\Admin\Crud\ListService;
use MatrixPlatform\Services\Admin\Crud\Operation;
use MatrixPlatform\Support\MetadataRegistry;
use MatrixPlatform\Support\TreeLocks;

abstract class TreeController extends CrudController {

    protected array $counts = ['children'];

    /**
     * @var class-string<TreeLocks>
     */
    protected string $locks;

    /**
     * @var list<string>
     */
    protected array $selects = ['data'];

    /**
     * @return array<string, mixed>
     */
    public function get(Request $request): array {
        $node = $this->model::query()->find($this->identifier($request));

        if ($node instanceof Model && $this->locks::frozen($node)) {
            $this->readonly = array_keys(app(MetadataRegistry::class)->definitions($this->model) ?: []);
        }

        return parent::get($request);
    }

    protected function onArrange(ArrangeService $service): ArrangeService {
        return parent::onArrange($service)->fixed($this->locks::frozen(...));
    }

    protected function onDelete(DeleteService $service): DeleteService {
        return parent::onDelete($service)->guard(function (Model $node): void {
            $this->locks::deleting($node);
        });
    }

    protected function onGet(GetService $service): GetService {
        return parent::onGet($service)->actions(['cancel', new Operation('update', fn (Model $node): bool => !$this->locks::frozen($node))]);
    }

    protected function onList(ListService $service): ListService {
        return parent::onList($service)
            ->countable('children_count', fn (Model $node): bool => !$this->locks::leaf($node))
            ->fixed($this->locks::frozen(...))
            ->rowActions(['edit', 'copy', new Operation('delete', fn (Model $node): bool => !$this->locks::locked($node))]);
    }

}

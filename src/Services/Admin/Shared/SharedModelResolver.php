<?php //>

namespace MatrixPlatform\Services\Admin\Shared;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use MatrixPlatform\Http\Controllers\Admin\CrudController;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Support\AdminPermission;
use MatrixPlatform\Support\Menus;
use MatrixPlatform\Support\SharedModels;

class SharedModelResolver {

    public function __construct(private SharedModels $models, private Menus $menus) {}

    /**
     * @return class-string<Model>
     */
    public function permit(string $prefix, string $tag): string {
        return $this->permitAny($prefix, [$tag]);
    }

    /**
     * @param list<string> $tags
     * @return class-string<Model>
     */
    public function permitAny(string $prefix, array $tags): string {
        $class = $this->models->resolve($prefix);

        if ($class === null) {
            invalid('prefix', 'unsupported-model');
        }

        foreach ($tags as $tag) {
            if ($this->registered($prefix, $tag) && app(AdminPermission::class)->permits($prefix, $tag)) {
                return $class;
            }
        }

        error('permission-denied', 403);
    }

    public function resolve(string $prefix, int $id, string $tag): Model {
        $class = $this->permit($prefix, $tag);
        $controller = $this->controller($prefix);
        $model = ($controller === null ? $class::query() : $controller->scopedQuery())->find($id);

        if ($model === null) {
            error('data-not-found', 404);
        }

        return $model;
    }

    /**
     * @param class-string<Model> $class
     */
    public function visible(string $prefix, string $class, int|string $id): void {
        $controller = $this->controller($prefix);

        if ($controller === null) {
            return;
        }

        $exists = $class::query()
            ->withoutGlobalScopes()
            ->whereKey($id)
            ->exists();

        $visible = $exists ? $controller->scopedQuery()->withoutGlobalScope(SoftDeletingScope::class)->whereKey($id)->exists() : $controller->historyVisible($id);

        if (!$visible) {
            error('data-not-found', 404);
        }
    }

    private function controller(string $prefix): ?CrudController {
        $controller = ActionRoutes::controller($prefix);

        return $controller !== null && is_a($controller, CrudController::class, true) ? app($controller) : null;
    }

    private function registered(string $path, string $tag): bool {
        foreach ($this->menus->nodes() as $node) {
            if (($node->path === $path || $node->parent === $path) && $node->tag === $tag) {
                return true;
            }
        }

        return false;
    }

}

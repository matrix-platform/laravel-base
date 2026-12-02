<?php //>

namespace MatrixPlatform\Support;

use Illuminate\Routing\Route;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\User;

class AdminPermission {

    private ?MenuNode $current = null;

    private AdminLevel $level;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $permissions = null;

    private bool $resolved = false;

    /**
     * @var list<string>|null
     */
    private ?array $shut = null;

    public function __construct(private User $user, private Menus $menus) {
        $this->level = AdminLevel::of($user->id);
    }

    public function getCurrentMenu(): ?MenuNode {
        if (!$this->resolved) {
            $this->current = $this->resolve();
            $this->resolved = true;
        }

        return $this->current;
    }

    /**
     * Group nodes (tabs and list links included) the user cannot reach.
     *
     * @return list<string>
     */
    public function getDeniedGroups(): array {
        $paths = [];

        foreach ($this->menus->nodes() as $path => $menu) {
            if ($menu->group && $menu->tag !== null && $this->denied($menu->path, $menu->tag)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @return array<string, array{icon: ?string, ranking: ?int, parent: ?string, group: bool, tag: ?string, blank: bool, title: string}>
     */
    public function getMenuNodes(): array {
        $nodes = [];

        foreach ($this->menus->nodes() as $path => $menu) {
            if ($menu->ranking === null || ($menu->group && $this->denied($menu->path, $menu->tag))) {
                continue;
            }

            $nodes[$path] = [
                'icon' => $menu->icon,
                'ranking' => $menu->ranking,
                'parent' => $menu->parent,
                'group' => $menu->group,
                'tag' => $menu->tag,
                'blank' => $menu->blank,
                'title' => i18n($menu->token())
            ];
        }

        return $nodes;
    }

    /**
     * Whether a link path (query string and parameter names ignored) leads to a group the user cannot reach.
     * A path that matches no group node is treated as reachable.
     */
    public function linkable(string $path): bool {
        if ($this->shut === null) {
            $this->shut = array_map($this->shape(...), $this->getDeniedGroups());
        }

        return !in_array($this->shape($path), $this->shut, true);
    }

    public function permits(string $path, string $tag): bool {
        return !$this->denied($path, $tag);
    }

    public function reaches(string $path): bool {
        $menu = $this->menus->node($path);

        return $menu !== null && $this->reachable($menu);
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array {
        $group = $this->user->group_id === null ? null : Group::query()->find($this->user->group_id);

        return array_replace_recursive($group === null ? [] : $group->permissions, $this->user->permissions);
    }

    private function denied(?string $path, ?string $tag): bool {
        if ($tag === ReservedTag::User->value) {
            return false;
        }

        $required = $tag === ReservedTag::System->value ? AdminLevel::Root : AdminLevel::Admin;

        return $this->level->value > $required->value && !$this->granted($path, $tag);
    }

    private function granted(?string $path, ?string $tag): bool {
        if ($path === null || $tag === null) {
            return false;
        }

        if ($this->permissions === null) {
            $this->permissions = $this->collect();
        }

        $node = array_get_value($this->permissions, $path);

        return is_array($node) && array_get_value($node, $tag) === true;
    }

    private function reachable(MenuNode $menu): bool {
        return !$this->denied($menu->group ? $menu->path : $menu->parent, $menu->tag);
    }

    private function resolve(): ?MenuNode {
        $configured = config('matrix.admin-api-prefix');
        $route = request()->route();
        $prefix = (is_string($configured) ? $configured : '') . '/';
        $uri = $route instanceof Route ? $route->uri() : '';

        if (!str_starts_with($uri, $prefix)) {
            return null;
        }

        $menu = $this->menus->node(substr($uri, strlen($prefix)));

        return $menu !== null && $this->reachable($menu) ? $menu : null;
    }

    private function shape(string $path): string {
        $shaped = preg_replace('/\{\w+\}/', '{}', explode('?', $path)[0]);

        return is_string($shaped) ? $shaped : $path;
    }

}

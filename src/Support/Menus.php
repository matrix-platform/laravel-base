<?php //>

namespace MatrixPlatform\Support;

use LogicException;

class Menus {

    /**
     * @var array<string, mixed>|null
     */
    private ?array $combined = null;

    /**
     * @var array<string, string>
     */
    private array $origins = [];

    public function above(MenuNode $menu): ?MenuNode {
        return $menu->parent === null ? null : $this->node($menu->parent);
    }

    /**
     * @return array<string, mixed>
     */
    public function bundle(): array {
        if ($this->combined === null) {
            $this->combined = $this->combine();
        }

        return $this->combined;
    }

    public function has(string $path): bool {
        return is_array(array_get_value($this->bundle(), $path));
    }

    public function node(string $path): ?MenuNode {
        $node = array_get_value($this->bundle(), $path);

        return is_array($node) ? $this->build($path, $node) : null;
    }

    /**
     * @return array<string, MenuNode>
     */
    public function nodes(): array {
        $nodes = [];

        foreach (array_keys($this->bundle()) as $key) {
            $path = strval($key);
            $node = $this->node($path);

            if ($node !== null) {
                $nodes[$path] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function build(string $path, array $node): MenuNode {
        $icon = array_get_value($node, 'icon');
        $parent = array_get_value($node, 'parent');
        $ranking = array_get_value($node, 'ranking');
        $tag = array_get_value($node, 'tag');

        return new MenuNode(
            array_get_value($node, 'blank') === true,
            array_key_exists($path, $this->origins) ? $this->origins[$path] : '',
            array_get_value($node, 'group') === true,
            is_string($icon) ? $icon : null,
            is_string($parent) ? $parent : null,
            $path,
            is_int($ranking) ? $ranking : null,
            is_string($tag) ? $tag : null
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function combine(): array {
        $configured = config('matrix.admin-menus');
        $menus = [];

        $names = tokenize(is_string($configured) ? $configured : null);

        if (config('matrix.units') === true && !in_array('unit', $names, true)) {
            $names[] = 'unit';
        }

        foreach ($names as $name) {
            $bundle = app(Resources::class)->getMenuBundle($name);

            if ($bundle === null) {
                continue;
            }

            $this->origins += array_fill_keys(array_keys($bundle), $name);

            $menus = array_replace_recursive($bundle, $menus);
        }

        $this->verify($menus);

        return $menus;
    }

    /**
     * @param array<string, mixed> $menus
     */
    private function verify(array $menus): void {
        foreach ($menus as $path => $node) {
            if (!is_array($node) || !is_string(array_get_value($node, 'tag')) || array_get_value($node, 'group') === true) {
                continue;
            }

            $parent = array_get_value($node, 'parent');
            $owner = is_string($parent) ? array_get_value($menus, $parent) : null;

            if (is_array($owner) && array_get_value($owner, 'group') !== true) {
                throw new LogicException("menu node '{$path}' carries a tag, so its parent '{$parent}' must be a group");
            }
        }
    }

}

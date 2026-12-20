<?php //>

namespace MatrixPlatform\Services\Admin;

use Illuminate\Database\Eloquent\Collection;
use MatrixPlatform\Models\DriveNode;
use MatrixPlatform\Models\DriveNodeType;
use MatrixPlatform\Models\User;

class DrivePermissionService {

    public function allowed(DriveNode $node, User $user): bool {
        return $this->allowedChain($node, $user) !== null;
    }

    /**
     * @return ?list<DriveNode>
     */
    public function allowedChain(DriveNode $node, User $user): ?array {
        $walked = $this->walk($node, includeTrashed: false);

        return $this->matches($walked['anchor'], $user) ? $walked['chain'] : null;
    }

    /**
     * @param list<DriveNode> $nodes
     * @return array<int, bool>
     */
    public function allowedMany(array $nodes, User $user): array {
        $loaded = $this->preload($nodes);
        $allowed = [];

        foreach ($nodes as $node) {
            $allowed[$node->id] = $this->matches($this->walk($node, false, $loaded)['anchor'], $user);
        }

        return $allowed;
    }

    /**
     * @return ?list<DriveNode>
     */
    public function ancestors(DriveNode $node, User $user): ?array {
        $walked = $this->walk($node, includeTrashed: true);

        return $this->matches($walked['anchor'], $user) ? array_reverse($walked['chain']) : null;
    }

    public function parentWithTrashed(DriveNode $node): ?DriveNode {
        return $node->parent_id === null ? null : DriveNode::withTrashed()->find($node->parent_id);
    }

    public function visible(DriveNode $node, User $user): bool {
        return $this->matches($this->walk($node, includeTrashed: true)['anchor'], $user);
    }

    /**
     * @param Collection<int, DriveNode> $nodes
     * @return Collection<int, DriveNode>
     */
    public function visibleMany(Collection $nodes, User $user): Collection {
        $loaded = $this->preload($nodes->all());

        return $nodes
            ->filter(fn (DriveNode $node): bool => $this->matches($this->walk($node, true, $loaded)['anchor'], $user))
            ->values();
    }

    private function matches(?DriveNode $anchor, User $user): bool {
        if ($anchor === null) {
            return false;
        }

        if ($user->id === User::ROOT) {
            return true;
        }

        return $anchor->id === $user->id
            || $user->inGroup($anchor->id)
            || $anchor->id === DriveNode::ROOT;
    }

    /**
     * @param ?array<int, DriveNode> $loaded
     */
    private function parentOf(DriveNode $node, bool $includeTrashed, ?array $loaded): ?DriveNode {
        if ($loaded === null) {
            return $includeTrashed ? $this->parentWithTrashed($node) : DriveNode::query()->find($node->parent_id);
        }

        $parent = $node->parent_id === null ? null : array_get_value($loaded, $node->parent_id);

        return $parent instanceof DriveNode && ($includeTrashed || !$parent->trashed()) ? $parent : null;
    }

    /**
     * @param array<int, DriveNode> $nodes
     * @return array<int, DriveNode>
     */
    private function preload(array $nodes): array {
        $loaded = [];
        $pending = $nodes;

        while (true) {
            $ids = [];

            foreach ($pending as $node) {
                if ($node->parent_id !== null && !array_key_exists($node->parent_id, $loaded)) {
                    $ids[$node->parent_id] = true;
                }
            }

            if ($ids === []) {
                return $loaded;
            }

            $pending = DriveNode::withTrashed()
                ->whereKey(array_keys($ids))
                ->get()
                ->all();

            foreach ($pending as $parent) {
                $loaded[$parent->id] = $parent;
            }
        }
    }

    /**
     * @param ?array<int, DriveNode> $loaded
     * @return array{anchor: ?DriveNode, chain: list<DriveNode>}
     */
    private function walk(DriveNode $node, bool $includeTrashed, ?array $loaded = null): array {
        $chain = [];

        while ($node->type !== DriveNodeType::Root) {
            if ($node->parent_id === null) {
                return ['anchor' => null, 'chain' => $chain];
            }

            $parent = $this->parentOf($node, $includeTrashed, $loaded);

            if ($parent === null) {
                return ['anchor' => null, 'chain' => $chain];
            }

            $chain[] = $parent;
            $node = $parent;
        }

        return ['anchor' => $node, 'chain' => $chain];
    }

}

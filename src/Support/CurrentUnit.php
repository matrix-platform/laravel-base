<?php //>

namespace MatrixPlatform\Support;

use Closure;
use MatrixPlatform\Models\Builders\BaseBuilder;
use MatrixPlatform\Models\UserUnit;

class CurrentUnit {

    public const HEADER = 'Matrix-Unit';

    private const REFUSALS = ['unit-denied' => 403, 'unit-required' => 400];

    /**
     * @var list<int>|null
     */
    private ?array $selectable = null;

    /**
     * @var array{0: ?int, 1: ?string}|null
     */
    private ?array $state = null;

    public function id(): ?int {
        [$id, $refusal] = $this->state();

        if ($refusal !== null) {
            error($refusal, self::REFUSALS[$refusal]);
        }

        return $id;
    }

    public function known(): ?int {
        return $this->state === null && actor()->user() === null ? null : $this->state()[0];
    }

    public function required(): bool {
        return $this->state()[1] === 'unit-required';
    }

    /**
     * @return list<int>
     */
    public function selectable(): array {
        if ($this->selectable === null) {
            $this->selectable = config('matrix.units') === true ? $this->reachable() : [];
        }

        return $this->selectable;
    }

    /**
     * @return list<int>
     */
    public function subtree(): array {
        $id = $this->id();

        return $id === null ? [] : app(UnitTree::class)->subtree($id);
    }

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public function within(int $unit, Closure $callback): mixed {
        $previous = $this->state;
        $this->state = [$unit, null];

        try {
            return $callback();
        } finally {
            $this->state = $previous;
        }
    }

    private function header(): ?string {
        $value = request()->header(self::HEADER);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return list<int>
     */
    private function reachable(): array {
        $tree = app(UnitTree::class);
        $user = actor()->requireUser();

        if (AdminLevel::of($user->id) !== AdminLevel::Regular) {
            return $tree->active();
        }

        $assigned = UserUnit::query()
            ->where('user_id', $user->id)
            ->pluck('unit_id')
            ->all();

        return array_values(array_intersect($tree->active(), array_merge([], ...array_map(fn (int $id): array => $tree->subtree($id), $assigned))));
    }

    /**
     * @return array{0: ?int, 1: ?string}
     */
    private function resolve(): array {
        $header = $this->header();
        $selectable = $this->selectable();

        if ($header !== null) {
            $keys = BaseBuilder::keys($header);

            return $keys !== null && in_array($keys[0], $selectable, true) ? [$keys[0], null] : [null, 'unit-denied'];
        }

        if (count($selectable) > 1) {
            return [null, 'unit-required'];
        }

        return [$selectable === [] ? null : $selectable[0], null];
    }

    /**
     * @return array{0: ?int, 1: ?string}
     */
    private function state(): array {
        if ($this->state === null) {
            $this->state = config('matrix.units') === true ? $this->resolve() : [null, null];
        }

        return $this->state;
    }

}

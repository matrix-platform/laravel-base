<?php //>

namespace MatrixPlatform\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Columns\Declarations\Frozen;
use MatrixPlatform\Columns\Declarations\Leaf;
use MatrixPlatform\Columns\Declarations\Locked;

abstract class TreeLocks {

    public static function creating(Model $node): void {
        if (self::releases() > 0) {
            return;
        }

        $parentId = $node->getAttribute('parent_id');
        $parent = $parentId === null ? null : static::model()::query()->find($parentId);

        if ($parent instanceof Model && self::leaf($parent)) {
            error(static::prefix() . '-depth-exceeded');
        }

        if (self::frozen($node)) {
            error(static::prefix() . '-locked');
        }
    }

    public static function deleting(Model $node): void {
        if (self::releases() === 0 && self::locked($node)) {
            error(static::prefix() . '-locked');
        }
    }

    public static function frozen(Model $node): bool {
        return app(Variants::class)->variant(static::group(), $node, null) instanceof Frozen;
    }

    abstract protected static function group(): string;

    public static function leaf(Model $node): bool {
        return app(Variants::class)->variant(static::group(), $node, null) instanceof Leaf;
    }

    public static function locked(Model $node): bool {
        return app(Variants::class)->variant(static::group(), $node, null) instanceof Locked;
    }

    /**
     * @return class-string<Model>
     */
    abstract protected static function model(): string;

    abstract protected static function prefix(): string;

    /**
     * @template T
     * @param Closure(): T $callback
     * @return T
     */
    public static function release(Closure $callback): mixed {
        self::$released[static::class] = self::releases() + 1;

        try {
            return $callback();
        } finally {
            self::$released[static::class] = self::releases() - 1;
        }
    }

    /**
     * @var array<string, int>
     */
    private static array $released = [];

    private static function releases(): int {
        return array_key_exists(static::class, self::$released) ? self::$released[static::class] : 0;
    }

    public static function updating(Model $node): void {
        if (self::releases() > 0) {
            return;
        }

        $class = static::model();
        $original = (new $class())->setRawAttributes($node->getRawOriginal(), true);
        $changed = array_diff(array_keys($node->getDirty()), ['ranking', ...array_keys(Definitions::auditings())]);

        if ($changed !== [] && (self::frozen($original) || self::frozen($node))) {
            error(static::prefix() . '-locked');
        }
    }

}

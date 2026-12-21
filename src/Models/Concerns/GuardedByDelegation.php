<?php //>

namespace MatrixPlatform\Models\Concerns;

use MatrixPlatform\Support\UnitDelegation;

trait GuardedByDelegation {

    protected static function bootGuardedByDelegation(): void {
        static::deleting(fn () => UnitDelegation::guard());
        static::saving(fn () => UnitDelegation::guard());
    }

}

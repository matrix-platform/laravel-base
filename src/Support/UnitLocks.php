<?php //>

namespace MatrixPlatform\Support;

use MatrixPlatform\Models\Unit;

class UnitLocks extends TreeLocks {

    protected static function group(): string {
        return 'unit-data';
    }

    protected static function model(): string {
        return Unit::class;
    }

    protected static function prefix(): string {
        return 'unit';
    }

}

<?php //>

namespace Tests\Stubs;

use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Frozen;
use MatrixPlatform\Columns\Declarations\Variant;

class TestFrozenMenuFields implements Frozen, Variant {

    /**
     * @return array<string, Definition>
     */
    public function definitions(): array {
        return ['kind' => Definition::text()];
    }

}

<?php //>

namespace Tests\Stubs;

use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Variant;

class TestTitledFields implements Variant {

    /**
     * @return array<string, Definition>
     */
    public function definitions(): array {
        return [
            'seconds' => Definition::integer(title: 'ignored'),
            'caption' => Definition::text(title: 'Caption'),
            'note' => Definition::text()
        ];
    }

}

<?php //>

namespace MatrixPlatform\Models\Declarations;

use MatrixPlatform\Columns\Declarations\Declares;
use MatrixPlatform\Columns\Declarations\Definition;
use MatrixPlatform\Columns\Declarations\Definitions;
use MatrixPlatform\Columns\Options\RelationOptions;
use MatrixPlatform\Columns\Presentation;
use MatrixPlatform\Models\Group;
use MatrixPlatform\Models\Unit;
use MatrixPlatform\Support\Metadata;

class UserUnitDeclaration implements Declares {

    /**
     * @return array<string, Definition>
     */
    public function definitions(): array {
        return array_merge(
            Definitions::primaryKey(),
            [
                'user_id' => Definition::integer(Presentation::Hidden),
                'unit_id' => Definition::integer(Presentation::Select, options: new RelationOptions(Unit::class), required: true),
                'group_ids' => Definition::json(Presentation::MultiSelect, options: new RelationOptions(Group::class))
            ],
            Definitions::permissions(),
            Definitions::auditings()
        );
    }

    public function metadata(): Metadata {
        return new Metadata('user-unit', 'unit_id', 'user');
    }

}

<?php //>

return [

    'unit' => 'Units',

        'unit/{id}' => 'Edit Unit',
        'unit/new' => 'New Unit',

        'unit/{parent_id}/children' => 'Subunits',

            'unit/{parent_id}/children/{id}' => 'Edit Subunit',
            'unit/{parent_id}/children/new' => 'New Subunit',

    'group/{group_id}/unit' => 'Unit Permissions',

    'user/{id}/permissions' => 'Effective Permissions',

    'user/{user_id}/unit' => 'Units',

];

<?php //>

return [

    'unit' => '單位',

        'unit/{id}' => '編輯單位',
        'unit/new' => '新增單位',

        'unit/{parent_id}/children' => '下層單位',

            'unit/{parent_id}/children/{id}' => '編輯下層單位',
            'unit/{parent_id}/children/new' => '新增下層單位',

    'group/{group_id}/unit' => '單位權限',

    'user/{id}/permissions' => '實際權限',

    'user/{user_id}/unit' => '單位',

];

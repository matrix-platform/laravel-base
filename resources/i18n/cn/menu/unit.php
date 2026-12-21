<?php //>

return [

    'unit' => '单位',

        'unit/{id}' => '编辑单位',
        'unit/new' => '新增单位',

        'unit/{parent_id}/children' => '下级单位',

            'unit/{parent_id}/children/{id}' => '编辑下级单位',
            'unit/{parent_id}/children/new' => '新增下级单位',

    'group/{group_id}/unit' => '单位权限',

    'user/{id}/permissions' => '实际权限',

    'user/{user_id}/unit' => '单位',

];

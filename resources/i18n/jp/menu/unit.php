<?php //>

return [

    'unit' => '組織単位',

        'unit/{id}' => '組織単位編集',
        'unit/new' => '組織単位新規作成',

        'unit/{parent_id}/children' => '下位単位',

            'unit/{parent_id}/children/{id}' => '下位単位編集',
            'unit/{parent_id}/children/new' => '下位単位の新規作成',

    'group/{group_id}/unit' => '組織単位の権限',

    'user/{id}/permissions' => '実効権限',

    'user/{user_id}/unit' => '組織単位',

];

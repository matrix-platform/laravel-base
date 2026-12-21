<?php //>

return [

    'unit' => ['icon' => 'fa-solid fa-sitemap', 'ranking' => 300, 'parent' => 'authority', 'group' => true, 'tag' => 'query'],

        'unit/{id}' => ['parent' => 'unit', 'tag' => 'query'],
        'unit/{id}/update' => ['parent' => 'unit', 'tag' => 'update'],
        'unit/arrange' => ['parent' => 'unit', 'tag' => 'update'],
        'unit/arrange/save' => ['parent' => 'unit', 'tag' => 'update'],
        'unit/delete' => ['parent' => 'unit', 'tag' => 'delete'],
        'unit/insert' => ['parent' => 'unit', 'tag' => 'insert'],
        'unit/new' => ['parent' => 'unit', 'tag' => 'insert'],

        'unit/{parent_id}/children' => ['icon' => 'fa-solid fa-sitemap', 'parent' => 'unit', 'group' => true, 'tag' => 'query'],

            'unit/{parent_id}/children/{id}' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'query'],
            'unit/{parent_id}/children/{id}/update' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'update'],
            'unit/{parent_id}/children/arrange' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'update'],
            'unit/{parent_id}/children/arrange/save' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'update'],
            'unit/{parent_id}/children/delete' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'delete'],
            'unit/{parent_id}/children/insert' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'insert'],
            'unit/{parent_id}/children/new' => ['parent' => 'unit/{parent_id}/children', 'tag' => 'insert'],

    'group/staged/{key}' => ['parent' => 'group', 'tag' => 'insert'],
    'group/staged/{key}/validate' => ['parent' => 'group', 'tag' => 'insert'],
    'group/{id}/staged/{key}' => ['parent' => 'group', 'tag' => 'query'],
    'group/{id}/staged/{key}/validate' => ['parent' => 'group', 'tag' => 'update'],

    'group/{group_id}/unit' => ['icon' => 'fa-solid fa-sitemap', 'parent' => 'group', 'group' => true, 'tag' => 'query'],

        'group/{group_id}/unit/{id}/update' => ['parent' => 'group/{group_id}/unit', 'tag' => 'update'],
        'group/{group_id}/unit/delete' => ['parent' => 'group/{group_id}/unit', 'tag' => 'delete'],
        'group/{group_id}/unit/insert' => ['parent' => 'group/{group_id}/unit', 'tag' => 'insert'],

    'user/{id}/permissions' => ['parent' => 'user', 'tag' => 'query'],

    'user/staged/{key}' => ['parent' => 'user', 'tag' => 'insert'],
    'user/staged/{key}/validate' => ['parent' => 'user', 'tag' => 'insert'],
    'user/{id}/staged/{key}' => ['parent' => 'user', 'tag' => 'query'],
    'user/{id}/staged/{key}/validate' => ['parent' => 'user', 'tag' => 'update'],

    'user/{user_id}/unit' => ['icon' => 'fa-solid fa-sitemap', 'parent' => 'user', 'group' => true, 'tag' => 'query'],

        'user/{user_id}/unit/{id}/update' => ['parent' => 'user/{user_id}/unit', 'tag' => 'update'],
        'user/{user_id}/unit/delete' => ['parent' => 'user/{user_id}/unit', 'tag' => 'delete'],
        'user/{user_id}/unit/insert' => ['parent' => 'user/{user_id}/unit', 'tag' => 'insert'],

];

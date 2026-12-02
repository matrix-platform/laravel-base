<?php //>

return [

    'widget' => ['parent' => null, 'group' => true, 'tag' => 'query'],

    'widget/{id}' => ['parent' => 'widget', 'tag' => 'query'],

    'widget/{widget_id}/part' => ['parent' => 'widget', 'group' => true, 'tag' => 'query'],

    'widget/{widget_id}/part/{id}' => ['parent' => 'widget/{widget_id}/part', 'tag' => 'query'],

    'widget/{widget_id}/note' => ['parent' => 'widget', 'group' => true, 'tag' => 'query'],

];

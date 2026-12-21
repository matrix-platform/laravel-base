<?php //>

namespace MatrixPlatform\Support;

use MatrixPlatform\Models\Menu;

class MenuLocks extends TreeLocks {

    protected static function group(): string {
        return 'menu-data';
    }

    protected static function model(): string {
        return Menu::class;
    }

    protected static function prefix(): string {
        return 'menu';
    }

}

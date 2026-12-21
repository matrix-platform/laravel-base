<?php //>

namespace MatrixPlatform\Http\Controllers\Admin;

use MatrixPlatform\Models\Menu;
use MatrixPlatform\Support\MenuLocks;

class MenuChildrenController extends TreeController {

    protected string $locks = MenuLocks::class;

    protected string $model = Menu::class;

}

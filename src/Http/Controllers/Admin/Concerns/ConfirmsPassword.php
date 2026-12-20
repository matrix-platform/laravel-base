<?php //>

namespace MatrixPlatform\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Admin\PasswordService;

trait ConfirmsPassword {

    private function confirmedUser(Request $request): User {
        $request->validate(['password' => ['required']]);

        $user = actor()->requireUser();

        app(PasswordService::class)->confirm($user, $request->string('password')->value(), 'password');

        return $user;
    }

}

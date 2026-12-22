<?php //>

namespace Tests\Stubs;

use Closure;
use Illuminate\Database\Eloquent\Builder;

class OwnKeepsakeController extends KeepsakeController {

    protected function visibility(): ?Closure {
        $owner = actor()->requireUser()->id;

        return function (Builder $query) use ($owner): void {
            $query->where('label', 'like', "u{$owner}%");
        };
    }

}

<?php //>

namespace MatrixPlatform\Models\Generators;

use Illuminate\Database\Eloquent\Model;
use MatrixPlatform\Support\CurrentUnit;

class CreatorUnit implements Generates {

    public function generate(mixed $value, Model $model): mixed {
        return app(CurrentUnit::class)->known();
    }

}

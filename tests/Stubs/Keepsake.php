<?php //>

namespace Tests\Stubs;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use MatrixPlatform\Models\BaseModel;

/**
 * @property int $id
 * @property string $label
 * @property int $ranking
 * @property ?Carbon $deleted_at
 */
class Keepsake extends BaseModel {

    use SoftDeletes;

    protected static function booted(): void {
        parent::booted();

        static::addGlobalScope('shown', fn (Builder $query) => $query->where('label', '!=', 'hidden'));
    }

    protected $table = 'stub_relic';

}

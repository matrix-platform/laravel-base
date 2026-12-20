<?php //>

namespace MatrixPlatform\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class Schedule {

    public static function future(mixed $value): bool {
        return ($value instanceof Carbon ? $value : Carbon::parse($value))->isFuture();
    }

    public static function isEnabled(Model $model, string $enableField, string $disableField): bool {
        $enable = $model->getAttribute($enableField);

        if ($enable === null || self::future($enable)) {
            return false;
        }

        $disable = $model->getAttribute($disableField);

        return $disable === null || self::future($disable);
    }

    public static function toggle(Model $model, string $enableField, string $disableField, bool $enable): bool {
        if ($enable === self::isEnabled($model, $enableField, $disableField)) {
            return false;
        }

        if ($enable) {
            $model->setAttribute($enableField, now());

            $disable = $model->getAttribute($disableField);

            if ($disable !== null && !self::future($disable)) {
                $model->setAttribute($disableField, null);
            }
        } else {
            $model->setAttribute($disableField, now());
        }

        return true;
    }

}

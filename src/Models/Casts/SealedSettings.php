<?php //>

namespace MatrixPlatform\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use MatrixPlatform\Support\Secrets;

/**
 * A map of settings whose secrets are encrypted in the table. The model names the bundle that declares them, so what the
 * name comes from has to be set before the settings.
 *
 * @implements CastsAttributes<array<string, mixed>, array<string, mixed>>
 */
class SealedSettings implements CastsAttributes, ComparesCastableAttributes {

    /**
     * @return array<string, mixed>
     */
    public static function decode(mixed $value): array {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool {
        return self::decode($firstValue) === self::decode($secondValue);
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): array {
        return app(Secrets::class)->open(self::decode($value));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string {
        if ($value === null) {
            return null;
        }

        if (!$model instanceof HoldsSettings) {
            error('settings-bundle-missing');
        }

        return json_encode(app(Secrets::class)->seal($model->settingsBundle(), $value, self::decode(array_get_value($attributes, $key))), JSON_THROW_ON_ERROR);
    }

}

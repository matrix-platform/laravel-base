<?php //>

namespace MatrixPlatform\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Keeps the settings their style bundle marks as secret encrypted in the database.
 */
class Secrets {

    private const PREFIX = 'matrix-sealed:';

    public function __construct(private Resources $resources) {}

    /**
     * Only what the packages declare counts: reading the overrides here would keep the rows from before the save for the
     * rest of the request.
     */
    public function declared(string $bundle, string $key): bool {
        foreach ([$bundle, explode('/', $bundle, 2)[0]] as $name) {
            $style = $this->resources->getDefaults("style/{$name}");

            if ($style !== null && array_key_exists($key, $style)) {
                return is_array($style[$key]) && array_get_value($style[$key], 'secret') === true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> ...$stored The rows as the table holds them: what they keep encrypted is masked even if no longer declared.
     * @return array<string, mixed>
     */
    public function mask(string $bundle, array $data, array ...$stored): array {
        foreach ($data as $key => $value) {
            $sealed = array_filter($stored, fn (array $row): bool => $this->sealed(array_get_value($row, $key)));

            if (!$this->blank($value) && ($sealed !== [] || $this->declared($bundle, strval($key)))) {
                $data[$key] = CfgSchema::MASK;
            }
        }

        return $data;
    }

    /**
     * A secret the application key cannot decrypt reads as empty, so it can be entered again.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function open(array $data): array {
        foreach ($data as $key => $value) {
            if ($this->sealed($value)) {
                $data[$key] = $this->decrypt(strval($value));
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $stored The row as the table holds it: an unchanged secret keeps its ciphertext.
     * @return array<string, mixed>
     */
    public function seal(string $bundle, array $data, array $stored = []): array {
        foreach ($data as $key => $value) {
            $existing = array_get_value($stored, $key);
            $sealed = $this->sealed($existing);

            if ($this->blank($value) || (!$sealed && !$this->declared($bundle, strval($key)))) {
                continue;
            }

            $data[$key] = $sealed && $this->decrypt(strval($existing)) === $value ? $existing : self::PREFIX . Crypt::encryptString(json_encode($value, JSON_THROW_ON_ERROR));
        }

        return $data;
    }

    private function blank(mixed $value): bool {
        return $value === null || $value === '';
    }

    private function decrypt(string $value): mixed {
        try {
            return json_decode(Crypt::decryptString(substr($value, strlen(self::PREFIX))), true);
        } catch (DecryptException $exception) {
            report($exception);

            return '';
        }
    }

    private function sealed(mixed $value): bool {
        return is_string($value) && str_starts_with($value, self::PREFIX);
    }

}

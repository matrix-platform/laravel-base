<?php //>

namespace Tests\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use MatrixPlatform\Http\Controllers\BaseController;
use Tests\FeatureTestCase;

/**
 * @phpstan-require-extends FeatureTestCase
 */
trait UsesRemoteDisk {

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     * @return array<string, string>
     */
    private function signed(TestResponse $response): array {
        $response->assertRedirect();

        $location = strval($response->headers->get('Location'));

        $this->assertStringStartsWith('https://bucket.test/', $location);

        parse_str(strval(parse_url($location, PHP_URL_QUERY)), $query);

        $signed = [];

        foreach ($query as $key => $value) {
            $signed[strval($key)] = is_string($value) ? $value : '';
        }

        return $signed;
    }

    private function travelIntoNextWindow(int $seconds): int {
        $start = (intdiv(time(), BaseController::TEMPORARY_URL_WINDOW) + 1) * BaseController::TEMPORARY_URL_WINDOW;

        $this->travelTo(Carbon::createFromTimestamp($start + $seconds));

        return $start;
    }

    private function useRemoteDisk(string $setting): void {
        config()->set('filesystems.disks.remote', ['driver' => 's3', 'bucket' => 'probe']);
        config()->set($setting, 'remote');

        Storage::fake('remote')->buildTemporaryUrlsUsing(
            fn (string $path, DateTimeInterface $expiration, array $options): string => "https://bucket.test/{$path}?" . http_build_query(['expires' => $expiration->getTimestamp()] + $options)
        );
    }

}

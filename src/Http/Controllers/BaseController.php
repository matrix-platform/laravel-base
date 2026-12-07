<?php //>

namespace MatrixPlatform\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MatrixPlatform\Routing\ActionRoutes;
use MatrixPlatform\Services\FileService;
use MatrixPlatform\Services\FileStorage;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

abstract class BaseController extends Controller {

    public const TEMPORARY_URL_WINDOW = 300;

    /**
     * @param array<string, mixed> $parameters
     */
    public function callAction($method, $parameters): Response {
        $run = fn () => $this->{$method}(...array_values($parameters));
        $action = ActionRoutes::attribute(new ReflectionMethod($this, $method));

        if ($action === null) {
            error('undeclared-action');
        }

        $data = $action->transaction ? DB::transaction($run) : $run();

        return $data instanceof Response ? $data : response()->json(['success' => true, 'data' => $data]);
    }

    protected function optionalInteger(Request $request, string $key): ?int {
        return $request->filled($key) ? $request->integer($key) : null;
    }

    protected function optionalString(Request $request, string $key): ?string {
        return $request->filled($key) ? $request->string($key)->value() : null;
    }

    /**
     * @param array<string, string> $options
     */
    protected function redirectToTemporaryUrl(string $disk, string $location, string $cache, array $options = []): RedirectResponse {
        $now = now()->getTimestamp();
        $boundary = $this->nextWindowBoundary($now);
        $url = Storage::disk($disk)->temporaryUrl($location, Carbon::createFromTimestamp($boundary + self::TEMPORARY_URL_WINDOW), $options);

        return redirect($url, 302)->header('Cache-Control', "{$cache}, max-age=" . ($boundary - $now));
    }

    protected function serve(string $disk, string $location, string $name, ?string $mimeType): Response {
        $storage = Storage::disk($disk);

        if (!$storage->exists($location)) {
            error('data-not-found', 404);
        }

        $disposition = app(FileService::class)->isInlineSafe($mimeType) ? 'inline' : 'attachment';
        $type = $mimeType === null ? 'application/octet-stream' : $mimeType;

        if (app(FileStorage::class)->isLocal($disk)) {
            return $storage->response($location, $name, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff'], $disposition);
        }

        return $this->redirectToTemporaryUrl($disk, $location, 'private', [
            'ResponseContentType' => $type,
            'ResponseContentDisposition' => HeaderUtils::makeDisposition($disposition, $name, str_replace('%', '', Str::ascii($name)))
        ]);
    }

    private function nextWindowBoundary(int $timestamp): int {
        return (intdiv($timestamp, self::TEMPORARY_URL_WINDOW) + 1) * self::TEMPORARY_URL_WINDOW;
    }

}

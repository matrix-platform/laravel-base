<?php //>

namespace MatrixPlatform\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use MatrixPlatform\Models\DriveNode;
use MatrixPlatform\Models\DriveNodeType;
use MatrixPlatform\Models\File;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Admin\DriveService;
use Throwable;

class FileService {

    private const FOLDER = 'files/';

    private const INLINE_PREFIXES = ['audio/', 'video/'];

    private const INLINE_TYPES = ['application/pdf', 'image/avif', 'image/gif', 'image/jpeg', 'image/png', 'image/webp'];

    public function bytes(string $value): int {
        $trimmed = trim($value);
        $unit = strtolower(substr($trimmed, -1));
        $number = (int) $trimmed;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number
        };
    }

    public function disk(int $privilege): string {
        return config()->string($privilege === File::PUBLIC ? 'matrix.file-public-disk' : 'matrix.file-private-disk');
    }

    /**
     * @return array{path: string, name: string, mime_type: ?string, size: int, width: ?int, height: ?int, seconds: ?int}
     */
    public function entry(File $file): array {
        return [
            'path' => $file->path,
            'name' => $file->name,
            'mime_type' => $file->mime_type,
            'size' => $file->size,
            'width' => $file->width,
            'height' => $file->height,
            'seconds' => $file->seconds
        ];
    }

    public function find(string $path): File {
        return File::query()->where('path', $path)->firstOrFail();
    }

    public function import(string $path, int $privilege = File::PUBLIC, ?string $usage = null): File {
        if (!is_file($path)) {
            error('data-not-found', 404);
        }

        $copy = strval(tempnam(sys_get_temp_dir(), 'import'));

        copy($path, $copy);

        try {
            return $this->upload(new UploadedFile($copy, basename($path), null, null, true), $privilege, 0, [], $usage);
        } finally {
            if (is_file($copy)) {
                unlink($copy);
            }
        }
    }

    public function isInlineSafe(?string $mimeType): bool {
        return in_array($mimeType, self::INLINE_TYPES, true) || Str::startsWith((string) $mimeType, self::INLINE_PREFIXES);
    }

    public function isRasterImage(?string $mimeType): bool {
        return str_starts_with((string) $mimeType, 'image/') && $mimeType !== 'image/svg+xml';
    }

    public function location(File $file): string {
        return app(FileStorage::class)->location(self::FOLDER, $file->path);
    }

    public function maxUploadSize(): int {
        $limits = array_filter(
            [$this->bytes(strval(ini_get('upload_max_filesize'))), $this->bytes(strval(ini_get('post_max_size')))],
            fn (int $bytes): bool => $bytes > 0
        );

        return $limits === [] ? 0 : min($limits);
    }

    public function orient(string $path): void {
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? array_get_value($exif, 'Orientation') : null;

        if (!is_int($orientation) || $orientation === 1) {
            return;
        }

        $encoded = (string) $this->decode($path)->encode();

        file_put_contents($path, $encoded);

        clearstatcache(true, $path);
    }

    /**
     * @param array<mixed> $entries
     * @return list<array<string, mixed>>
     */
    public function resolveDriveReferences(array $entries, User $actor): array {
        $entries = array_values(array_filter($entries, is_array(...)));
        $ids = array_values(array_unique(array_map(
            fn (array $entry): int => (int) $entry['id'],
            array_filter($entries, fn (array $entry): bool => array_key_exists('id', $entry))
        )));
        $nodes = $ids === [] ? [] : DriveNode::query()->whereIn('id', $ids)->get()->keyBy('id')->all();
        $paths = array_values(array_unique(array_map(fn (DriveNode $node): string => File::DRIVE_PREFIX . $node->path, $nodes)));
        $files = $paths === [] ? [] : File::query()->whereIn('path', $paths)->get()->keyBy('path')->all();
        $drive = app(DriveService::class);
        $allowed = [];
        $resolved = [];

        foreach ($entries as $entry) {
            if (!array_key_exists('id', $entry)) {
                $resolved[] = $entry;

                continue;
            }

            $node = array_get_value($nodes, (int) $entry['id']);

            if ($node === null || $node->type !== DriveNodeType::File || $node->size === null || $node->hash === null) {
                error('invalid-drive-file');
            }

            if (!array_key_exists($node->id, $allowed)) {
                $drive->requireAllowed($node, $actor);

                $allowed[$node->id] = true;
            }

            $path = File::DRIVE_PREFIX . $node->path;
            $file = array_get_value($files, $path);

            if ($file === null) {
                $file = new File();

                $file->name = $node->name;
                $file->path = $path;
                $file->size = $node->size;
                $file->hash = $node->hash;
                $file->mime_type = $node->mime_type;
                $file->width = $node->width;
                $file->height = $node->height;
                $file->seconds = $node->seconds;
                $file->privilege = File::PRIVATE;

                $file->save();

                $files[$path] = $file;
            }

            $resolved[] = [
                'path' => $file->path,
                'name' => $node->name,
                'mime_type' => $node->mime_type,
                'size' => $node->size,
                'width' => $node->width,
                'height' => $node->height,
                'seconds' => $node->seconds
            ];
        }

        return $resolved;
    }

    public function thumbnail(string $disk, string $source, string $destination, string $size): void {
        $storage = Storage::disk($disk);

        if (!$storage->exists($source)) {
            error('data-not-found', 404);
        }

        if ($storage->exists($destination)) {
            return;
        }

        $width = $this->thumbnailWidth($size);

        if ($width === null) {
            return;
        }

        $encoded = (string) $this->decodeBinary(strval($storage->get($source)))
            ->scaleDown(width: $width)
            ->encode(new WebpEncoder(quality: config()->integer('matrix.thumbnail-quality')));

        app(FileStorage::class)->writeAtomically($disk, $destination, $encoded);
    }

    public function thumbnailLocation(File $file, string $size): string {
        return app(FileStorage::class)->thumbnailLocation(self::FOLDER, $file->path, $size);
    }

    public function thumbnailWidth(string $size): ?int {
        $width = array_get_value(config()->array('matrix.thumbnail-sizes'), $size);

        return is_int($width) ? $width : null;
    }

    public function update(string $path, string $name, ?string $description): File {
        $file = $this->find($path);

        $file->name = $name;
        $file->description = $description;

        $file->save();

        return $file;
    }

    /**
     * @param list<string>|null $patterns
     */
    public function upload(UploadedFile $file, int $privilege = File::PUBLIC, ?int $maxSize = null, ?array $patterns = null, ?string $usage = null): File {
        $mime = $file->getMimeType();
        $allowed = $patterns === null ? $this->patterns() : $patterns;
        $limit = $maxSize === null ? $this->limit() : $maxSize;
        $rawSize = $file->getSize();

        if ($allowed !== [] && !$this->accepts($allowed, strval($mime))) {
            error('invalid-mime-type');
        }

        if ($limit > 0 && $rawSize > $limit) {
            error('file-too-large');
        }

        if ($this->isRasterImage($mime)) {
            $this->orient($file->getPathname());
        }

        $size = $file->getSize();
        $hash = app(FileStorage::class)->hash($file);

        $existing = File::query()
            ->where('hash', $hash)
            ->where('size', $size)
            ->where('privilege', $privilege)
            ->where('usage', $usage)
            ->first();

        if ($existing !== null && Storage::disk($this->disk($existing->privilege))->exists($this->location($existing))) {
            return $existing;
        }

        $disk = $this->disk($privilege);
        $path = app(FileStorage::class)->store($file, $disk, self::FOLDER);

        $record = new File();

        $record->name = $file->getClientOriginalName();
        $record->path = $path;
        $record->size = $size;
        $record->hash = $hash;
        $record->mime_type = $mime;
        $record->privilege = $privilege;
        $record->usage = $usage;

        $this->measure($record, $file->getPathname());

        $record->save();

        return $record;
    }

    /**
     * @param list<string> $patterns
     */
    private function accepts(array $patterns, string $mime): bool {
        foreach ($patterns as $pattern) {
            $matched = @preg_match($pattern, $mime);

            if ($matched === false) {
                Log::warning('file.invalid-mime-pattern', ['pattern' => $pattern]);

                continue;
            }

            if ($matched === 1) {
                return true;
            }
        }

        return false;
    }

    private function decode(string $path): ImageInterface {
        try {
            return ImageManager::usingDriver(GdDriver::class)->decode($path);
        } catch (Throwable) {
            error('image-decode-failed');
        }
    }

    private function decodeBinary(string $binary): ImageInterface {
        try {
            return ImageManager::usingDriver(GdDriver::class)->decodeBinary($binary);
        } catch (Throwable) {
            error('image-decode-failed');
        }
    }

    private function limit(): int {
        return (int) cfg('file.max-size');
    }

    private function measure(File $record, string $path): void {
        $measured = app(MediaMeasurer::class)->measure($record->mime_type, $path);

        $record->width = $measured['width'];
        $record->height = $measured['height'];
        $record->seconds = $measured['seconds'];
    }

    /**
     * @return list<string>
     */
    private function patterns(): array {
        $patterns = cfg('file.mime-patterns');

        return tokenize(is_string($patterns) ? $patterns : null);
    }

}

<?php //>

namespace Tests\Feature\Http\Controllers;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use MatrixPlatform\Http\Controllers\BaseController;
use MatrixPlatform\Models\DriveNode;
use MatrixPlatform\Models\File;
use MatrixPlatform\Models\User;
use MatrixPlatform\Services\Admin\DriveService;
use MatrixPlatform\Services\FileService;
use Tests\Factories\UserFactory;
use Tests\FeatureTestCase;
use Tests\Support\UsesRemoteDisk;

class FileControllerTest extends FeatureTestCase {

    use UsesRemoteDisk;

    protected function setUp(): void {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
    }

    /**
     * @return array{0: File, 1: DriveNode}
     */
    private function driveLinked(?UploadedFile $upload = null): array {
        $node = app(DriveService::class)->upload(DriveNode::query()->findOrFail(DriveNode::ROOT), $upload === null ? UploadedFile::fake()->createWithContent('cover.bin', 'drive-bytes') : $upload, $this->user());

        if ($node->size === null || $node->hash === null) {
            $this->fail('expected the uploaded drive node to have a size and hash');
        }

        $file = new File();

        $file->name = $node->name;
        $file->path = File::DRIVE_PREFIX . $node->path;
        $file->size = $node->size;
        $file->hash = $node->hash;
        $file->mime_type = $node->mime_type;
        $file->privilege = File::PRIVATE;

        $file->save();

        return [$file, $node];
    }

    private function stored(int $privilege, ?UploadedFile $upload = null): File {
        return app(FileService::class)->upload($upload === null ? UploadedFile::fake()->createWithContent('regular.bin', 'regular-bytes') : $upload, $privilege);
    }

    private function user(): User {
        return UserFactory::new()->createOne();
    }

    public function test_a_public_uploaded_file_redirects_to_its_public_url(): void {
        $file = $this->stored(File::PUBLIC);
        $location = app(FileService::class)->location($file);

        $response = $this->get("api/files/{$file->path}");

        $response->assertRedirect(Storage::disk('public')->url($location));
        Storage::disk('public')->assertExists($location);
    }

    public function test_a_public_uploaded_image_with_a_size_parameter_redirects_to_its_thumbnail(): void {
        $file = $this->stored(File::PUBLIC, UploadedFile::fake()->image('photo.png', 200, 100));
        $thumbnailLocation = app(FileService::class)->thumbnailLocation($file, 'icon');

        $response = $this->get("api/files/{$file->path}?size=icon");

        $response->assertRedirect(Storage::disk('public')->url($thumbnailLocation));
        Storage::disk('public')->assertExists($thumbnailLocation);
    }

    public function test_a_private_uploaded_file_is_refused_with_not_found(): void {
        $file = $this->stored(File::PRIVATE);

        $this->get("api/files/{$file->path}")
            ->assertNotFound()
            ->assertContent('');
    }

    public function test_a_drive_linked_file_missing_from_storage_is_not_found(): void {
        [$file, $node] = $this->driveLinked(UploadedFile::fake()->image('cover.png', 200, 100));
        $service = app(DriveService::class);

        Storage::disk($service->disk())->delete($service->location($node));

        $this->get("api/files/{$file->path}")
            ->assertNotFound()
            ->assertContent('');

        $this->get("api/files/{$file->path}?size=icon")
            ->assertNotFound()
            ->assertContent('');
    }

    public function test_a_drive_linked_file_whose_node_is_gone_is_not_found(): void {
        [$file, $node] = $this->driveLinked();

        $node->forceDelete();

        $this->get("api/files/{$file->path}")
            ->assertNotFound()
            ->assertContent('');
    }

    public function test_a_cached_thumbnail_is_not_found_once_its_source_is_gone(): void {
        [$file, $node] = $this->driveLinked(UploadedFile::fake()->image('cover.png', 200, 100));
        $service = app(DriveService::class);

        $this->get("api/files/{$file->path}?size=icon")->assertOk();

        Storage::disk($service->disk())->delete($service->location($node));

        $this->get("api/files/{$file->path}?size=icon")
            ->assertNotFound()
            ->assertContent('');
    }

    public function test_a_drive_linked_file_streams_its_content(): void {
        [$file] = $this->driveLinked();

        $response = $this->get("api/files/{$file->path}");

        $response->assertOk();
        $this->assertSame('drive-bytes', $response->streamedContent());
    }

    public function test_a_drive_linked_file_still_streams_after_its_node_is_trashed(): void {
        [$file, $node] = $this->driveLinked();

        app(DriveService::class)->trash($node, $this->user());

        $response = $this->get("api/files/{$file->path}");

        $response->assertOk();
        $this->assertSame('drive-bytes', $response->streamedContent());
    }

    public function test_a_shared_drive_file_downloads_under_the_earliest_live_node_name(): void {
        [$file, $alpha] = $this->driveLinked(UploadedFile::fake()->createWithContent('alpha.pdf', 'same-bytes'));
        $beta = app(DriveService::class)->upload(DriveNode::query()->findOrFail(DriveNode::ROOT), UploadedFile::fake()->createWithContent('beta.pdf', 'same-bytes'), $this->user());
        $gamma = app(DriveService::class)->upload(DriveNode::query()->findOrFail(DriveNode::ROOT), UploadedFile::fake()->createWithContent('gamma.pdf', 'same-bytes'), $this->user());

        app(DriveService::class)->trash($alpha, $this->user());
        $gamma->touch();
        $beta->touch();

        $this->assertStringContainsString('beta.pdf', strval($this->get("api/files/{$file->path}")->headers->get('Content-Disposition')));
    }

    public function test_a_drive_linked_image_with_a_size_parameter_streams_a_webp_thumbnail(): void {
        [$file] = $this->driveLinked(UploadedFile::fake()->image('cover.png', 200, 100));

        $response = $this->get("api/files/{$file->path}?size=icon");

        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/webp');
        $this->assertSame('RIFF', substr($response->streamedContent(), 0, 4));
    }

    public function test_a_drive_linked_image_streams_inline_without_sniffing(): void {
        [$file] = $this->driveLinked(UploadedFile::fake()->image('cover.png', 20, 10));

        $response = $this->get("api/files/{$file->path}");

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline', strval($response->headers->get('Content-Disposition')));
    }

    public function test_a_drive_linked_svg_downloads_as_an_attachment_without_sniffing(): void {
        [$file] = $this->driveLinked(UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));

        $response = $this->get("api/files/{$file->path}");

        $response->assertHeader('Content-Type', 'image/svg+xml');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', strval($response->headers->get('Content-Disposition')));
    }

    public function test_an_unknown_path_is_not_found(): void {
        $this->get('api/files/nowhere/missing.bin')
            ->assertNotFound()
            ->assertContent('');
    }

    public function test_a_public_file_on_a_non_local_disk_redirects_to_a_temporary_url_that_is_stable_within_the_window(): void {
        $this->useRemoteDisk('matrix.file-public-disk');
        $start = $this->travelIntoNextWindow(60);

        $file = $this->stored(File::PUBLIC);
        $response = $this->get("api/files/{$file->path}");

        $this->assertSame(['expires' => strval($start + 2 * BaseController::TEMPORARY_URL_WINDOW)], $this->signed($response));
        $this->assertSame(strval(BaseController::TEMPORARY_URL_WINDOW - 60), $response->headers->getCacheControlDirective('max-age'));
        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame(strval($response->headers->get('Location')), $this->get("api/files/{$file->path}")->headers->get('Location'));
    }

    public function test_a_public_image_on_a_non_local_disk_redirects_to_its_generated_thumbnail(): void {
        $this->useRemoteDisk('matrix.file-public-disk');

        $file = $this->stored(File::PUBLIC, UploadedFile::fake()->image('photo.png', 200, 100));
        $thumbnailLocation = app(FileService::class)->thumbnailLocation($file, 'icon');

        $response = $this->get("api/files/{$file->path}?size=icon");

        $this->signed($response);
        $this->assertStringStartsWith("https://bucket.test/{$thumbnailLocation}?", strval($response->headers->get('Location')));
        Storage::disk('remote')->assertExists($thumbnailLocation);
    }

    public function test_a_drive_linked_file_on_a_non_local_disk_redirects_with_its_name_and_type(): void {
        $this->useRemoteDisk('matrix.drive-disk');

        [$file] = $this->driveLinked(UploadedFile::fake()->createWithContent('report.pdf', '%PDF-1.4 drive'));
        $response = $this->get("api/files/{$file->path}");
        $query = $this->signed($response);

        $this->assertSame('application/pdf', $query['ResponseContentType']);
        $this->assertSame('inline; filename=report.pdf', $query['ResponseContentDisposition']);
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function test_a_drive_linked_svg_on_a_non_local_disk_is_signed_as_an_attachment(): void {
        $this->useRemoteDisk('matrix.drive-disk');

        [$file] = $this->driveLinked(UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'));

        $this->assertStringStartsWith('attachment', $this->signed($this->get("api/files/{$file->path}"))['ResponseContentDisposition']);
    }

    public function test_a_drive_linked_file_missing_from_a_non_local_disk_is_not_found(): void {
        $this->useRemoteDisk('matrix.drive-disk');

        [$file, $node] = $this->driveLinked();
        $service = app(DriveService::class);

        Storage::disk('remote')->delete($service->location($node));

        $this->get("api/files/{$file->path}")
            ->assertNotFound()
            ->assertContent('');
    }

}

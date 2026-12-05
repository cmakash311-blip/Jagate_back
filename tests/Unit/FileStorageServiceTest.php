<?php

namespace Tests\Unit;

use App\Core\Services\FileStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

class FileStorageServiceTest extends TestCase
{
    public function test_stores_valid_society_image_with_uuid_and_computes_usage(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $service = app(FileStorageService::class);
        $file = UploadedFile::fake()->image('logo.png', 100, 100);

        $stored = $service->storeSocietyFile($file, 42, 'logo', 'public');

        $this->assertStringStartsWith('public:societies/42/logo/', $stored);
        $this->assertStringEndsWith('.png', $stored);
        $this->assertStringNotContainsString('logo.png', $stored);

        $relativePath = substr($stored, strlen('public:'));
        Storage::disk('public')->assertExists($relativePath);
        $this->assertGreaterThan(0, $service->getSocietyStorageBytes(42));
        $this->assertSame(0, $service->getSocietyStorageBytes(99));
    }

    public function test_rejects_spoofed_php_payload_claiming_to_be_png(): void
    {
        Storage::fake('public');

        $service = app(FileStorageService::class);
        $spoofed = UploadedFile::fake()->createWithContent('evil.png', '<?php echo "pwned"; ?>');

        $this->expectException(InvalidArgumentException::class);
        $service->storeSocietyFile($spoofed, 42, 'logo', 'public');
    }

    public function test_rejects_oversized_file(): void
    {
        Storage::fake('public');

        $service = app(FileStorageService::class);
        $file = UploadedFile::fake()->image('huge.png')->size(3000); // ~3MB > 2MB limit

        $this->expectException(InvalidArgumentException::class);
        $service->storeSocietyFile($file, 42, 'logo', 'public');
    }
}

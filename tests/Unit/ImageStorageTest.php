<?php

namespace Tests\Unit;

use App\Services\ImageStorage;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Tests\TestCase;

class ImageStorageTest extends TestCase
{
    public function test_local_image_references_keep_using_the_public_storage_url(): void
    {
        config()->set('services.cloudinary', [
            'cloud_name' => null,
            'api_key' => null,
            'api_secret' => null,
        ]);

        $url = app(ImageStorage::class)->url('products/sample.jpg');

        $this->assertSame(asset('storage/products/sample.jpg'), $url);
    }

    public function test_cloudinary_image_references_resolve_to_secure_delivery_urls(): void
    {
        config()->set('services.cloudinary', [
            'cloud_name' => 'demo',
            'api_key' => 'test',
            'api_secret' => 'test',
        ]);

        $url = app(ImageStorage::class)->url('cloudinary:products/sample');

        $this->assertStringStartsWith(
            'https://res.cloudinary.com/demo/image/upload/v1/products/sample',
            $url
        );
    }

    public function test_missing_cloudinary_credentials_fail_outside_local_and_test_environments(): void
    {
        config()->set('app.env', 'production');
        config()->set('services.cloudinary', [
            'cloud_name' => null,
            'api_key' => null,
            'api_secret' => null,
        ]);

        $this->expectException(RuntimeException::class);

        app(ImageStorage::class)->store(
            UploadedFile::fake()->create('sample.png', 10, 'image/png'),
            'products'
        );
    }
}

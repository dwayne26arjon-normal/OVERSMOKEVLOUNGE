<?php

namespace App\Services;

use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ImageStorage
{
    private ?Cloudinary $cloudinary = null;

    public function store(UploadedFile $file, string $folder): string
    {
        if (! $this->hasCloudinaryCredentials()) {
            $path = $file->store($folder, 'public');

            if (! is_string($path)) {
                throw new RuntimeException('The image could not be saved to local storage.');
            }

            return $path;
        }

        $result = $this->cloudinary()->uploadApi()->upload($file->getRealPath(), [
            'folder' => $folder,
            'resource_type' => 'image',
        ]);

        if (! is_string($result['public_id'] ?? null) || $result['public_id'] === '') {
            throw new RuntimeException('Cloudinary did not return an image identifier.');
        }

        return 'cloudinary:'.$result['public_id'];
    }

    public function url(?string $reference): ?string
    {
        if ($reference === null || $reference === '') {
            return null;
        }

        if (str_starts_with($reference, 'cloudinary:')) {
            $publicId = substr($reference, strlen('cloudinary:'));

            return (string) $this->cloudinary()->image($publicId);
        }

        if (preg_match('#^https?://#i', $reference) === 1) {
            return $reference;
        }

        return asset('storage/'.$reference);
    }

    public function delete(?string $reference): bool
    {
        if ($reference === null || $reference === '') {
            return true;
        }

        if (! str_starts_with($reference, 'cloudinary:')) {
            return Storage::disk('public')->delete($reference);
        }

        $result = $this->cloudinary()->uploadApi()->destroy(
            substr($reference, strlen('cloudinary:'))
        );

        if (($result['result'] ?? null) === 'ok') {
            return true;
        }

        if (($result['result'] ?? null) === 'not found') {
            return false;
        }

        throw new RuntimeException('Cloudinary did not confirm image deletion.');
    }

    private function hasCloudinaryCredentials(): bool
    {
        $credentials = [
            config('services.cloudinary.cloud_name'),
            config('services.cloudinary.api_key'),
            config('services.cloudinary.api_secret'),
        ];
        $configuredCount = count(array_filter(
            $credentials,
            fn ($credential) => is_string($credential) && trim($credential) !== ''
        ));

        if ($configuredCount === 0) {
            if (in_array(config('app.env'), ['local', 'testing'], true)) {
                return false;
            }

            throw new RuntimeException('Cloudinary credentials are not configured.');
        }

        if ($configuredCount !== count($credentials)) {
            throw new RuntimeException('Cloudinary credentials are incomplete.');
        }

        return true;
    }

    private function cloudinary(): Cloudinary
    {
        if (! $this->hasCloudinaryCredentials()) {
            throw new RuntimeException('Cloudinary credentials are not configured.');
        }

        return $this->cloudinary ??= new Cloudinary([
            'cloud' => [
                'cloud_name' => config('services.cloudinary.cloud_name'),
                'api_key' => config('services.cloudinary.api_key'),
                'api_secret' => config('services.cloudinary.api_secret'),
            ],
            'url' => [
                'secure' => true,
            ],
        ]);
    }
}

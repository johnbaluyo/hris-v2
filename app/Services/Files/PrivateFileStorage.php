<?php

namespace App\Services\Files;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PrivateFileStorage
{
    public function diskName(): string
    {
        return (string) config('filesystems.dts_disk', 'dts_nas');
    }

    public function disk(): FilesystemAdapter
    {
        return Storage::disk($this->diskName());
    }

    public function store(UploadedFile $upload, string $directory): string
    {
        $path = $this->disk()->putFile($directory, $upload);

        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('NAS file upload failed.');
        }

        return $path;
    }

    public function exists(string $path): bool
    {
        return $this->locate($path) !== null;
    }

    public function delete(string $path): bool
    {
        $disk = $this->locate($path);

        return $disk === null || $disk->delete($path);
    }

    /** @param array<string, string> $headers */
    public function response(string $path, string $name, array $headers = []): StreamedResponse
    {
        $disk = $this->locate($path);
        abort_unless($disk !== null, 404);

        return $disk->response($path, $name, $headers);
    }

    /** @param array<string, string> $headers */
    public function download(string $path, string $name, array $headers = []): StreamedResponse
    {
        $disk = $this->locate($path);
        abort_unless($disk !== null, 404);

        return $disk->download($path, $name, $headers);
    }

    public function checksum(string $path): ?string
    {
        $disk = $this->locate($path);
        if ($disk === null) {
            return null;
        }

        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private function locate(string $path): ?FilesystemAdapter
    {
        $nas = Storage::disk($this->diskName());
        if ($nas->exists($path)) {
            return $nas;
        }

        $legacy = Storage::disk('local');

        return $legacy->exists($path) ? $legacy : null;
    }
}

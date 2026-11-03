<?php

namespace App\Console\Commands;

use App\Services\Files\PrivateFileStorage;
use Illuminate\Console\Command;

class CheckDtsNas extends Command
{
    protected $signature = 'dts:nas-check';

    protected $description = 'Verify that the configured private HRIS NAS storage is readable and writable';

    public function handle(PrivateFileStorage $storage): int
    {
        $diskName = $storage->diskName();
        $root = (string) config("filesystems.disks.{$diskName}.root", '(not configured)');
        $temporaryPath = '.health-check/'.uniqid('laravel-', true).'.tmp';

        $this->line('DTS NAS path: '.$root);

        if (! is_dir($root)) {
            $this->components->error('Directory exists: FAILED');

            return self::FAILURE;
        }
        $this->components->info('Directory exists: OK');

        if (! is_readable($root)) {
            $this->components->error('Read access: FAILED');

            return self::FAILURE;
        }
        $this->components->info('Read access: OK');

        try {
            if (! $storage->disk()->put($temporaryPath, 'HRIS NAS health check '.now()->toIso8601String())) {
                throw new \RuntimeException('The temporary file could not be written.');
            }
            $this->components->info('Write access: OK');

            if (! $storage->disk()->delete($temporaryPath) || $storage->disk()->exists($temporaryPath)) {
                throw new \RuntimeException('The temporary file could not be removed.');
            }
            $this->components->info('Temporary file cleanup: OK');
        } catch (\Throwable $exception) {
            $this->components->error('NAS check failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->components->info('DTS NAS storage is ready.');

        return self::SUCCESS;
    }
}

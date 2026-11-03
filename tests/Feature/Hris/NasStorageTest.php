<?php

namespace Tests\Feature\Hris;

use App\Services\Files\PrivateFileStorage;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NasStorageTest extends TestCase
{
    public function test_deletion_targets_nas_and_falls_back_to_legacy_local_storage(): void
    {
        Storage::fake('dts_nas');
        Storage::fake('local');
        $storage = app(PrivateFileStorage::class);

        Storage::disk('dts_nas')->put('hris/new.pdf', 'new');
        $this->assertTrue($storage->delete('hris/new.pdf'));
        Storage::disk('dts_nas')->assertMissing('hris/new.pdf');

        Storage::disk('local')->put('hris/legacy.pdf', 'legacy');
        $this->assertTrue($storage->delete('hris/legacy.pdf'));
        Storage::disk('local')->assertMissing('hris/legacy.pdf');
    }

    public function test_nas_health_check_writes_and_cleans_up_a_temporary_file(): void
    {
        Storage::fake('dts_nas');
        config()->set('filesystems.disks.dts_nas.root', Storage::disk('dts_nas')->path(''));

        $this->artisan('dts:nas-check')
            ->expectsOutputToContain('DTS NAS storage is ready.')
            ->assertSuccessful();

        $this->assertSame([], Storage::disk('dts_nas')->allFiles());
    }
}

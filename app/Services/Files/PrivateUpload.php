<?php

namespace App\Services\Files;

use App\Models\PrivateFile;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PrivateUpload
{
    public function __construct(private readonly PrivateFileStorage $storage) {}

    public function store(UploadedFile $upload, User $owner, User $actor, string $purpose): PrivateFile
    {
        try {
            $path = $this->storage->store($upload, 'hris/'.$owner->id.'/'.$purpose);
        } catch (\Throwable $exception) {
            Log::error('HRIS NAS upload failed', [
                'message' => $exception->getMessage(),
                'user_id' => $actor->id,
                'owner_id' => $owner->id,
                'purpose' => $purpose,
            ]);

            throw new HttpException(503, 'The file could not be uploaded. Please try again or contact the system administrator.', $exception);
        }

        try {
            return DB::transaction(function () use ($upload, $owner, $actor, $purpose, $path) {
                $file = PrivateFile::create(['user_id' => $owner->id, 'actor_id' => $actor->id, 'purpose' => $purpose,
                    'original_name' => mb_substr(basename($upload->getClientOriginalName()), 0, 255), 'path' => $path,
                    'mime' => $upload->getMimeType(), 'size' => $upload->getSize(), 'checksum' => hash_file('sha256', $upload->getRealPath())]);
                Audit::record('file.uploaded', $file, $actor->id);

                return $file;
            });
        } catch (\Throwable $exception) {
            $this->storage->delete($path);
            throw $exception;
        }
    }

    public function discard(?PrivateFile $file): void
    {
        if (! $file instanceof PrivateFile) {
            return;
        }

        $this->storage->delete($file->path);
        $file->delete();
    }
}

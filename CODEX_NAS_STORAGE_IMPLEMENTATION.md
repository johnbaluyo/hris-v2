# Codex Implementation Task: Move Laravel 7 DTS Upload Storage to Synology NAS

## Goal

Update this Laravel 7 project so that **all new DTS file uploads are stored on the mounted Synology NAS** instead of the Laravel server's local/public upload directories.

The Synology NFS share is already mounted on the Ubuntu application server at:

```text
/mnt/synology/dts
```

Do not modify the NFS/server configuration as part of this task. Implement the application-side changes only.

---

## Important Constraints

- Framework: **Laravel 7**
- Production OS: Ubuntu
- PHP-FPM/Nginx user is expected to be `www-data`
- NAS mount point:

```text
/mnt/synology/dts
```

- The NAS should be treated as **private application storage**.
- Do not assume the NAS is directly accessible through a public URL.
- Store **relative paths** in the database, not `/mnt/synology/dts/...` absolute paths.
- Preserve existing validation, authorization, database relationships, and file naming behavior unless a change is required for NAS compatibility.
- Do not silently fall back to local storage when the NAS is unavailable. Upload failures should be logged and returned as a normal application error.
- Avoid loading large files fully into PHP memory when serving downloads.

---

## 1. Add Environment Configuration

Add the following to `.env.example`:

```env
DTS_NAS_PATH=/mnt/synology/dts
DTS_STORAGE_DISK=dts_nas
```

Production `.env` should contain:

```env
DTS_NAS_PATH=/mnt/synology/dts
DTS_STORAGE_DISK=dts_nas
```

Do not hard-code the NAS path throughout controllers/models.

---

## 2. Add a Laravel Filesystem Disk

Update `config/filesystems.php` and add:

```php
'dts_nas' => [
    'driver' => 'local',
    'root' => env('DTS_NAS_PATH', '/mnt/synology/dts'),
    'visibility' => 'private',
],
```

Use the disk through:

```php
Storage::disk(config('filesystems.dts_disk', 'dts_nas'))
```

or, if simpler for this project:

```php
Storage::disk(env('DTS_STORAGE_DISK', 'dts_nas'))
```

Prefer configuration access over repeated direct `env()` calls outside config files.

A cleaner option is to add near the top level of `config/filesystems.php`:

```php
'dts_disk' => env('DTS_STORAGE_DISK', 'dts_nas'),
```

Then application code can use:

```php
$disk = config('filesystems.dts_disk', 'dts_nas');
```

---

## 3. Audit Existing Upload Code

Search the project for all DTS file upload/write logic, including:

```text
move(
store(
storeAs(
put(
putFile(
putFileAs(
Storage::disk(
public_path(
storage_path(
base_path(
UploadedFile
file(
attachment
upload
document
video
image
pdf
```

Also inspect controllers, services, repositories, jobs, and models that create, update, replace, delete, preview, or download uploaded files.

Identify every location where uploaded files are currently written to paths such as:

```text
public/
public/uploads/
public/files/
storage/app/
storage/app/public/
```

Replace only the file-storage behavior needed for DTS files.

---

## 4. Change New Uploads to the NAS Disk

Use Laravel Storage instead of direct filesystem operations whenever practical.

Preferred pattern:

```php
use Illuminate\Support\Facades\Storage;

$disk = config('filesystems.dts_disk', 'dts_nas');

$storedPath = Storage::disk($disk)->putFileAs(
    $directory,
    $request->file('file'),
    $filename
);
```

Or:

```php
$storedPath = $request->file('file')->storeAs(
    $directory,
    $filename,
    $disk
);
```

The value saved to the database should look like:

```text
documents/2026/10/example.pdf
```

and NOT:

```text
/mnt/synology/dts/documents/2026/10/example.pdf
```

The physical file will therefore be stored at:

```text
/mnt/synology/dts/documents/2026/10/example.pdf
```

Preserve the project's current folder organization where reasonable.

---

## 5. Update Replacement and Delete Logic

Any code that replaces or deletes an uploaded DTS file must also use the NAS disk.

Example:

```php
$disk = config('filesystems.dts_disk', 'dts_nas');

if ($oldPath && Storage::disk($disk)->exists($oldPath)) {
    Storage::disk($disk)->delete($oldPath);
}
```

Do not use:

```php
unlink(public_path(...));
```

for NAS-managed files.

---

## 6. Update File Retrieval / Downloads

Do not generate a public URL to `/mnt/synology/dts`.

For authorized downloads:

1. Validate the current user is allowed to access the document.
2. Verify the file exists on the NAS disk.
3. Return it as a file/download response.

Preferred Laravel pattern:

```php
$disk = config('filesystems.dts_disk', 'dts_nas');

if (! Storage::disk($disk)->exists($storedPath)) {
    abort(404);
}

return Storage::disk($disk)->download(
    $storedPath,
    $downloadName
);
```

If the existing project uses inline previewing for PDFs/images, preserve that behavior using the NAS disk.

For very large files/videos, avoid `Storage::get()` followed by `response($contents)`, because that reads the whole file into PHP memory. Prefer streamed/file responses. Do not add Nginx configuration in this task unless the repository already manages Nginx config.

---

## 7. Preserve Access to Existing Legacy Files

Do not break old DTS records that still point to locally stored files.

Implement read compatibility using this order:

1. Look for the relative path on the NAS disk.
2. If it is not present, use the project's existing legacy local-file lookup.
3. New uploads must always go to the NAS.

This allows a gradual migration of old documents later without breaking existing DTS records.

Do not copy/migrate existing files in this task unless there is already an explicit migration mechanism in the project.

---

## 8. NAS Availability / Upload Failure Handling

Before or during uploads, Laravel should fail cleanly if the NAS is unavailable or not writable.

Wrap file writes with appropriate exception handling.

Example behavior:

```php
try {
    $storedPath = Storage::disk($disk)->putFileAs(
        $directory,
        $request->file('file'),
        $filename
    );

    if (! $storedPath) {
        throw new \RuntimeException('NAS file upload failed.');
    }
} catch (\Throwable $e) {
    \Log::error('DTS NAS upload failed', [
        'message' => $e->getMessage(),
        'user_id' => auth()->id(),
    ]);

    return back()
        ->withInput()
        ->withErrors([
            'file' => 'The document could not be uploaded. Please try again or contact the system administrator.',
        ]);
}
```

Do not silently write the file to local storage as a fallback.

---

## 9. Add an Application-Side NAS Health Check

Add a small Artisan command or reusable service method that verifies Laravel can access the configured disk.

Example command name:

```text
php artisan dts:nas-check
```

It should:

- show the configured NAS root
- verify the mount/directory exists
- verify Laravel can read it
- verify Laravel can write a temporary test file
- delete the temporary test file
- return non-zero exit code on failure

Example expected output:

```text
DTS NAS path: /mnt/synology/dts
Directory exists: OK
Read access: OK
Write access: OK
Temporary file cleanup: OK
DTS NAS storage is ready.
```

Do not display credentials or sensitive environment values.

---

## 10. Permissions Assumption

The application should assume the server administrator has already made the NFS mount writable by the PHP-FPM user.

The deployment test will include:

```bash
sudo -u www-data touch /mnt/synology/dts/laravel-test.txt
```

The Laravel code must not attempt to run `chmod`, `chown`, `mount`, or `sudo`.

---

## 11. Cache Consideration

After deployment, configuration may be cached.

Document that production deployment should run:

```bash
php artisan config:clear
php artisan config:cache
```

Do not depend on runtime `env()` calls in controllers/services because they can behave differently when config is cached.

---

## 12. Tests

Add or update tests where practical.

At minimum verify:

- new upload uses `dts_nas`
- database saves a relative path
- replacement deletes the previous NAS file when appropriate
- deletion removes the NAS file when appropriate
- retrieval finds NAS files
- legacy local files are still retrievable
- missing file returns the existing expected error/404 behavior
- upload failure does not create a successful database record
- authorization rules remain unchanged

Use `Storage::fake('dts_nas')` for automated tests where compatible with the existing Laravel 7 test suite.

---

## 13. Implementation Quality Requirements

- Keep changes focused on storage behavior.
- Avoid broad refactors unrelated to this task.
- Reuse existing services/helpers if the project already has a file-management abstraction.
- Do not rename database columns unless necessary.
- Do not save absolute NAS paths in the database.
- Do not expose `/mnt/synology/dts` directly in HTML.
- Do not expose NFS or Synology details to end users.
- Preserve existing MIME/type/size validation.
- Preserve existing authorization.
- Preserve existing filenames and directory conventions unless they are unsafe or incompatible.
- If multiple upload modules exist, centralize NAS storage behavior in a reusable service/helper when this reduces duplication without causing a major refactor.

---

## 14. Acceptance Criteria

The implementation is complete when all of the following are true:

1. A new DTS upload is physically created under:

```text
/mnt/synology/dts/
```

2. The same upload is **not** created in the old Laravel local/public upload directory.

3. The database stores only the relative file path.

4. Authorized users can still download/view the newly uploaded file.

5. Existing legacy/local DTS files remain retrievable.

6. File replacement/deletion correctly targets the NAS for NAS-managed files.

7. If the NAS is unavailable, the upload fails cleanly and no false successful record is created.

8. `php artisan dts:nas-check` confirms read/write access.

9. Existing DTS authorization and validation behavior still works.

10. Existing automated tests pass, plus any new storage tests added for this change.

---

## 15. Codex Workflow

Before editing:

1. Inspect `config/filesystems.php`.
2. Locate all upload/retrieve/delete code.
3. Identify the database columns used to store file paths.
4. Identify existing legacy directories and URL/download behavior.
5. Summarize the exact files you plan to modify.

Then implement the changes.

After implementation:

1. Run the project's existing test suite.
2. Run relevant targeted tests.
3. Run syntax/static checks already used by the project.
4. Provide a concise summary of changed files.
5. Call out any server-side permission requirement that still needs manual action.
6. Do not modify production data.
7. Do not migrate existing documents unless explicitly instructed.

---

## Deployment Verification

After the code is deployed, the server administrator should be able to run:

```bash
mount | grep /mnt/synology/dts
df -h /mnt/synology/dts
sudo -u www-data touch /mnt/synology/dts/laravel-test.txt
sudo -u www-data rm /mnt/synology/dts/laravel-test.txt
php artisan config:clear
php artisan config:cache
php artisan dts:nas-check
```

Then perform one real DTS upload and confirm it appears in the Synology `DTS` shared folder.

# Private upload storage

New uploads use the private disk selected by `DTS_STORAGE_DISK` (normally `dts_nas`) and store relative paths in the database. Existing files on the legacy local disk remain readable.

After configuring and mounting `/mnt/synology/dts` in production, refresh the cached configuration and verify application access:

```bash
php artisan config:clear
php artisan config:cache
php artisan dts:nas-check
```

The mounted directory must already be readable and writable by the PHP-FPM user. The application does not mount the share or change filesystem ownership or permissions.

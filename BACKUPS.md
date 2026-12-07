# Managed backups

The panel creates encrypted archives containing the configured web document root, private panel data, and the configured MySQL database's base-table definitions and rows. Views, stored procedures, events, and triggers are not currently exported. If no database is configured, the archive manifest records that no database dump was included. This does not create a VPS or operating-system image.

## Requirements and schedule

- PHP 8.1+ CLI with PDO MySQL, PharData/gzip, and OpenSSL support.
- Install Composer dependencies from the project directory with `composer install`. This installs phpseclib for SFTP uploads.
- In **Backups → Backup Settings**, select a daily UTC time and retention period. Defaults are 02:00 UTC and 14 days.
- Add the cron line shown in Backup Settings to the service account's crontab. The line sets `ADMIN_MANAGER_PRIVATE_DIR` so the CLI runner uses the same private data directory as the web app.
- The default source-size limit is 10 GiB. Adjust `backup.max_source_bytes` in `config/admin_config.json` if needed, and ensure the private filesystem has enough free space for temporary archive creation.

The scheduler runs at most once per UTC day after the configured time. A successful scheduled run is recorded in private backup state. Failed SFTP uploads leave the encrypted local copy in place and report a failure.

## SFTP

Configure the SFTP host, account, destination directory, authentication, and SSH host-key fingerprint in Backup Settings. Obtain and verify the fingerprint through a trusted channel (for example, the provider's console); do not trust an unverified network scan. Passwords, private keys, and key passphrases are encrypted in private application data. Uploads use the pinned host key and are finalized by remote rename. The remote account should be restricted to a dedicated backup directory.

Local archives are stored in the private application data directory with restrictive permissions. Retention cleanup applies to both local archives and this panel's matching remote archive names. Deleting a backup from the UI removes only its local copy.

## Recovery

Backups are authenticated-encrypted with the application's `secret.key`. Keep a secure offline copy of that key outside the VPS; the copy inside an encrypted archive cannot decrypt that same archive after the original VPS and key are lost.

To decrypt and validate a local archive, run as the same service account with the same `ADMIN_MANAGER_PRIVATE_DIR`:

```sh
php /path/to/ADMIN-Manager/backup_runner.php --decrypt BACKUP_ID --output /secure/recovery/backup.tar.gz
```

The restore process is deliberately not automatic: inspect and extract the archive to a separate recovery directory first, then restore site files and the `database/database.sql` dump using an administrator-approved procedure. The panel does not yet provide one-click restore or full-VPS image recovery.

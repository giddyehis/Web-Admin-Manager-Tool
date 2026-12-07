<<<<<<< HEAD
# Admin Manager

Admin Manager is a self-hosted PHP administration console for managing files, a configured MySQL database, email settings, application logs, a URL watch list, and encrypted backups from one web interface.

> **Project status:** This is an early-stage administration panel, not yet a cPanel replacement or a full VPS-management system. It does not configure domains, DNS, web servers, TLS certificates, firewalls, operating-system services, customer isolation, or whole-VPS images.

## Current features

- **File manager:** Browse and manage files under the web server's document root, search files, edit text files, change permissions, and work with ZIP archives.
- **Uploads:** Accept any file type into a private staging area. Deployment is a separate action, restricted to an explicitly configured managed root and protected against overwrites. Files are not automatically executed. Uploads are limited by application and PHP/web-server settings.
- **Database manager:** Configure a MySQL connection, browse tables and records, and use the guarded query editor.
- **Email tools:** Manage email account settings and SMTP configuration. Inbox operations require a configured IMAP server; SMTP sending and testing use PHPMailer.
- **Logs and watch list:** View application error/audit logs and maintain a list of HTTP(S) URLs. Threat-intelligence scanning is not integrated, so the watch list does not produce safety verdicts.
- **Backups:** Create authenticated-encrypted archives of the document root, private panel data, and configured MySQL base-table definitions and rows. Backups can be stored locally and uploaded to an SFTP destination with a pinned host-key fingerprint. Daily scheduling and retention are configurable. See [BACKUPS.md](./BACKUPS.md).

## Requirements

- PHP 8.1 or later.
- A web server configured to run PHP and serve this application over HTTPS.
- Composer dependencies: PHPMailer and phpseclib.
- PHP extensions:
  - `pdo_mysql` for database features and database backups.
  - OpenSSL for private secret storage and encrypted backups.
  - PharData/gzip support for backup archives.
  - IMAP for inbox features (optional).
  - ZIP support for ZIP file operations (optional).

## Installation

1. Place the application in a web-server-managed directory and configure the document root.
2. Install PHP dependencies from the project directory:

   ```sh
   composer install
   ```

3. Configure the PHP/web-server upload limits to accommodate the desired upload size. The application defaults to a 100 MiB per-upload limit and a 1 GiB private staging quota.
4. Ensure the PHP service account can write to the application's private data directory. By default, private data is created outside the document root. To select a persistent location, set `ADMIN_MANAGER_PRIVATE_DIR` to an absolute path outside the document root and make it writable by the PHP service account.
5. Open `index.php` over HTTPS and complete the initial setup to create the administrator account. Use a unique password; the configured minimum is 12 characters.
6. Configure database and email services from the panel as needed.
7. For scheduled backups, configure the destination and schedule in **Backups → Backup Settings**, then install the displayed cron line for the same service account and private data directory.

The web application should run as a dedicated, minimally privileged service account, not as `root`. Its filesystem operations are intentionally scoped to the managed document root; it does not provide arbitrary operating-system writes or shell access.

## Configuration and security notes

- Application defaults are in [config/admin_config.json](./config/admin_config.json).
- `ADMIN_MANAGER_PRIVATE_DIR` must be outside the document root. The same path must be available to the web process and the scheduled backup runner.
- The file manager stages arbitrary file types privately. Configure `file_manager.deployment_root` only if you intend to deploy staged files; deploying into a web-accessible directory can make a file executable or otherwise interpreted by the server.
- Backup archives are encrypted using the application's `secret.key`. Keep a secure offline copy of that key; without it, encrypted backups cannot be decrypted after losing the VPS.
- SFTP uploads require a verified host-key fingerprint. Obtain it through a trusted channel, rather than trusting an unverified network scan.
- Database backups currently include base tables and rows. Views, triggers, stored procedures, and events are not included. The panel has a CLI-assisted decrypt-and-validate flow, but no one-click restore workflow.
- Do not expose the panel to the public internet without HTTPS, firewall restrictions, secure PHP/web-server configuration, and an operational backup and recovery process.

## Backup recovery

The backup interface supports checksum/authentication verification. To decrypt and validate a local archive, run as the same service account with the same `ADMIN_MANAGER_PRIVATE_DIR`:

```sh
php /path/to/ADMIN-Manager/backup_runner.php --decrypt BACKUP_ID --output /secure/recovery/backup.tar.gz
```

Inspect and extract the archive to a separate recovery directory before restoring files or importing `database/database.sql`. The application does not automatically overwrite live site files or restore a database.
=======
# Advanced Admin Console

Advanced Admin Console is a lightweight, single‑PHP‑application control panel that gives you a “mini cPanel” style interface for managing a server. It bundles file management, MySQL database tools, basic email tooling and log analysis into one secure, password‑protected dashboard.

This project was built as a practical admin/operations tool and as a learning exercise in secure PHP, UI/UX, and systems tooling.

---

## Features

- **Secure admin login**
  - First‑run setup to create an admin account
  - Passwords hashed with `password_hash`
  - Session hardening (HTTP‑only cookies, same‑site, IP + user‑agent binding, session timeout)
  - CSRF protection on login/setup

- **File manager**
  - Browse directories rooted at the web root
  - View, create, rename and delete files/folders
  - Change permissions (chmod)
  - Upload files with size/type restrictions from config
  - Fast directory listing with JSON caching
  - Search for files by name
  - Create and extract `.zip` archives (with basic zip‑bomb protection)
  - Download files directly via the UI

- **Database console (MySQL)**
  - Store database credentials securely in JSON
  - Test DB connection from the UI
  - List tables with row counts and approximate size
  - View table structure (DESCRIBE)
  - Paginated table data view with optional search and ordering
  - Safe ad‑hoc SQL runner (restricted to `SELECT` and `SHOW` queries)
  - Delete individual records with confirmation and primary‑key detection

- **Email tools**
  - Manage “email account” definitions in JSON
  - Optional IMAP integration to list and read messages
  - SMTP configuration UI with encrypted password storage (AES‑256‑CBC over a local key)
  - Test SMTP connectivity
  - Send test emails (HTML or plain text) using PHPMailer with mail() fallback

- **Log & audit tooling**
  - Central audit log for admin actions (login, logout, file operations, DB operations, email actions, etc.)
  - Simple log utilities to delete or forward selected lines from log files via email
  - HTML log‑analysis report template for emailing structured summaries

- **Watchlist**
  - JSON‑backed URL watchlist
  - Add/remove URLs with a label and basic “status”
  - Simple simulated rescan to flag obvious phishing‑style URLs

- **Modern terminal‑style UI**
  - Dark theme with neon green “terminal” aesthetic
  - Responsive layout for desktop and mobile
  - Tabbed navigation for Files, Database, Email, Logs, Watchlist, etc.

---

## Tech stack

- **Language**: PHP (procedural + small OOP helpers)
- **Storage**: JSON config files for app, users, DB and email settings
- **Database support**: MySQL via PDO
- **Mail**: PHPMailer (optional, via Composer) + PHP `mail()` fallback
- **Frontend**: Plain HTML/CSS/JS + Font Awesome icons

---

## Project structure

- `index.php` – First‑run admin setup + login screen
- `admin.php` – Main admin dashboard UI (tabs, layout, JS)
- `ajax_handler.php` – JSON API endpoint used by the dashboard (files/DB/email/logs/watchlist actions)
- `includes/Config.php` – Central config loader (reads `config/admin_config.json`)
- `includes/Auth.php` – Authentication & session handling
- `includes/FileManager.php` – File operations and zip/untar utilities
- `includes/DatabaseManager.php` – MySQL config + PDO helpers
- `includes/EmailManager.php` – Email account, IMAP, SMTP and mailing tools
- `config/admin_config.json` – App configuration (security, file manager limits, UI options, tool labels)
- `data/watchlist.json` – URL watchlist storage

---

## Getting started

### Prerequisites

- PHP 8.0+ with:
  - `PDO` and `pdo_mysql`
  - `openssl`
  - `imap` (for real IMAP support, optional)
  - `zip` (for archive support, optional)
- Web server (Apache, Nginx, etc.)
- MySQL / MariaDB (for database console)
- Composer (optional, if you want PHPMailer via `vendor/autoload.php`)

### Installation

1. **Copy the files**  
   Place the contents of this repository in a folder accessible by your web server, for example:

   - `/var/www/admin-console` (Linux)
   - Or any virtual host document root

2. **Set permissions**  
   Ensure the web server user can write to:

   - `config/` (for JSON configs, DB and SMTP settings)
   - `data/` (for watchlist data)
   - `admin_audit.log` and `admin_error.log` (created automatically)

3. **Configure encryption key (for SMTP passwords)**  
   Create a `config/secret.key` file that contains a strong random string (at least 32 characters).  
   This is used to derive the AES‑256 key for encrypting SMTP passwords.

4. **Optional: install PHPMailer**

   ```bash
   composer require phpmailer/phpmailer
>>>>>>> 0e0f03969dc42d92e6f921bad117d12ce21c75b7

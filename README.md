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
>>>>>>

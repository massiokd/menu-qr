# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands
- Build local container: `docker build -t menu-qr .`
- Run local container: `docker run -p 8080:80 --env-file .env menu-qr` (requires `DB_*` and environment variables).
- Tests & Lint: No automated test/lint suite configured in the repository; verify impacted flows manually (login, CRUD menu, cache, public menu, uploads, payments).

## Architecture & High-Level Structure
- **Stack**: PHP 8.2 + Apache (`Dockerfile`), PostgreSQL via PDO (`config/db.php`), timezone `Africa/Algiers`. Vanilla JS/CSS/HTML + Font Awesome, Turbo, QRCodeJS.
- **Directories**:
  - Root: Public pages, authentication (`index.php`, `login.php`, `register.php`, `verify.php`, `menu.php`, `receipt.php`, `super_admin.php`, `ping.php`).
  - `admin/`: Back-office management (`accueil.php`, `admin.php`, `item_form.php`, `reorder.php`, `settings.php`, `stats.php`, `subscription.php`, PWA assets).
  - `actions/`: POST/GET endpoints (CRUD operations, settings, auth, Chargily payments, export, email/upload helpers).
  - `config/`: Core configuration (`db.php` including `security.php`, `cache.php`, `seller.php`, `invoice.php`).
  - `docs/reference/`: Production reference documentation (`database.md`, `schema.sql`, `infrastructure.md`).
- **Key Mechanics**:
  - Security: `config/db.php` automatically includes `config/security.php`. CSRF protection via `enforce_same_origin()`. Isolated sessions (`FENNEC_GERANT` and `FENNEC_ADMIN`).
  - Public Menu Cache: JSON file cache (`config/cache.php`, TTL 30 min) invalidated via `clearMenuCacheByRestaurant()` on mutations.
  - Image Uploads: Handled via `actions/upload_helper.php` with MIME validation (`finfo`), WebP re-encoding (800px), and local VPS storage (`STORAGE_MODE=local` => `/uploads/`).

# Installation & Deployment Guide

Kingdoms of Everrond is engineered for **zero-friction shared hosting deployment (FTP)** as well as local development and PostgreSQL migration.

---

## Requirements

| Component | Production (Shared Hosting) | Local Development / CI |
| :--- | :--- | :--- |
| PHP | **PHP 8.4+** (`pdo_mysql` or `pdo_pgsql`, `mbstring`, `fileinfo`, `json`, `curl`) | PHP 8.3+ / 8.4+ + Composer |
| Database | **MySQL 8.0+** (or **PostgreSQL 15+**) | SQLite 3 (`pdo_sqlite`) or MySQL/PostgreSQL |
| Web Server | Apache (`mod_rewrite` + `.htaccess`) or Nginx | PHP built-in server + Vite dev server |
| Frontend Build | **Not required on server** (upload pre-built `public/` files via FTP) | Node.js 20+ & npm |

---

## 1. Local Build Before FTP Upload

1. Clone the repository and build the TypeScript PWA frontend locally:
   ```bash
   cd frontend
   npm install
   npm run build
   ```
   This compiles the TypeScript app and outputs static PWA bundles directly into `public/` (`public/index.html`, `public/assets/*`, `public/manifest.webmanifest`, `public/sw.js`) without overwriting `public/api.php`.

2. Copy the configuration template and fill in your production database credentials:
   ```bash
   cp config/app.example.php config/app.php
   ```
   Edit `config/app.php`:
   - Set `database.driver` to `'mysql'` (or `'pgsql'`).
   - Set `database.host`, `database.port`, `database.database`, `database.username`, `database.password`.
   - Optional: configure `translation.provider` (`'libretranslate'` or `'deepl'`) and `translation.api_key` for on-demand message translation.
   - Optional: enable `mail.enabled = true` for 7+ day offline player reminders.

---

## 2. Database Setup

### Option A: MySQL 8+ (Primary)
Create a UTF-8 (`utf8mb4`) database, then import `database/schema.mysql.sql` via phpMyAdmin or CLI:
```bash
mysql -u everrond_user -p everrond < database/schema.mysql.sql
```

### Option B: PostgreSQL 15+ (Migration-Ready)
All tables avoid `UNSIGNED` and `ENUM` types and use identical table/column names:
```bash
psql -U everrond_user -d everrond -f database/schema.pgsql.sql
```

---

## 3. Shared Hosting FTP Upload

Upload these directories/files to your hosting document root (no `vendor/` or `node_modules/` upload is required because `src/Autoloader.php` handles PSR-4 autoloading natively!):
- `.htaccess`
- `bin/`
- `config/app.php` & `config/game_rules.json`
- `database/`
- `locales/`
- `public/`
- `src/`

Ensure your domain (`everrond.com`) points to the repository root (where `.htaccess` routes `/api/*` to `public/api.php` and serves `public/index.html` for PWA routes), or point the web root directly to `public/` with appropriate rewrite rules.

---

## 4. Initialize the Persistent Hex World

Run the world bootstrapper **once** via SSH or a one-time cronjob:
```bash
php bin/init_world.php
```
This applies the schema if needed, generates the static **200x200 hex landmass** (sea North/South, movable massive mountain ranges West/East, winding rivers, forests, plains, hills, and rare ore veins), and seeds the starter multi-step quest.

---

## 5. Configure Shared Hosting Cronjobs

Add two lightweight pure-PHP cronjobs in your hosting control panel:

```cron
# Every 2 minutes: resolve arrived combat marches in exact arrival order & complete due research
*/2 * * * * /usr/bin/php /path/to/kingdom_of_everrond/bin/cron_world.php >/dev/null 2>&1

# Every 6 hours: recompute realm rankings & send optional 7-day offline reminders
0 */6 * * * /usr/bin/php /path/to/kingdom_of_everrond/bin/cron_rankings.php >/dev/null 2>&1
```

> **Note:** Even if a hosting plan restricts cron frequency, `OpportunisticScheduler` automatically executes due marches and periodic rankings whenever players call API endpoints (configurable via `app.opportunistic_cron_enabled`).

---

## 6. Local Development Quickstart (Zero-Install SQLite Mode)

```bash
cp config/app.example.php config/app.php
# Edit config/app.php -> set 'driver' => 'sqlite'
php bin/init_world.php 20261226 60 60

# Start PHP built-in API server
php -S 127.0.0.1:8080 -t public public/api.php

# In another terminal, start Vite dev server (proxies /api to 127.0.0.1:8080)
cd frontend && npm run dev
```

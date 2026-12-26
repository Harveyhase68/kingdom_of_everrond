# Kingdoms of Everrond

**Domain:** `everrond.com`  
**Type:** Persistent Casual Medieval Strategy & Economy Browser Game (PWA)

Kingdoms of Everrond is a long-running, server-authoritative medieval realm-building browser game built for multi-year play without daily login pressure and without pay-to-win advantages.

> *"The goal is not to win as fast as possible. The goal is to build a kingdom that endures."*

---

## Core Architecture

- **Backend:** Pure **PHP 8.4+** REST API (`public/api.php`) with **zero runtime dependencies** (no Laravel/Symfony) — designed for effortless FTP upload to standard shared hosting.
- **Background Jobs:** Pure PHP CLI cronjobs (`bin/cron_world.php`, `bin/cron_rankings.php`) plus built-in **opportunistic request-triggered scheduling** for shared hosting.
- **Frontend:** Strict **TypeScript + Vanilla CSS** built locally with Vite into static **PWA** assets (`public/index.html`, `public/manifest.webmanifest`, `public/sw.js`) featuring an interactive **Pan & Zoom Hex World Map**.
- **Database:** Portable **UTF-8 (`utf8mb4`)** SQL schema supporting **MySQL 8+**, **PostgreSQL 15+**, and **SQLite 3** (for local tests and simulations):
  - Strictly **no `UNSIGNED`** columns and **no MySQL `ENUM`** types for painless MySQL -> PostgreSQL migration.
  - Strictly lowercase English `snake_case` table names with consistent abbreviated table-name column prefixes (e.g., `user_profile.uspr_*`, `settlement.setl_*`, `map_tile.mpti_*`).
  - **All images & BLOBs** (avatars, faction crests, cosmetics) are stored directly inside the database `media_asset` table — no persistent file uploads on disk.
- **Declarative Balancing:** All resources, production chains, buildings, troops, defenses, weather, seasons, research, and megaprojects live in `config/game_rules.json`.

---

## Project Structure

```text
├── config/
│   ├── app.example.php         # Runtime DB, token, translation, mail & media settings
│   └── game_rules.json         # Declarative balancing & game-mechanics catalog
├── database/
│   ├── schema.mysql.sql        # MySQL 8+ portable schema (UTF-8mb4, no UNSIGNED)
│   ├── schema.pgsql.sql        # PostgreSQL 15+ equivalent schema
│   └── schema.sqlite.sql       # SQLite 3 schema for PHPUnit & balance simulator
├── public/
│   ├── api.php                 # REST API front controller
│   ├── index.html              # Built PWA entry point
│   ├── manifest.webmanifest    # PWA manifest
│   └── sw.js                   # PWA service worker
├── bin/
│   ├── init_world.php          # Schema migrator + static 200x200 hex world generator
│   ├── cron_world.php          # Arrival-ordered combat & research scheduler
│   ├── cron_rankings.php       # Periodic leaderboard & 7-day offline email reminder job
│   └── balance_sim.php         # 100-200+ player multi-archetype balance simulator
├── src/                        # PSR-4 Everrond\ namespace (with zero-dependency Autoloader)
├── locales/                    # Extensible JSON language packs (en.json, de.json, ...)
├── frontend/                   # TypeScript + Vite source (builds static assets into public/)
└── tests/                      # PHPUnit automated test suite
```

---

## Documentation Index

- **[INSTALL.md](INSTALL.md)** — Shared hosting (FTP), MySQL/PostgreSQL setup, cronjob configuration, local development, and frontend build steps.
- **[HOWTO.md](HOWTO.md)** — Player gameplay guide, faction governance, GM event/quest administration, and running the multi-player balance simulator.
- **[FEATURES.md](FEATURES.md)** — Complete specification of implemented game mechanics, economy tiers, water system, hex map rules, combat protections, and database conventions.

---

## Quality & Testing Commands

```bash
# PHP syntax lint across all source files
composer lint

# PHPStan static analysis (Level 8, targeting PHP 8.4)
composer phpstan

# PER-CS 2.0 / PSR-12 coding standard check
composer cs:check

# Automated PHPUnit test suite
composer test

# Run 100-player, 21-day balance simulation
php bin/balance_sim.php --players=100 --days=21 --map-size=60

# TypeScript strict typecheck + static PWA production build
cd frontend && npm run build
```

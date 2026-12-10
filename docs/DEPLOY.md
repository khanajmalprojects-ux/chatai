# Deploying chataiopensource to Hostinger shared hosting

This deployment is built for Hostinger shared hosting (Apache + PHP 8.1+, `pdo_sqlite`).
No root, daemon, Composer, Node, or cron is required to run; a cron is only recommended
for post-deploy migrations and the background Bradley-Terry refresh.

## Before you start

- **Rotate the admin password** — `CHATAIOPS_ADMIN_PASSWORD` in `.env` is no longer the
  default `change-me`; it now holds a generated value (see your handoff notes). If you
  deploy from a fresh copy, set it to a strong random value **before** uploading:
  `openssl rand -base64 24`.
- **Set the real origin** — `CHATAIOPS_SITE_URL` in `.env` must be your live
  `https://<domain>`. This is sent to LLM providers as the `HTTP-Referer` header.
- **Update the sitemap/robots domain** — `sitemap.xml` and `robots.txt` reference the
  `chataiopensource.com` branding domain. Replace it on every `<loc>` (sitemap) and in
  the `Sitemap:` line (robots) with your real domain.
- **Never commit `.env`** — it is `.gitignore`d and denied by `.htaccess`.
- **Back up credentials out-of-band** — keep a copy of `.env` (all provider keys) in a
  password manager or a machine you control. Never store it inside the web root.

## Build the database locally (not on the host)

The app ships migrations that build the schema, but shared plans often have no SSH.
Build `database.db` locally, then upload it:

```bash
# from the project root (local machine)
sqlite3 database.db < schema.sql
php migrate.php
php migrate.php --status   # confirm every migration is applied
```

Prepare the uploaded database for a production launch — truncate the live/transient tables
(keep the reference/config tables), then VACUUM:

```bash
sqlite3 database.db <<'SQL'
DELETE FROM votes;
DELETE FROM battle_turns;
DELETE FROM conversations;
DELETE FROM vote_feedback;
DELETE FROM battle_media;
DELETE FROM citations;
DELETE FROM agent_steps;
DELETE FROM provider_health;
VACUUM;
SQL
```

Keep: `models`, `arenas`, `categories`, `style_presets`, `schema_migrations`, `meta`,
`agents`, and `vote_reasons` (all are seed/reference data).

A ready-to-upload staging `database.db` (content truncated, config/reference kept) is
built at `C:\My Files\deploy\database.db` (outside the web root) for this deployment.

Upload a **clean** database: no `-wal` / `-shm` sidecars (run a WAL checkpoint or use the
`delete` journal before upload — see below).

## Upload set (SFTP to `public_html`)

Upload the project contents. FTP clients hide dotfiles, so **show hidden files** and
ensure these are uploaded:

- All `*.php` (root + `api/` + `includes/` + `tools/` + `migrations/` + `tests/`)
- `assets/` (CSS/JS/SVG)
- Dotfiles: `.env`, `.htaccess`, `uploads/.htaccess`, `includes/.htaccess`,
  `migrations/.htaccess`, `tools/.htaccess`, `tests/.htaccess`
- `404.html`, `robots.txt`, `sitemap.xml`
- `database.db` (built above)
- `uploads/` **must exist and be writable by PHP** (vision/image battles upload here)

`docs/`, `README.md`, `HANDOFF.md`, `.env.example` and the `database.db.bak-*` / `.env.bak-*`
backups are **not** required on the server — leave them off (the backups are secret copies).

## Verify on the host

1. **PHP version/extensions** — PHP 8.1+ with `pdo_sqlite`, `curl`, `mbstring`, `json`,
   `openssl`. Without `pdo_sqlite` the app falls back to shelling out to a `sqlite3`
   binary that shared hosts do not install — so `pdo_sqlite` is effectively mandatory.
2. **AllowOverride** — the root `.htaccess` uses `Require`/`<FilesMatch>`/`<IfModule>`/
   `ErrorDocument`. Confirm `AllowOverride All` is in the vhost; if not, copy the deny
   rules into the vhost config.
3. **Probe the denials** — request `/.env` and `/database.db`; both must return 403/404,
   never 200.
4. **Security headers** — `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`,
   `X-Frame-Options` are all set by `.htaccess`; confirm they appear in responses.
5. **Limits** — raise `memory_limit` (leaderboard bootstrap + Bradley-Terry fit) and
   `max_execution_time` to at least 120s (battle cURL fan-out). If the plan caps
   `max_execution_time` at 30s, lower `CHATAIOPS_LLM_TIMEOUT` in `.env` (~20–25s) so a
   slow provider fails into the fallback rather than killing the PHP worker.
6. **ModSecurity** — its SQL-injection rules can 403 `api/chat.php` when a Code-arena
   prompt contains SQL. If code battles fail while text battles work, exclude the domain
   (or that path) rather than debugging the app.
7. **Journal mode** — if the host filesystem is NFS-backed, WAL sidecars
   (`database.db-wal`/`-shm`) can lock or vanish mid-request. Set
   `CHATAIOPS_DB_JOURNAL=delete` in `.env` in that case.

## Cron (recommended)

Add a scheduled cron on Hostinger:

```
php /path/to/public_html/migrate.php
```

`php migrate.php` is idempotent and safe to re-run, so `` it after each deploy (or nightly)
keeps the schema current. If you enable the background Bradley-Terry refresh
(`tools/bt_refresh.php`), add that as a separate cron job too.

## Smoke test after cutover

- `GET /` → 200; a text battle submits and returns two columns.
- Vote → reveal → feedback works; the leaderboard updates.
- `POST /api/admin.php` login works with the new password.
- `/.env` and `/database.db` return 403.
- Both Monetag ad tags are present: the nap5k tag on every page, and the 5gvci tag on the
  reference pages (about/blog/faq/datasets/how-it-works/leaderboard/search/privacy/terms/model),
  absent from battle/admin pages.

## Rollback

Keep a pre-truncate local copy of `database.db` (**outside** the web root) so you can
restore production data if a launch goes wrong.

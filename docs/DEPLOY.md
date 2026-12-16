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

- All `*.php` (root + `api/` + `includes/` + `tools/` + `migrations/`)
- `assets/` (CSS/JS/SVG)
- Dotfiles: `.env`, `.htaccess`, `uploads/.htaccess`, `includes/.htaccess`,
  `migrations/.htaccess`, `tools/.htaccess`
- `404.html`, `robots.txt`, `sitemap.xml`
- `database.db` (built above)
- `uploads/` **must exist and be writable by PHP** (vision/image battles upload here)

`includes/`, `migrations/` and `tools/` are uploaded because the app and the
cron jobs need them at runtime: `migrate.php` reads the SQL files in
`migrations/`, and the cron runs `tools/bt_refresh.php` and
`tools/api_key_reset.php` from the web root. They are **not** web-reachable —
the root `.htaccess` rewrites those directories to 404 and each has its own
`Require all denied`. Uploading them is required; serving them is not.

### Upload allowlist — what must NOT go to the server

These are development-only. Uploading them is not harmless: `tests/` and `docs/` contain
the suite and the deploy notes, and `.claude/` contains agent configuration that has no
business in a public web root.

| Path | Why it must stay off the server |
|---|---|
| `.claude/` | Agent config, skills, local settings. Not needed at runtime; may contain local-only paths. |
| `tests/` | The regression suite. `tests/run.php` is CLI-only, but the directory has no reason to be web-reachable. |
| `docs/` | Deploy notes, launch copy, internal docs. Contains no secrets, but it is not part of the site. |
| `README.md`, `HANDOFF.md`, `.env.example` | Not required at runtime. `.env.example` is a template, not a config. |
| `database.db.bak-*`, `.env.bak-*` | Secret copies of the database and the credentials. Never upload these. |
| `live_models.json` | Local scratch from a model sync. Regenerated, not shipped. |
| `frontend/` | The archived Next.js copy. It is a different deployment target and is not served by this app. |
| `.git/`, `.vscode/`, `.hallmark/`, `.hostinger/`, `.superpowers/`, `.freebuff/` | Local tooling and agent state. `.hallmark/salt` is a local secret; none of it is needed at runtime. |

The per-directory `.htaccess` deny rules (`includes/`, `migrations/`, `tools/`, `tests/`,
`storage/`) are a second line of defence, not a substitute for the allowlist. A file that
should not exist on the server should not be uploaded in the first place.

## Backup and rollback

**Take a backup before every deploy that touches the schema or the code.** The database
is the only thing on the server that cannot be regenerated from the repository.

```bash
# On the host, before uploading anything:
cd ~/domains/chataiopensource.com/public_html
mkdir -p ~/backups
sqlite3 database.db ".backup ~/backups/database-$(date +%Y%m%d-%H%M%S).db"
```

`sqlite3 .backup` is the correct way to copy a live SQLite database — it is consistent
even while the site is serving traffic. A plain `cp database.db` can capture a torn file
if a write lands mid-copy. Use `cp` only as a fallback, and only after a WAL checkpoint.

Verify the backup is real before you rely on it:

```bash
sqlite3 ~/backups/database-<timestamp>.db "SELECT COUNT(*) FROM votes;"
sqlite3 ~/backups/database-<timestamp>.db "PRAGMA integrity_check;"   # must say: ok
```

**Rollback.** Two independent things can need rolling back, and they are not the same
operation:

1. **Code rollback** — re-upload the previous release's files. The database is untouched.
2. **Database rollback** — restore the backup over `database.db`:

   ```bash
   cd ~/domains/chataiopensource.com/public_html
   cp ~/backups/database-<timestamp>.db database.db
   rm -f database.db-wal database.db-shm
   ```

   Removing the `-wal`/`-shm` sidecars matters. A stale WAL against a restored database
   file will replay old transactions over the restored copy and silently corrupt it.

Migrations are additive and idempotent, so a code rollback does **not** require a
database rollback. `php migrate.php` re-running applies 0 migrations; `php migrate.php
--reset` clears the applied-ledger and re-applies everything, and is safe because every
migration is written to be re-runnable. It does not drop data.

Keep at least the last three backups. Keep them **outside** the web root.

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

## Post-upload exposure checks

Run these **after** uploading, before you touch any live credential. Every one of them
must return 403 or 404. A 200 on any of these is a stop-the-line failure: it means a
secret, a source file, or the database is publicly readable.

```bash
for u in \
  "https://chataiopensource.com/.env" \
  "https://chataiopensource.com/database.db" \
  "https://chataiopensource.com/migrate.php" \
  "https://chataiopensource.com/includes/db.php" \
  "https://chataiopensource.com/includes/cost_guard.php" \
  "https://chataiopensource.com/includes/api_keys.php" \
  "https://chataiopensource.com/migrations/20261216_api_keys.sql" \
  "https://chataiopensource.com/migrations/20261216_usage_cost.sql" \
  "https://chataiopensource.com/migrations/20261217_deactivate_removed_models.sql" \
  "https://chataiopensource.com/tests/run.php" \
  "https://chataiopensource.com/tools/bt_refresh.php" ; do
  printf "%-70s %s\n" "$u" "$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$u")"
done
```

| Target | Expected | Why it matters |
|---|---|---|
| `/.env` | 403/404 | Every provider key, the admin password, the Razorpay secret. |
| `/database.db` | 403/404 | The whole database: votes, conversations, supporter emails, delete tokens. |
| `/migrate.php` | 403 | CLI-only tool. It is guarded by `PHP_SAPI !== 'cli'`, but the 403 must hold. |
| `/includes/*.php` | 403/404 | Source code. `includes/` has its own `.htaccess` plus a root rewrite to 404. |
| `/migrations/*.sql` | 403/404 | Schema and migration SQL. `.sql` is denied by the root `<FilesMatch>`. |
| `/tests/run.php` | 403/404 | The regression suite. Must not be web-reachable. |
| `/tools/*.php` | 403/404 | Background scripts. |

Also confirm the response body is empty for anything that returns 403 — a 403 that still
echoes the file's contents is not a denial. And confirm the security headers from
`.htaccess` are present on a normal page.

## Test-mode end-to-end run (before live keys)

**Do this with Razorpay TEST keys and the TEST webhook secret.** Never point the live
site at live keys until a full test-mode pass has succeeded. The code has no
test/live branching — test mode is entirely a matter of which keys are in `.env` — so
this is a `.env` swap, not a code change.

1. **Put the test credentials in `.env`** on the server:

   ```
   RAZORPAY_KEY_ID=rzp_test_...
   RAZORPAY_KEY_SECRET=...
   RAZORPAY_WEBHOOK_SECRET=<the TEST secret from the Razorpay dashboard>
   ```

   The webhook secret is a *separate* secret from the API key secret. It comes from
   Razorpay → Settings → Webhooks. `api/donation_webhook.php` returns **503** while it
   is unset, so a missing webhook secret shows up as a hard failure rather than a
   silent one.

2. **Create a test order** through the real UI (`/support.php` → donate), and confirm
   the Razorpay checkout opens in test mode and the order is recorded:

   ```bash
   sqlite3 database.db "SELECT order_id, amount_paise, purpose FROM payment_orders ORDER BY id DESC LIMIT 5;"
   ```

3. **Pay it** with a Razorpay test card. No real money moves.

4. **Confirm the webhook fired** and the supporter row was created:

   ```bash
   sqlite3 database.db "SELECT id, email, amount_paise, refunded FROM supporters ORDER BY id DESC LIMIT 5;"
   sqlite3 database.db "SELECT order_id, amount_paise FROM payment_orders ORDER BY id DESC LIMIT 5;"
   ```

   The supporter row must appear. A `payment_orders` row with no matching supporter row
   means the webhook was rejected — check the signature secret first, then the event
   type.

5. **Confirm the access code works** — the supporter's code should redeem and lift the
   free-chat limit.

6. **Confirm the delete link works** — the supporter self-service delete URL from the
   confirmation email should remove the row and report the supporter as refunded.

7. **Only then** swap in the live keys and the live webhook secret, and re-run step 2
   with a real payment.

If any step fails, fix it in test mode. Do not "just try it live" — a live key with a
broken webhook path means a real payment that records no supporter.

## Cron (recommended)

Add a scheduled cron on Hostinger:

```
php /path/to/public_html/migrate.php
```

`php migrate.php` is idempotent and safe to re-run, so `` it after each deploy (or nightly)
keeps the schema current. If you enable the background Bradley-Terry refresh
(`tools/bt_refresh.php`), add that as a separate cron job too.

The per-key daily spend quota is reset by its own cron, on the same nightly cadence
as `tools/bt_refresh.php` (e.g. at 00:05 UTC):

```
php /path/to/public_html/tools/api_key_reset.php
```

## Smoke test after cutover

- `GET /` → 200; a text battle submits and returns two columns.
- Vote → reveal → feedback works; the leaderboard updates.
- `POST /api/admin.php` login works with the new password.
- `/.env` and `/database.db` return 403.
- The 5gvci ad tag is present on the reference pages
  (about/blog/faq/datasets/how-it-works/leaderboard/search/privacy/terms/model) and
  absent from battle/admin pages.
- `GET /api/funding_stats.php` → 200 with `Cache-Control: public, max-age=30`.
- `GET /supporters.php` → 200.
- `php migrate.php --status` → 0 pending.

### Automated smoke test

`php tests/smoke.php` runs the whole set against a scratch database and a
throwaway `php -S` server, and asserts the status each endpoint is designed to
return — 200 for pages, 403 for the CLI-only `migrate.php`, 404 for
`router.php` and `tools/`, 405 for POST-only APIs, 400 where input validation
runs first. It also fails on any PHP diagnostic in a response body.

Run it locally before deploying, not on the host (`tests/` is not uploaded):

```bash
php tests/smoke.php     # expect: Checked 59 URLs, 0 failure(s)
```

A non-zero failure count means either a real regression or a changed
expectation — check the failing URL against the table above before changing
the test.

## Rollback

See **Backup and rollback** above. In short: code rollback is a re-upload of the previous
release; database rollback is restoring the pre-deploy backup over `database.db` and
removing the `-wal`/`-shm` sidecars. Migrations are additive, so a code rollback does not
need a database rollback.

Keep a pre-truncate local copy of `database.db` (**outside** the web root) so you can
restore production data if a launch goes wrong.

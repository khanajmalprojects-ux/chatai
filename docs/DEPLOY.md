# Deploying chataiopensource to Hostinger shared hosting

This deployment is built for Hostinger shared hosting (Apache + PHP 8.1+,
`pdo_sqlite`). No root, daemon, Composer, or Node is required to run; a cron is
only recommended for post-deploy migrations and the background Bradley-Terry
refresh.

## Which path is this?

This document covers two **different** operations. Read only the section that
matches what you are doing — mixing the steps from one path into the other is
the main way a live site gets damaged:

| Situation | Section | The database | The credentials |
|---|---|---|---|
| First launch of a new host, nothing on the server yet | **First install** | upload a freshly built `database.db` | upload a freshly created `.env` |
| Deploying a new release onto a host that already serves the site | **Update a live site** | **never touch `database.db`** — migrate in place | **never touch `.env`** — diff against the template instead |

The two paths are not just "the same steps with fewer files". They have
different rules about what may leave the local machine at all:

- **First install** builds the server from the repository. The database is
  created locally, uploaded once, and the site's first data lands in it.
- **Update** ships code only. The live `database.db` holds real votes,
  conversations, supporter emails and delete tokens, and the live `.env`
  holds the real provider keys and the Razorpay secrets. An update must not
  upload either file, and must not overwrite the user-uploaded images in
  `uploads/`. Schema changes reach the live database by running
  `php migrate.php` on the host — migrations are idempotent and data-safe.

Run the automated smoke test locally before either path:

```bash
php tests/smoke.php     # expect: Checked 59 URLs, 0 failure(s)
```

---

# First install

For a host where the site has not been deployed yet. No `database.db`, no
`.env`, no `uploads/` on the server.

## Before you start

- **Set the real origin** — `CHATAIOPS_SITE_URL` in `.env` must be your live
  `https://<domain>`. This is sent to LLM providers as the `HTTP-Referer`
  header.
- **Update the sitemap/robots domain** — `sitemap.xml` and `robots.txt`
  reference the `chataiopensource.com` branding domain. Replace it on every
  `<loc>` (sitemap) and in the `Sitemap:` line (robots) with your real domain.
- **Never commit `.env`** — it is `.gitignore`d and denied by `.htaccess`.
- **Back up credentials out-of-band** — keep a copy of `.env` (all provider
  keys) in a password manager or a machine you control. Never store it inside
  the web root.

## Build the database locally (not on the host)

The app ships migrations that build the schema, but shared plans often have no
SSH. Build `database.db` locally, then upload it:

```bash
# from the project root (local machine)
sqlite3 database.db < schema.sql
php migrate.php
php migrate.php --status   # confirm every migration is applied
```

Prepare the uploaded database for a production launch — truncate the
live/transient tables (keep the reference/config tables), then VACUUM:

```bash
sqlite3 database.db <<'SQL'
DELETE FROM votes;
DELETE FROM battle_turns;
DELETE FROM conversations;
DELETE FROM vote_feedback;
DELETE FROM battle_media;
DELETE FROM citations;
DELETE FROM agent_steps;
VACUUM;
SQL
```

`provider_health` is deliberately absent from that list: it is not created by
`schema.sql` or by any migration — `includes/provider_health.php` creates it
lazily at runtime — so `DELETE FROM provider_health` fails on a freshly built
database. It is empty on a fresh build anyway, and the app recreates it on
first use.

Keep: `models`, `arenas`, `categories`, `style_presets`, `schema_migrations`,
`meta`, `agents`, and `vote_reasons` (all are seed/reference data).

A ready-to-upload staging `database.db` (content truncated, config/reference
kept) is built at `C:\My Files\deploy\database.db` (outside the web root) for
this deployment.

Upload a **clean** database: no `-wal` / `-shm` sidecars (run a WAL
checkpoint or use the `delete` journal before upload — see below).

## Create the .env locally

The first `.env` does not exist on the server yet, so create it here. Start
from `.env.example`, fill in the provider keys and the settings above, and
decide the journal mode for the host filesystem (if the host is NFS-backed,
set `CHATAIOPS_DB_JOURNAL=delete` so the WAL sidecars cannot vanish
mid-request). The `.env` you upload is the one that will live on the server,
so set `CHATAIOPS_SITE_URL` in it now.

## Upload set (SFTP to `public_html`)

Upload the project contents. FTP clients hide dotfiles, so **show hidden
files** and ensure these are uploaded:

- All `*.php` (root + `api/` + `includes/` + `tools/` + `migrations/`)
- `mcp.php` and `mcp-server/` (public `/mcp` route + MCP implementation;
  direct `/mcp-server/` access is blocked by `.htaccess`)
- `.well-known/mcp/server-card.json` (MCP server card; must be deployed)
- `schema.sql` (the host bootstrap runs `migrate.php`, which re-creates
  `database.db` from `schema.sql` if the uploaded copy is ever lost)
- `assets/` (CSS/JS/SVG)
- Dotfiles: `.env`, `.htaccess`, `uploads/.htaccess`, `includes/.htaccess`,
  `migrations/.htaccess`, `tools/.htaccess`
- `404.html`, `robots.txt`, `sitemap.xml`, `manifest.webmanifest`, `sw.js`
- `database.db` (built above)
- `uploads/` **must exist and be writable by PHP** (vision/image battles
  upload here)

`includes/`, `migrations/` and `tools/` are uploaded because the app and the
cron jobs need them at runtime: `migrate.php` reads the SQL files in
`migrations/`, and the cron runs `tools/bt_refresh.php` and
`tools/api_key_reset.php` from the web root. They are **not** web-reachable —
the root `.htaccess` rewrites those directories to 404 and each has its own
`Require all denied`. Uploading them is required; serving them is not.

### Upload allowlist — what must NOT go to the server

These are development-only. Uploading them is not harmless: `tests/` and
`docs/` contain the suite and the deploy notes, and `.claude/` contains agent
configuration that has no business in a public web root.

| Path | Why it must stay off the server |
|---|---|
| `.claude/` | Agent config, skills, local settings. Not needed at runtime; may contain local-only paths. |
| `tests/` | The regression suite. `tests/run.php` is CLI-only, but the directory has no reason to be web-reachable. |
| `docs/` | Deploy notes, launch copy, internal docs. Contains no secrets, but it is not part of the site. |
| `README.md`, `.env.example` | Not required at runtime. `.env.example` is a template, not a config. |
| `database.db.bak-*`, `.env.bak-*` | Secret copies of the database and the credentials. Never upload these. |
| `live_models.json` | Local scratch from a model sync. Regenerated, not shipped. |
| `.git/`, `.vscode/`, `.hallmark/`, `.hostinger/`, `.superpowers/`, `.freebuff/` | Local tooling and agent state. `.hallmark/salt` is a local secret; none of it is needed at runtime. |

The per-directory `.htaccess` deny rules (`includes/`, `migrations/`,
`tools/`, `tests/`, `storage/`) are a second line of defence, not a
substitute for the allowlist. A file that should not exist on the server
should not be uploaded in the first place.

## First-install checklist

1. Back up out-of-band: the local `database.db` you just built (before
   truncation) and the `.env` you just created. Keep both outside the web
   root.
2. Upload the upload set above.
3. On the host, create the directories `backups/` and `uploads/` if they are
   missing, and make sure `uploads/` is writable by PHP.
4. Run the **Verify on the host** and **Post-upload exposure checks**
   sections below.
5. Run the **Test-mode end-to-end run** before touching any live key.
6. Add the **Cron** jobs.
7. Run the **Smoke test after cutover**.

---

# Update a live site

For a host where the site already runs, with a live `database.db`, a live
`.env` and user images in `uploads/`. You are shipping a code release; the
server's state is not part of the release.

## Non-negotiables

These three files and this directory already hold production state. An
update must never upload, replace or delete any of them:

- `database.db` — the live votes, conversations, supporter emails and delete
  tokens. Overwriting it with the local copy wipes them.
- `.env` — the live provider keys and the Razorpay secrets. Overwriting it
  with the local template cuts every provider's key out from under the
  running site.
- the contents of `uploads/` — the images users have already uploaded, served
  as `uploads/<hash>.<ext>` by `api/upload.php`. Re-uploading the local
  directory over them replaces or removes files that live pages still
  reference.

Schema changes reach the live database through `php migrate.php` on the
host, not through an uploaded file. Migrations are idempotent and written to
be re-runnable without dropping data.

## 1. Prepare the release locally

```bash
bash tests/all.sh         # every suite: PHP, JS, and the harnesses
php tests/smoke.php       # expect: Checked 59 URLs, 0 failure(s)
```

Both must pass before the release touches the host. `tests/all.sh` runs the
server-side suite, the provider-failure suites and every JS suite (the JS
ones are skipped if node is not installed). `tests/smoke.php` runs against a
scratch database and a throwaway `php -S` server. Neither touches
`database.db`.

## 2. Diff the live .env against the template — do not upload it

The release may need new configuration (a new provider, a new feature flag).
Find out without touching the server's file:

```bash
# every key the template knows about
grep -oE '^[A-Z_0-9]+=' .env.example | tr -d '=' | sort > /tmp/keys-in-template

# every key the live .env has (pull it down read-only)
sftp -b - user@host <<'CMD'
get domains/chataiopensource.com/public_html/.env
CMD
grep -oE '^[A-Z_0-9]+=' .env | tr -d '=' | sort > /tmp/keys-in-live

comm -23 /tmp/keys-in-template /tmp/keys-in-live
```

The lines `comm` prints are keys the template knows about that the live
`.env` does not have. Sort them into two groups:

- **Keys that need a value.** Provider keys (`CHATAIOPS_*_API_KEY`,
  `CHATAIOPS_*_API_TOKEN`), `RAZORPAY_WEBHOOK_SECRET`, and any key the
  release notes call out. Add a value to the **live** `.env` on the server
  (edit it in place via SFTP or the host editor) and verify it reads back.
  A missing provider key makes that provider's models fail at request time
  with "No API key set for ..."; a missing `RAZORPAY_WEBHOOK_SECRET` makes
  `api/donation_webhook.php` return **503**.
- **Keys that are safe to leave absent.** Most of the rest have a built-in
  default in the code (`CHATAIOPS_DB_PATH` → `database.db`,
  `CHATAIOPS_DB_JOURNAL` → `wal`, `CHATAIOPS_MAX_UPLOAD_BYTES` → 8 MiB,
  `CHATAIOPS_CACHE_DIR` / `CHATAIOPS_RATE_DIR` → the system temp dir,
  `CHATAIOPS_BASE_URL` → a relative path). A missing key falls back to the
  code's default, not to the template's, so leaving it out is harmless
  unless the release needs a different value.

If the diff is empty, the live `.env` is complete — do nothing to it.

Never run `put .env` from the local tree: the local `.env` is a build
artifact, not the server's credentials.

## 3. Back up on the host, then upload code

```bash
cd ~/domains/chataiopensource.com/public_html
mkdir -p ~/backups
sqlite3 database.db ".backup ~/backups/database-$(date +%Y%m%d-%H%M%S).db"
sqlite3 ~/backups/database-<timestamp>.db "PRAGMA integrity_check;"   # must say: ok
```

`sqlite3 .backup` is the correct way to copy a live SQLite database — it is
consistent even while the site is serving traffic. Verify the backup is real
before relying on it.

Then upload **only** the release files, and nothing else:

- All `*.php` (root + `api/` + `includes/` + `tools/`)
- `assets/` (CSS/JS/SVG)
- New or changed files under `migrations/` (the `.sql` files, the matching
  `.php` runner halves, and `migrations/.htaccess`)
- `404.html`, `robots.txt`, `sitemap.xml` if they changed
- The per-directory `.htaccess` files if any changed: `.htaccess`,
  `uploads/.htaccess`, `includes/.htaccess`, `migrations/.htaccess`,
  `tools/.htaccess`

Explicitly **not** in the upload:

| Path | Why |
|---|---|
| `database.db` | Live data. The migration in step 4 changes it in place. |
| `.env` | Live credentials. Step 2 already diffed it; you add missing keys in place. |
| `uploads/` (any file in it) | User images referenced by live pages. |
| `backups/` | Host-local. Never part of a release. |
| `tests/`, `docs/`, `.claude/`, `live_models.json`, `.git/`, `.vscode/` | Development-only; see the first-install allowlist. |

## 4. Migrate on the host

The uploaded `migrations/` directory contains the new SQL. Run the runner —
it applies only what has not already run and records each in
`schema_migrations`:

```bash
php migrate.php
php migrate.php --status   # expect: 0 pending
```

If the host has no `migrations/` yet, or a new release adds one that is not
a plain `.sql` file, stop and check what the runner wants before continuing —
the release notes for that migration will say.

## 5. Refresh the background state

If the release changes the rating model or the per-key quotas, let the cron
jobs catch up. Otherwise this is a no-op and can be skipped:

```bash
php tools/bt_refresh.php
php tools/api_key_reset.php
```

## 6. Verify

Run the **Verify on the host**, **Post-upload exposure checks** and
**Smoke test after cutover** sections below. The exposure checks matter more
on an update than on a first install: the new files were written over a
live site, and a new `.sql` or `.php` that slipped past the `.htaccess`
rules is now publicly readable.

## 7. Rollback on failure

**Code rollback.** Re-upload the previous release's files (the same upload
list as step 3, with the previous release's content). The database is
untouched by this.

**Database rollback** — only if a migration itself broke the schema and you
cannot re-run or hotfix forward. Restore the pre-deploy backup over
`database.db`:

```bash
cd ~/domains/chataiopensource.com/public_html
cp ~/backups/database-<timestamp>.db database.db
rm -f database.db-wal database.db-shm
```

Removing the `-wal`/`-shm` sidecars matters: a stale WAL against a restored
database file replays old transactions over the restored copy and silently
corrupts it.

Migrations are additive and idempotent, so a code rollback does **not**
require a database rollback in the normal case. `php migrate.php` re-running
applies 0 migrations; `php migrate.php --reset` clears the applied-ledger and
re-applies everything, and is safe because every migration is written to be
re-runnable. It does not drop data.

Keep at least the last three backups. Keep them **outside** the web root.

---

# Both paths

Everything from here on applies to both the first install and an update.

## Verify on the host

1. **PHP version/extensions** — PHP 8.1+ with `pdo_sqlite`, `curl`,
   `mbstring`, `json`, `openssl`. Without `pdo_sqlite` the app falls back to
   shelling out to a `sqlite3` binary that shared hosts do not install — so
   `pdo_sqlite` is effectively mandatory.
2. **AllowOverride** — the root `.htaccess` uses `Require`/`<FilesMatch>`/
   `<IfModule>`/`ErrorDocument`. Confirm `AllowOverride All` is in the vhost;
   if not, copy the deny rules into the vhost config.
3. **Probe the denials** — request `/.env` and `/database.db`; both must
   return 403/404, never 200.
4. **Security headers** — `X-Content-Type-Options`, `Referrer-Policy`,
   `Permissions-Policy`, `X-Frame-Options` are set by `.htaccess`;
   `Strict-Transport-Security` is sent on HTTPS responses; PHP pages also
   send a nonce-based `Content-Security-Policy`. Confirm they appear in
   responses.
5. **Limits** — raise `memory_limit` (leaderboard bootstrap + Bradley-Terry
   fit) and `max_execution_time` to at least 120s (battle cURL fan-out). If
   the plan caps `max_execution_time` at 30s, lower
   `CHATAIOPS_LLM_TIMEOUT` in `.env` (~20–25s) so a slow provider fails into
   the fallback rather than killing the PHP worker.
6. **ModSecurity** — its SQL-injection rules can 403 `api/chat.php` when a
   Code-arena prompt contains SQL. If code battles fail while text battles
   work, exclude the domain (or that path) rather than debugging the app.
7. **Journal mode** — if the host filesystem is NFS-backed, WAL sidecars
   (`database.db-wal`/`-shm`) can lock or vanish mid-request. Set
   `CHATAIOPS_DB_JOURNAL=delete` in `.env` in that case.

## Post-upload exposure checks

Run these **after** uploading, before you touch any live credential. Every
one of them must return 403 or 404. A 200 on any of these is a stop-the-line
failure: it means a secret, a source file, or the database is publicly
readable.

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
  "https://chataiopensource.com/tools/bt_refresh.php" \
  "https://chataiopensource.com/scripts/deploy.conf" \
  "https://chataiopensource.com/backups/" \
  "https://chataiopensource.com/docs/DEPLOY.md" \
  "https://chataiopensource.com/.git/config" ; do
  printf "%-70s %s\n" "$u" "$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$u")"
done
```

| Target | Expected | Why it matters |
|---|---|---|
| `/.env` | 403/404 | Every provider key and the Razorpay secrets. |
| `/database.db` | 403/404 | The whole database: votes, conversations, supporter emails, delete tokens. |
| `/migrate.php` | 403 | CLI-only tool. It is guarded by `PHP_SAPI !== 'cli'`, but the 403 must hold. |
| `/includes/*.php` | 403/404 | Source code. `includes/` has its own `.htaccess` plus a root rewrite to 404. |
| `/migrations/*.sql` | 403/404 | Schema and migration SQL. `.sql` is denied by the root `<FilesMatch>`. |
| `/tests/run.php` | 403/404 | The regression suite. Must not be web-reachable. |
| `/tools/*.php` | 403/404 | Background scripts. |
| `/scripts/deploy.conf` | 403/404 | Real host/user deploy config. |
| `/backups/*` | 403/404 | Local database dumps and site archives. Keep this folder outside `public_html` too. |
| `/docs/*` | 403/404 | Internal docs. |

Also confirm the response body is empty for anything that returns 403 — a
403 that still echoes the file's contents is not a denial. And confirm the
security headers from `.htaccess` are present on a normal page.

On an **update**, add every new migration file this release shipped to the
loop above before you trust it. A new `.sql` that the host now has but that
no `.htaccess` rule matches is a public file.

## Test-mode end-to-end run (first install only, before live keys)

**Do this with Razorpay TEST keys and the TEST webhook secret.** Never point
the live site at live keys until a full test-mode pass has succeeded. The
code has no test/live branching — test mode is entirely a matter of which
keys are in `.env` — so this is a `.env` swap, not a code change.

An **update** ships to a host that is already past this step; skip it and go
straight to the smoke test after cutover.

1. **Put the test credentials in `.env`** on the server:

   ```
   RAZORPAY_KEY_ID=rzp_test_...
   RAZORPAY_KEY_SECRET=...
   RAZORPAY_WEBHOOK_SECRET=<the TEST secret from the Razorpay dashboard>
   ```

   The webhook secret is a *separate* secret from the API key secret. It
   comes from Razorpay → Settings → Webhooks. `api/donation_webhook.php`
   returns **503** while it is unset, so a missing webhook secret shows up
   as a hard failure rather than a silent one.

2. **Create a test order** through the real UI (`/support.php` → use the $1
   donation card for 30 days of unlimited AI, or donate), and confirm the
   Razorpay checkout opens in test mode and the order is recorded:

   ```bash
   sqlite3 database.db "SELECT order_id, amount_paise, purpose, plan_type FROM payment_orders ORDER BY id DESC LIMIT 5;"
   ```

   The $1 donation records `purpose='monthly'` with the server-set amount
   (`CHATAIOPS_MONTHLY_PRICE_PAISE`, default 8300 paise = ₹83). The checkout
   copy states it is a non-refundable thank-you gift, not a paid service.

3. **Pay it** with a Razorpay test card. No real money moves.

4. **Confirm the webhook fired** and the supporter row was created:

   ```bash
   sqlite3 database.db "SELECT id, email, amount_paise, refunded FROM supporters ORDER BY id DESC LIMIT 5;"
   sqlite3 database.db "SELECT order_id, amount_paise FROM payment_orders WHERE order_id='<order from step 2>' ORDER BY id DESC;"
   ```

   The supporter row must appear. A `payment_orders` row with no matching
   supporter row means the webhook was rejected — check the signature
   secret first, then the event type.

5. **Confirm the access code works** — the supporter's code should redeem and
   lift the free-chat limit. For a monthly order, confirm the pass is active at
   once, expires in 30 days, and works as the proxy key:

   ```bash
   sqlite3 database.db "SELECT code, plan_type, status, expires_at FROM access_codes ORDER BY id DESC LIMIT 3;"
   curl -s https://chataiopensource.com/api/proxy.php \
     -H "Authorization: Bearer <monthly code>"
   curl -s https://chataiopensource.com/v1/chat/completions \
     -H "Authorization: Bearer <monthly code>" \
     -H "Content-Type: application/json" \
     -d '{"model":"auto","messages":[{"role":"user","content":"Hello"}]}'
   ```

   `GET /api/proxy.php` must list the expiry and available models. A lifetime
   code or an expired 30-day code must be refused by the proxy (403).

6. **Confirm the delete link works** — the supporter self-service delete URL
   from the confirmation email should remove the row and report the
   supporter as refunded.

7. **Only then** swap in the live keys and the live webhook secret, and
   re-run step 2 with a real payment.

If any step fails, fix it in test mode. Do not "just try it live" — a live
key with a broken webhook path means a real payment that records no
supporter.

## Cron (recommended)

Add a scheduled cron on Hostinger:

```
php /path/to/public_html/migrate.php
```

`php migrate.php` is idempotent and safe to re-run, so run it after each
deploy (or nightly) to keep the schema current. If you enable the
background Bradley-Terry refresh (`tools/bt_refresh.php`), add that as a
separate cron job too.

The per-key daily spend quota is reset by its own cron, on the same nightly
cadence as `tools/bt_refresh.php` (e.g. at 00:05 UTC):

```
php /path/to/public_html/tools/api_key_reset.php
```

## Smoke test after cutover

- `GET /` → 200; a text battle submits and returns two columns.
- Vote → reveal → feedback works; the leaderboard updates.
- `/.env` and `/database.db` return 403.
- The 5gvci ad tag is present on the reference pages
  (about/blog/faq/datasets/how-it-works/leaderboard/search/privacy/terms/
  model) and absent from battle/admin pages.
- `GET /api/funding_stats.php` → 200 with `Cache-Control: public,
  max-age=30`.
- `GET /supporters.php` → 200.
- `POST /v1/chat/completions` with no bearer key → 401 JSON.
- `GET /api/proxy.php` with an active 30-day access code → 200 with
  `active: true`, `expires_at`, and `models`.
- Apache forwards the `Authorization` header to PHP. The root `.htaccess`
  includes the `RewriteCond %{HTTP:Authorization}` rule for `/v1/chat/completions`;
  if every proxy request returns 401 while the pass is valid, check that
  `AllowOverride` is enabled and the rule is active.
- `php migrate.php --status` → 0 pending.

### Automated smoke test

`php tests/smoke.php` runs the whole set against a scratch database and a
throwaway `php -S` server, and asserts the status each endpoint is designed
to return — 200 for pages, 403 for the CLI-only `migrate.php`, 404 for
`router.php` and `tools/`, 405 for POST-only APIs, 400 where input
validation runs first. It also fails on any PHP diagnostic in a response
body.

Run it locally before deploying, not on the host (`tests/` is not uploaded):

```bash
php tests/smoke.php     # expect: Checked 59 URLs, 0 failure(s)
```

A non-zero failure count means either a real regression or a changed
expectation — check the failing URL against the table above before changing
the test.

## Rollback

See the rollback section of your path. In short:

- **First install** — there is no previous release to roll back to. Roll
  back the database by restoring the pre-truncate local copy of
  `database.db` (**outside** the web root) and removing the `-wal`/`-shm`
  sidecars.
- **Update** — code rollback is a re-upload of the previous release's files;
  database rollback is restoring the pre-deploy backup over `database.db`
  and removing the `-wal`/`-shm` sidecars. Migrations are additive, so a
  code rollback does not need a database rollback in the normal case.

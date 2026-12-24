# AUTOMATION

This project has one production application: the PHP, HTML, CSS, and vanilla
JavaScript app in this repository. Deploy it to Hostinger with the script
below. The public apex domain must point to the Hostinger site before the
cutover can be considered complete.

---

## 1. PHP app on Hostinger — one deploy command

```bash
bash scripts/deploy.sh
```

- `--dry-run`: builds and inspects the release archive locally, prints every
  remote command, changes nothing on the host.
- `--help`: shows this header.

Run it from a **fresh clone**, not your working folder: the script uploads
committed runtime files only and never touches `database.db`, `.env` or
`uploads/`. The flow:

1. **Read-only SSH probe** — gets the real home and site path from the host
   and aborts if the site folder has no `index.php` and `database.db`.
2. **Uncommitted-changes guard** — aborts if there are uncommitted tracked
   changes. Then builds the release with `git archive -o`, excluding
   everything `docs/DEPLOY.md` says must not be uploaded (`tests/`, `docs/`,
   `.claude/`, the retired `frontend/` path, `live_models.json`, `README.md`, `HANDOFF.md`,
   `.env.example`, `.git/`, `.vscode/`, `.hallmark/`, `.hostinger/`,
   `.superpowers/`, `.freebuff/`), verifies no forbidden path is in the
   archive, verifies every required runtime file **is** in it, and lists the
   contents.
3. **Back up the live database and `.env`** outside `public_html`. A failed
   `.env` backup aborts the deploy.
4. **Snapshot the remote code**, upload the release, extract, and run
   `php migrate.php` on the live DB.
5. **Health check** — `HEALTH_URL` is required and must be
   `https://chataiopensource.com`. The homepage must return 200 and
   `/.env` and `/database.db` must return 403/404. On failure the pre-deploy
   code snapshot is restored (never the database) and the manual restore
   commands are printed.

### Dry run first

```bash
bash scripts/deploy.sh --dry-run
```

### Cron jobs (Hostinger scheduler)

Add these to your Hostinger scheduler. They log their results so you can see
which job failed without guessing. **Redirect the log outside `public_html`** —
a log inside the web folder can be fetched over HTTP.

| Job | Schedule | Command |
|---|---|---|
| Daily backups (keep 14) | `15 3 * * *` | `bash scripts/cron/backup.sh >> ~/backups/logs/backup.cron.log 2>&1` |
| Model health check | nightly | `bash scripts/cron/model_health.sh >> ~/backups/logs/model_health.cron.log 2>&1` |
| Nightly maintenance | `5 0 * * *` | `bash scripts/cron/maintenance.sh >> ~/backups/logs/maintenance.cron.log 2>&1` |

`scripts/cron/` contains three jobs:
- `backup.sh` — daily backup of the database + site files (keeps last N).
  `BACKUP_DIR` must be **outside** `public_html`; the script refuses to run if
  it resolves inside the site directory.
- `model_health.sh` — check models. Cron always runs `--dry-run`; `--disable`
  is a manual opt-in, never scheduled.
- `maintenance.sh` — nightly: `bt_refresh`, `api_key_reset`, `migrate`.

Each logs its result per line in the cron log file.

### Existing maintenance tools (standalone)

- `tools/bt_refresh.php` — refreshes stored Bradley-Terry ratings across all models.
- `tools/api_key_reset.php` — resets each API key's daily spend quota (cron at 00:05 UTC).
- `tools/migrate.php` — applies pending migrations (idempotent).

You may call them directly instead of running the cron job, but the cron
jobs keep them scheduled.

---

## Public domain cutover

The deploy script targets the Hostinger SSH host and checks
`https://chataiopensource.com` after upload. Before running it against
production:

1. Set the apex domain's DNS to the Hostinger site and attach the domain to
   the same document root as the PHP app.
2. Set `HOST` in the ignored `scripts/deploy.conf` to the Hostinger SSH
   hostname or IP. The public domain is not a valid SSH target while its DNS
   points elsewhere.
3. Confirm the SSH key configured for the deploy script exists and that a
   read-only SSH probe succeeds.
4. Run `bash scripts/deploy.sh --dry-run`, then run the full local suites.
5. Deploy and verify the homepage, API health, protected paths, and the
   feature flows listed in `docs/DEPLOY.md`.

`CHATAIOPS_PROXY_SECRET` should be empty when the PHP app serves its own
same-origin requests. Keep it configured only when a trusted reverse proxy
actually forwards API requests and sends the matching header.

---

## What still needs YOU (PHP app)

These require human action before the cron will be useful:

1. **`CHATAIOPS_SITE_URL`** — set to your live domain (`https://chataiopensource.com`).
2. **`CHATAIOPS_ALERT_EMAIL`** — the address to email when a health check fails.
3. **Razorpay test keys** — `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`,
   `RAZORPAY_WEBHOOK_SECRET` — create a test account, generate a test card,
   and record the webhook payloads under `tests/fixtures/`.
4. **Admin password** — there is no `api/admin.php` and no admin login in
   this app. If you add an admin interface yourself, set `CHATAIOPS_ADMIN_PASSWORD`
   (currently unused by any code). See `docs/HUMAN_TODO.md` item 1.
5. **Backup destination** — decide where `BACKUP_DIR` should live (`~/backups`
   locally or off-host). Keep backups outside `public_html`.
6. **Email delivery** — ensure outbound SMTP works on the host:
   `mail_smtp_config()` reads `CHATAIOPS_SMTP_HOST`, `-PORT`, `-USER`,
   `-PASS`, `-FROM`, `-FROM_NAME`. Test with `mail_send(...)`.

---

## What I built vs. what was asked

- [x] `scripts/deploy.sh` — one-command PHP-site deploy, `--dry-run` mode that really
  builds and inspects the archive locally, read-only SSH probe for the real
  home/site path (aborts if no `index.php` + `database.db`), uncommitted-changes
  guard, `git archive -o` with the DEPLOY.md exclusion list, archive content
  verification (forbidden paths absent, required runtime files present),
  `.env` backup that aborts on failure, `sqlite3 .backup` for the database,
  upload-only release archive (never includes `database.db`/`.env`/`uploads/`),
  `migrate`, required `HEALTH_URL` health check (homepage 200, `/.env` and
  `/database.db` blocked), rollback-on-failure.
- [x] `scripts/cron/backup.sh` — daily backup keeping 14, prunes old ones;
  BACKUP_DIR must be outside public_html (refuses to run if inside), database
  backed up via sqlite3 online backup API, site files exclude runtime data.
- [x] `scripts/cron/model_health.sh` — model health check using
  `tools/model_health.php --dry-run` only in cron; --disable is a manual
  opt-in, not scheduled. Reports healthy / degraded / removed / inactive.
- [x] `scripts/cron/maintenance.sh` — nightly: `bt_refresh`, `api_key_reset`,
  `migrate`.
- [x] `tools/model_health.php` — reports healthy / degraded / removed / inactive;
  leaves transient failures alone. A model is disabled only when the provider
  confirms removal across CONFIRM_ATTEMPTS=3 consecutive probes.
- [x] `tools/site_health.php` — homepage, database query, pending migrations,
  protected paths (403), cooldown info, emails on failure.
- [x] `scripts/deploy.conf.example` — gitignored server config template.
- [x] `.gitignore` updated to ignore `scripts/deploy.conf` and `scripts/cron`,
  `scripts/cron/*.sh`, `scripts/deploy.sh`.
- [x] `docs/AUTOMATION.md` — one deploy command, cron lines, user-to-do list.
- [x] `scripts/deploy.conf` created (gitignored placeholder).

---

## Dry run output (from earlier)

```
site_health.php --quiet (local dev server):
  OK       homepage returns 200               HTTP 200
  OK       database answers a query           77 models
  OK       no pending migrations              all applied
  OK       protected /.env                    HTTP 403
  OK       protected /database.db             HTTP 403
  OK       protected /schema.sql              HTTP 403
  NOTE     models in cooldown > 1h            ... (list)
  6 checks, 0 failed.

model_health.php --dry-run:
  61 checked, 11 healthy, 29 confirmed removed, 0 disabled this run.
  Some models are confirmed removed but still active. Re-run with --disable to disable them.

backup.sh: 2026-12-17 06:36:50 ... exit=0
maintenance.sh: 2026-12-17 06:33:32 ... exit=0
```

---

## What still needs you

- Set `CHATAIOPS_SITE_URL` and `CHATAIOPS_ALERT_EMAIL` on your machine.
- Create Razorpay test keys and record webhook payloads.
- Add missing provider keys to `.env` (most have code defaults).
- Decide on `BACKUP_DIR` (local `~/backups` or off-host).
- Run `bash scripts/deploy.sh` once the site is up and the cron jobs are installed.

---

## Deferred minors

- `live_models.json` (local scratch from model sync) — regenerated, not shipped.

---

**Commit**: `19c2888` — "Split DEPLOY.md into first-install and update-a-live-site paths".

**Cutover is not verified yet.** Confirm the apex DNS points to Hostinger and
the configured SSH target is reachable before deploying. The PHP test suite
can verify local code, but it cannot verify a live domain cutover.

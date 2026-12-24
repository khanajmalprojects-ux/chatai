# Automation and operations

This repository contains one production application: PHP rendered HTML with
vanilla JavaScript and CSS. Runtime operations are grouped into `scripts/cron/`
and CLI maintenance tools into `tools/`.

## Deploy

Start with a local release inspection:

```bash
bash scripts/deploy.sh --dry-run
```

A live update uses:

```bash
bash scripts/deploy.sh
```

Copy `scripts/deploy.conf.example` to the ignored `scripts/deploy.conf` and
set the SSH host, user, remote site path, backup directory, and health URL.
The script requires a clean tracked worktree. It builds a code-only archive,
backs up the live database and `.env` outside the web root, snapshots the
current code, uploads and extracts the release, runs migrations, and checks the
public site and protected paths. If the health check fails, it restores the
previous code snapshot; it never restores or overwrites the database.

Run `bash tests/all.sh` before a live deploy. See `docs/DEPLOY.md` for the
first-install and live-update procedures.

## Scheduled jobs

`docs/OPERATIONS.md` is the source for job schedules, commands, and log
locations. Keep cron logs outside `public_html`.

Scripts are under `scripts/cron/`:

- `backup.sh` — database and site backups with retention.
- `health_check.sh` — site and database health checks.
- `maintenance.sh` — migrations, API key quota reset, and rating refresh.
- `model_health.sh` — report provider model health; disabling models is an
  explicit manual action.
- `sync_models.sh` — update the model catalog.
- `build_cache.sh` — refresh leaderboard cache data.
- `build_sitemap.sh` — regenerate the sitemap.

## CLI tools

- `tools/site_health.php` — check the homepage, database, migrations, and
  protected paths.
- `tools/model_health.php` — inspect provider model health.
- `tools/backup_db.php` — create a database backup.
- `tools/bt_refresh.php` — refresh Bradley–Terry ratings.
- `tools/api_key_reset.php` — reset daily API key quotas.
- `migrate.php --status` — show pending schema migrations.

The tools operate on the configured application database. Keep backups outside
the public web root and verify a restore before relying on them.

## Host configuration

`CHATAIOPS_PROXY_SECRET` should be empty when the PHP app serves same-origin
requests. Set it only when a trusted reverse proxy forwards API requests and
sends the matching header. Set `CHATAIOPS_SITE_URL` and the alert email in the
host environment before enabling scheduled health checks.

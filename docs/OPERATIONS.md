# Operations Runbook

This document describes how to operate chataiopensource.com: scheduled jobs,
monitoring, backups, and recovery.

## Scheduled jobs (cron)

All cron jobs run from `scripts/cron/` and write to logs outside the web root.

| Job | Schedule | Script | Purpose |
|-----|----------|--------|---------|
| Health check | Every 30 min | `scripts/cron/health_check.sh` | Checks homepage, DB, migrations, blocked paths |
| Model health | Daily 04:30 UTC | `scripts/cron/model_health.sh` | Checks every live model; reports degraded/removed |
| Backup | Daily 03:15 UTC | `scripts/cron/backup.sh` | DB + site backup, keeps 14 |
| Maintenance | Daily 00:05 UTC | `scripts/cron/maintenance.sh` | BT refresh, API key reset, migrate |
| Sync models | Daily 02:00 UTC | `scripts/cron/sync_models.sh` | Fetches OpenRouter models into review queue |
| Build cache | Daily 02:15 UTC | `scripts/cron/build_cache.sh` | Precomputes leaderboard cache |
| Build sitemap | Daily 02:30 UTC | `scripts/cron/build_sitemap.sh` | Regenerates sitemap.xml |
| Ranking draft | Weekly Mon 03:00 UTC | `php tools/ranking_draft.php` | Writes Elo diff to docs/rankings/ |
| Benchmark run | Weekly Mon 04:00 UTC | `php tools/benchmark_run.php` | Runs benchmark prompts, writes report |

## Monitoring

- **Uptime monitor**: point an external monitor (UptimeRobot, Better Stack)
  at `https://chataiopensource.com/api/health.php` (no `?deep=1`). Alert on
  non-200.
- **Deep health**: `?deep=1` runs `PRAGMA quick_check` — use sparingly (slow,
  holds a read lock).
- **Cron logs**: `logs/*.cron.log` — check for FAIL lines.
- **Heartbeats**: each cron writes a heartbeat; `health_check.sh` monitors them.

## Backups

- `scripts/cron/backup.sh` backs up the DB (online backup API) and site files
  (tar, excluding runtime data) to `BACKUP_DIR` (default: sibling of
  `public_html`, outside the web root).
- Keeps the last 14 of each.
- **Restore drill**: monthly, restore a backup to a scratch DB and verify
  `api/health.php?deep=1` returns ok.

## Recovery

1. **DB corruption**: restore the most recent `database-*.db` from
   `BACKUP_DIR`, then run `php migrate.php --status` (expect 0 pending).
2. **Bad deploy**: restore the site tarball from `BACKUP_DIR`, then restore
   the DB backup.
3. **Migration failure**: `php migrate.php` is idempotent; re-run after fixing
   the underlying issue. The vote_integrity and models_review_queue migrations
   are safe to re-run.

## Environment variables

See `.env.example` for the full list. Key ones:

- `CHATAIOPS_SITE_URL` — canonical site URL
- `CHATAIOPS_PROXY_SECRET` — proxy gate for state-changing APIs
- `CHATAIOPS_MONTHLY_PRICE_PAISE` — $1 (₹83) unlimited-gift donation amount in paise (default 8300)
- `CHATAIOPS_MONTHLY_LABEL` — label on the support page donation card (default `Donate $1 — Unlimited AI`)
- `CHATAIOPS_PASS_DAYS` — access length in days for the $1 thank-you gift (default 30)
- `CHATAIOPS_PROXY_MODEL` — model used by the AI proxy for `auto`; blank picks the first ready text model
- `CHATAIOPS_VOTE_SALT` — salt for IP hashing in vote integrity
- `CHATAIOPS_VOTE_DAILY_CAP` — per-IP daily vote cap (default 50)
- `CHATAIOPS_VOTE_PAIR_THROTTLE_SECONDS` — repeat-pair throttle (default 86400)
- `CHATAIOPS_MCP_ORIGIN` — MCP origin allowlist (comma-separated)
- `CHATAIOPS_MCP_DAILY_CALLS` — MCP per-key daily call limit (default 1000)
- `CHATAIOPS_MCP_TIMEOUT_SECONDS` — MCP per-call timeout (default 30)

## Security

- Never commit `.env`, `database.db`, or provider keys.
- `mcp-server/` is blocked from direct HTTP access (404). The public `POST /mcp` endpoint is routed through root `mcp.php` (Apache/LiteSpeed) or `router.php` (local dev) to `mcp-server/index.php`.
- `includes/`, `migrations/`, `tools/`, `tests/`, `scripts/`, `backups/`,
  `docs/` must all return 403/404 over HTTP.
- Razorpay webhooks are HMAC-SHA256 verified; fail-closed if secret unset.

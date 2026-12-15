# Security Policy

## Reporting a vulnerability

Please report security issues privately rather than opening a public issue.

- **Email:** security@chataiopensource.com (falls back to privacy@chataiopensource.com)
- **Subject:** `[security] <short summary>`

Include reproduction steps, the affected endpoint or page, and the impact you
observed. We aim to acknowledge within 72 hours and to ship a fix or a
mitigation within 14 days for confirmed issues. Please do not test against
production data belonging to other visitors, and do not run automated
scanners against the live site without asking first.

This is a small open-source project run by volunteers. There is no paid
bug-bounty programme.

## Scope

In scope:

- Blind-integrity failures: anything that reveals a battle model's identity
  or response text to the client before a vote is recorded.
- Authentication or authorisation bypasses (admin panel, account endpoints).
- Server-side vote manipulation, Elo manipulation, or leaderboard forgery.
- Exposure of provider API keys, `.env` contents, or the SQLite database.
- Cross-site scripting, SQL injection, path traversal, or unsafe file upload.
- Sandbox escapes: writing outside the virtual file store, or reading
  another session's files.

Out of scope:

- Missing rate limits on public read-only pages.
- Third-party provider outages or model behaviour.
- Reports that require physical access to the server.

## Threat model

The app's core invariant is **blind integrity**: in Battle mode the identity
of the two models must not reach the browser until after the visitor votes.
Everything below exists to protect that, plus the operator's provider keys.

| Threat | Mitigation |
| --- | --- |
| Third-party script reads model responses | No third-party JavaScript on any page that renders a model response. The one remaining ad tag is consent-deferred, reference-pages only, and never on battle, admin, vote, or share pages. |
| API leaks provider configuration | Public endpoints whitelist their output columns. `api_endpoint`, `api_key_env_var`, and `api_model_id` are selected server-side only to compute readiness and are never serialised. |
| Unknown price treated as free | The free-tier gate is fail-closed: a `NULL` or missing price means "unknown" and the model is ineligible for server-funded access. Only an explicit `0` on both input and output qualifies as free. |
| Reveal without voting | Sandbox reveal is gated server-side on a persisted vote row. The browser cannot talk its way past it. |
| Vote stuffing / replay | One vote per battle and per sandbox session, enforced by a database uniqueness constraint, plus per-IP rate limits. |
| Cost exhaustion | Per-IP rate limits on chat, agent, and sandbox builds; a daily spend guard; a circuit breaker that cools down failing providers. |
| Database or `.env` download | `.htaccess` and `router.php` deny `*.db`, `*.sqlite*`, `.env`, `includes/`, `migrations/`, `tests/`, and `tools/`. `.gitignore` covers the same set plus `backups/`. |
| Sandbox path traversal | Agent-supplied paths are normalised and rejected on `..`, null bytes, control characters, and oversized segments. Files live in SQLite, never on the real filesystem. |

## Secrets handling

- Provider keys live only in `.env` (or injected environment variables).
  `.env` is git-ignored and was verified never to have been committed:
  `git log --all --diff-filter=A` shows no `.env`, database, or credential
  file in history, and a pattern sweep of `git log -p --all` found no
  provider key material.
- `.env.example` contains empty placeholders only.
- If you find a key in this repository's history, treat it as compromised
  and rotate it at the provider. Report it via the address above.

## Backups and recovery

- `php tools/backup_db.php` writes a verified, integrity-checked snapshot
  to `backups/` using SQLite's online backup API.
- `php tools/backup_db.php --restore=<file>` restores, taking a
  pre-restore snapshot first and clearing stale WAL sidecars.
- Backups must be copied off-host. A backup on the same disk as the
  database does not survive disk loss.
- `GET /api/health.php` reports database readability, journal mode, and
  integrity for uptime monitoring.

## Supported versions

Only the current `main` branch is supported. There are no backported
security releases for older commits; upgrade to `main`.

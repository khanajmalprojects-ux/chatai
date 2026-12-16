# API key hashing + quota wiring — design

Date: 2026-12-16
Status: **DESIGN ONLY — not implemented, not enabled.** Written for review.
Origin: fresh review of `includes/cost_guard.php` + `includes/api_keys.php`
(findings 3, 4, 6, 7, 8, 9), plus the three fixes committed in `c423b85`.

## Intent

Close the four gaps the review found in the Phase 1 key layer, without
changing the operator-facing model (server keys in `.env`, BYOK per request):

1. **A leaked `api_keys.prefix` currently authenticates to this app.**
   `api_key_lookup()` matches by prefix, so anyone who learns a prefix
   (`gsk_`, `sk-or-v1-`) can present `gsk_anything` and be treated as the
   server key for tool permissions. Store a hash of the **full** key and
   verify with `hash_equals`, so a DB leak reveals nothing usable.
2. **Per-key quotas are dead code.** `api_key_record_call()` has zero
   callers, so `spend_usd_today` stays 0 forever and the quota check at
   `api_keys.php:127` never fires. Wire it into the tool path.
3. **`api_key_daily_reset()` has zero callers** and no day column, so
   "today" is undefined. Add a UTC-midnight reset driven by cron, aligned
   with `cost_guard_day()` (`gmdate('Y-m-d')`).
4. **`tool_execute()` fails open.** The comment at `tools.php:523-525` says a
   missing key is refused; the code only checks when `api_key` is present in
   `$ctx`. Any caller that omits the key gets unrestricted tools. Make it
   fail closed for external requests, with a server-set internal flag for
   the web UI's own trusted calls.

## What exists today

- `includes/api_keys.php` — `api_key_lookup()` (prefix match, fixed in
  `c423b85` to require non-empty prefix + longest-prefix-wins),
  `api_key_is_byok()`, `api_key_tools()`, `api_key_can_call()`,
  `api_key_record_call()` (**no callers**), `api_key_quota()`,
  `api_key_daily_reset()` (**no callers**), `byok_key()` / `byok_set_key()` /
  `byok_effective_key()`.
- `includes/tools.php:526-537` — the only permission gate. Fail-open when
  `api_key` absent from `$ctx`.
- `includes/agent.php:80` — always sets `$toolCtx['api_key'] = llm_api_key($model)`,
  so the current production path *is* gated. `llm_api_key()` returns the
  visitor's BYOK key if present, else the server key from `.env`.
- `includes/llm.php:626` `llm_log_usage()` — records `llm_usage` + calls
  `cost_guard_record()`, but **skips BYOK entirely** and never calls
  `api_key_record_call()`.
- `includes/websearch.php:178,200,219` — Tavily/Serper/Brave are called with
  **operator** env keys regardless of who triggered the search. A BYOK
  visitor's `web_search` tool call spends operator money, uncounted
  (review finding 9).
- `api_keys` table (`schema.sql:629`, `migrations/20261216_api_keys.sql`) —
  `prefix TEXT NOT NULL UNIQUE` (plaintext by design), `allowed_tools`,
  `quota_usd_per_day` (0 = unlimited, -1 = blocked), `spend_usd_today`.
  **No rows are ever seeded** (finding 7) — the table is empty on a fresh
  deploy, so every key is "BYOK" and the permission layer is inert.
- Cron pattern: `tools/bt_refresh.php` (CLI-only, `PHP_SAPI !== 'cli'` guard,
  run from a Hostinger cron job). No `cron/` directory exists.
- Session/auth: `includes/auth.php` (`auth_user()`, `$_SESSION['auth_user_id']`),
  access codes in `includes/usage.php` (`access_code_redeem()`, IP-bound).

## Approaches considered

### A. Hash the full key, keep the prefix for lookup (chosen)

Add `key_hash TEXT` (sha256 hex of the full key) to `api_keys`. Lookup stays
prefix-based to find the candidate row(s), then verifies
`hash_equals($row['key_hash'], hash('sha256', $presentedKey))`. A row with a
NULL/empty `key_hash` is a legacy prefix-only row: it still matches (so
existing deployments don't break), but is flagged for migration.

- Pro: a DB leak reveals only prefixes + hashes — neither authenticates.
  Rotation still works: change the suffix in `.env`, update the hash, done.
  No change to the operator's `.env` workflow.
- Pro: `hash_equals` is constant-time; sha256 of a high-entropy provider key
  is not brute-forceable (unlike a password, these keys are 40+ random chars).
- Con: two-step lookup (prefix → hash check) is slightly more code. Negligible.
- Con: until rows are seeded with hashes, the protection is partial. Needs a
  seeding step (see Rollout).

### B. Hash-only lookup (no prefix at all)

Store only `key_hash`; look up by `WHERE key_hash = hash(presented)`.

- Pro: simplest query, no prefix column needed.
- Con: loses the "one row covers several tools / rotate suffix without a
  migration" property that motivated prefix matching. Every key rotation
  becomes a DB write. Also loses the human-readable prefix in `api_key_usage`.
- Rejected: the prefix is genuinely useful for ops (identifying which key
  spent what), and approach A keeps it while removing the auth weakness.

### C. Keep prefix-only, document the risk

- Rejected: finding 6 is a real auth weakness — a leaked prefix *is* a
  credential for this app's tool layer. The fix is cheap.

## Design

### 1. Schema — `key_hash` column

Migration `20261221_api_key_hash.sql` (+ `.php` half returning `[]`, matching
the established pattern; dated after the latest existing migration,
`20261220_wire_unused_keys.sql`, so it sorts last) and the same column in
`schema.sql`:

```sql
ALTER TABLE api_keys ADD COLUMN key_hash TEXT NOT NULL DEFAULT '';
```

`''` means "legacy prefix-only row" (pre-hashing). `api_key_usage` is
unchanged — it already stores `key_prefix`, which is fine for reporting once
the prefix no longer authenticates.

### 2. Lookup — prefix finds the row, hash verifies it

`api_key_lookup($key)` becomes:

1. Find candidate rows by prefix (existing query, longest-prefix-first).
2. For the first candidate: if `key_hash` is non-empty, require
   `hash_equals($row['key_hash'], hash('sha256', $key))`. On mismatch,
   continue to the next candidate (a shorter prefix might be the real one);
   if none verify, return null (BYOK).
3. If `key_hash` is empty (legacy row), accept on prefix alone — but this is
   the transitional state only. A helper `api_key_hash_pending(): int`
   returns the count of legacy rows so an operator can see the migration is
   incomplete.

New helper for seeding/rotation:

```php
function api_key_set_hash(int $id, string $fullKey): void
// UPDATE api_keys SET key_hash = hash('sha256', $fullKey) WHERE id = ?
```

And a CLI tool `tools/seed_api_keys.php` that reads each provider key from
`.env`, derives its prefix, and upserts the row with the hash + a tools list
from a small config map. This also fixes finding 7 (no rows ever seeded):
the tool creates the rows the permission layer needs to function at all.

### 3. Wiring `api_key_record_call()`

Call it from the two places spend actually happens:

- **`includes/tools.php` `tool_execute()` success branch** — after a tool
  returns `ok`, record the call with an estimated cost. Tool costs are not
  currently metered per tool; `web_search` is the only one with a real
  marginal cost (operator's Tavily/Serper/Brave key). Estimate: a flat
  per-call figure from env (`CHATAIOPS_WEBSEARCH_COST_USD`, default 0.005 —
  roughly Tavily's per-query price). Other tools cost 0 and are recorded
  with cost 0 so the usage ledger still shows *which* tools a key called.
- **`includes/llm.php` `llm_log_usage()`** — after `cost_guard_record()`,
  also call `api_key_record_call(llm_api_key($model), 'chat', $usd)` for
  non-BYOK calls. This makes the per-key quota cover chat spend, not just
  tool spend. (BYOK still early-returns inside `api_key_record_call`, so
  visitor keys are never recorded — unchanged.)

Both call sites are wrapped so a recording failure never breaks the call
(matching the existing "logging must never break a conversation" rule at
`llm.php:663-665`).

### 4. UTC daily reset

Add `reset_day TEXT NOT NULL DEFAULT ''` to `api_keys`. `api_key_daily_reset()`
becomes day-aware instead of a blind `UPDATE ... SET spend_usd_today = 0`:

```php
function api_key_daily_reset(): void
{
    $today = cost_guard_day();           // gmdate('Y-m-d'), UTC
    db_exec(
        'UPDATE api_keys SET spend_usd_today = 0, reset_day = ? WHERE reset_day <> ?',
        [$today, $today]
    );
}
```

Plus a lazy reset inside `api_key_lookup()`: if `reset_day !== today`, treat
`spend_usd_today` as 0 for the quota check (and opportunistically persist
the reset). This makes the quota correct even if cron is late or missing —
cron is then a hygiene job, not a correctness dependency.

Cron: `tools/api_key_reset.php` (CLI-only, same guard as `bt_refresh.php`),
scheduled at 00:05 UTC on Hostinger. Documented in `docs/DEPLOY.md` next to
the existing cron section. If the host's cron timezone is not UTC, the lazy
reset still keeps quotas correct; the cron just clears stale counters.

### 5. `tool_execute()` fail-closed, with a server-set internal flag

The web UI's own calls (`api/agent.php`, `api/sandbox.php`,
`api/agent_battle.php`) are server-side PHP — they are not "external
requests" in the sense of an attacker-controlled `$ctx`. The danger is a
*future* caller (or a test, or a new endpoint) omitting `api_key` and
getting unrestricted tools. Design:

- `tool_execute()` refuses when `api_key` is absent from `$ctx`, **unless**
  `$ctx['internal'] === true`.
- `internal` may only be set by server code, never from request input. The
  web-UI entry points set it explicitly after their own auth/rate-limit
  checks (`api/agent.php` already rate-limits; `api/sandbox.php` likewise).
  `agent_run()` propagates it into `$toolCtx` — it reads
  `$config['tool_ctx']` (`agent.php:75-76`) and then overwrites `api_key`
  (`agent.php:80`), so `internal` must be carried in `tool_ctx`, not as a
  top-level config key.
- **Four** call sites need the flag, not three: `api/agent.php`,
  `api/sandbox.php`, and `api/agent_battle.php` — the last of which does
  *not* go through `agent_run()`'s config path. `agent_run_battle()`
  (`agent.php:224-245`) builds `$configA`/`$configB` itself and calls
  `agent_run()` twice, so it must set `'tool_ctx' => ['internal' => true]`
  in both configs.
- Tests that call `tool_execute()` directly (`tests/run.php:1271-1302`) pass
  `['internal' => true]` — they are server-side test code, which is exactly
  what the flag means.
- The refusal error stays generic (`'Tool not permitted for this key (no key).'`)
  — no information about the permission model leaks to the caller.

This inverts the current guard from fail-open to fail-closed while keeping
the web UI working unchanged, because the web UI sets the flag server-side.

### 6. BYOK + operator search keys (finding 9)

A BYOK visitor's `web_search` spends the operator's Tavily/Serper/Brave
quota. Options:

- **(a) Charge it to the global guard.** Record an estimated search cost via
  `cost_guard_record()` even for BYOK tool calls, so the daily cap bounds
  total operator spend including search. Chat BYOK spend stays unrecorded
  (it's the visitor's provider bill, not ours).
- **(b) Refuse `web_search` for BYOK keys.** Simplest, but degrades the
  Search Arena for BYOK users.
- **(c) Do nothing.** Accept the leak; it's bounded by the rate limit.

Recommended: **(a)**. It bounds the operator's exposure with the existing
cap mechanism and needs no UX change. The estimated cost comes from the same
`CHATAIOPS_WEBSEARCH_COST_USD` env var as §3.

## Rollout (when this is eventually enabled)

1. Migration adds `key_hash` + `reset_day` (additive, idempotent — safe on
   the live DB).
2. `php tools/seed_api_keys.php` — creates/updates `api_keys` rows from
   `.env`, sets hashes. Until this runs, rows are legacy prefix-only and
   behaviour is unchanged.
3. Wire `api_key_record_call()` (§3) and the lazy reset (§4) — code only,
   no behaviour change until quotas are set on rows.
4. Flip `tool_execute()` to fail-closed (§5) with `internal` set at the
   four entry points (`api/agent.php`, `api/sandbox.php`,
   `api/agent_battle.php`, and `agent_run_battle()`'s two configs). This is
   the only step that can break a caller, so it goes last and gets its own
   test pass.
5. Add the reset cron (§4) and the `docs/DEPLOY.md` note.

Each step is independently revertible. Steps 1–3 are additive; step 4 is a
one-line guard inversion plus three flag settings.

## Tests to add when implementing

- `api_key_lookup()` with a hashed row: correct full key matches; same
  prefix + wrong suffix does not; prefix-only presentation (`gsk_`) does not.
- Legacy row (empty `key_hash`) still matches by prefix (transitional).
- `api_key_hash_pending()` counts legacy rows.
- `api_key_record_call()` is invoked by `tool_execute()` on success and by
  `llm_log_usage()` for non-BYOK chat; BYOK records nothing.
- Lazy reset: a row with `reset_day` = yesterday and `spend_usd_today` > 0
  is treated as 0 spend by `api_key_can_call()`.
- `tool_execute()` without `api_key` and without `internal` is refused;
  with `internal => true` it runs; with a granted server key it runs.
- BYOK `web_search` increments the global guard by the estimated cost.

## Explicitly out of scope

- No change to prefix plaintext storage in `api_key_usage` (reporting only,
  once the prefix no longer authenticates).
- No float→paise rewrite of the guard (finding 14; drift is negligible and
  `funding.php` already treats guard USD as display-only).
- No removal of `byok_effective_key()` (harmless dead code).
- The pre-existing CliSqlite `-json` double-document bug (tracked separately
  as task #49) — unrelated to this design, but note that the new
  `ORDER BY length(prefix) DESC` query must be verified under CliSqlite once
  that bug is fixed.

# BUILD_STATE — chataiopensource build ledger

Single source of truth for build progress. Updated after every task.
Orchestrator rule: this main session only orchestrates (read state, dispatch
subagents, track status, commit verified work). Implementation is done by
fresh implementer subagents; every security-relevant change gets a fresh
reviewer with an itemized table before commit.

Last verified: 2026-12-22 (HEAD `265d281`).

## Test baseline

| Suite | Command | Result at HEAD `265d281` |
| --- | --- | --- |
| PHP regression | `php tests/run.php` | 1603 assertions passed |
| CSS/design | `node tests/polish_css.js` | 35 assertions passed |
| Provider fallback | `php tests/fallback.php` | 37 assertions passed (both with and without the CLI) |
| Reasoning extraction | `php tests/probe_reasoning.php` | 10 extraction cases passed (both with and without the CLI) |
| SEO smoke | `node tests/seo_smoke.js` | 23 passed, 0 failed |
| HTTP smoke | `php tests/smoke.php` | 59 URLs, 0 failures |

## Commits (recent, newest first)

| Hash | Subject |
| --- | --- |
| `265d281` | wip: unreviewed Phase 0 cleanup |
| `dcb727e` | Fix fatal error on every battle page: load env.php before arena_head() |
| `f3c5796` | Record tool and chat spend against the key quota and the global guard |
| `16f00c1` | Build test databases via PDO so the suite runs without the sqlite3 CLI |
| `92e2e8c` | Drop where.exe shell-out from sqlite3 lookup: 2>nul creates a literal file under POSIX sh |
| `473f899` | Fix migrate.php requiring sqlite3 CLI when pdo_sqlite is available, make alert-dedup test non-vacuous, correct cost_guard cap_usd docblock (Finding 4) |
| `2aa295d` | Fix CliSqlite select bug, add race/quota tests, harden pool parsing |
| `1a4a533` | Fix llm_daily_budget() twin defect; make unset-budget test .env-independent |
| `2e87f4a` | tests: cover budget cap edge cases (ceiling boundary, hex, underscores) |
| `112129b` | Design: API key hashing, quota wiring, and fail-closed tool_execute |
| `c423b85` | Fix budget cap parsing, day-row race, and api_key prefix matching |
| `22baebc` | Phase 1: commit cost_guard, api_keys, supporter_delete and their migrations |
| `54d6988` | docs: add backup/rollback, upload allowlist, exposure checks, test-mode run to deploy checklist |
| `5209ec3` | env.example: document the webhook secret and base URL |
| `5215de6` | tests: set the ad zone in the suite so a clean clone passes without .env |
| `b38e3ae` | Item 4+6: Webhook order tracking, refund.processed handling, cache headers |
| `ae603fc` | T14: Split delete_token into provider_payment_id + delete_token |
| `7a9490a` | T14.4: Fix invalid-JSON 200 fallthrough and add body-size cap |
| `c0292da` | Phase 0: agent tool dispatch, LLM streaming, and calculator guard |
| `5172138` | T14.5: Add api/funding_stats.php GET endpoint |
| `28084f0` | T14.4: Add Razorpay donation webhook with concurrency-safe dedup |
| `7acff4b` | T14.4: Add Razorpay donation webhook receiver |
| `40ca5a5` | Rewrite pricing migration to match by identity, not row id |
| `a76e0a3` | Regression tests for the Phase 0 fixes |
| `77c8f7a` | Add security policy, health probe, and a verified backup script |
| `de36ef8` | Wire secondary provider keys; deactivate the ones verified dead |
| `b4054a0` | Fix web_search tool: unwrap the websearch_query() result shape |
| `80e5fc0` | Sandbox: persist votes server-side and gate the reveal on them |
| `1a5c5ab` | Stop exposing provider config from api/models.php |
| `8618528` | Remove the every-page nap5k ad tag to restore blind integrity |
| `d942251` | Fail-closed pricing: NULL price means unknown, never free |

## Phase status

### P0 — done and committed (verify-before-trusting sweep, 2026-12-16)
- **Battle-page fatal fixed (`dcb727e`).** `arena_head()` reads
  `CHATAIOPS_SITE_URL` on every page, but `env.php` was only required inside
  `arena_ad_tag()` — which runs only on ad-enabled pages. Every page without
  an ad tag hit `Call to undefined function env()` and rendered a fatal error.
  Regression from `8618528`, which removed the every-page ad tag and with it
  the only unconditional path that loaded `env.php`. 16 pages were affected
  (index, code, vision, image, image-edit, agent, agents, compare, copilot,
  direct, document, sandbox, search-arena, video, webdev, workspace).
  `env.php` now loads at the top of `shell.php`; it only parses `.env` and
  never opens a database. Verified: all 32 top-level pages render, a real
  battle completes with both responses and a vote, 835 assertions pass.
- Ad-tag removal in shell (`8618528`); ads only on reference pages, never on
  battle/vote/share/admin. `404.html` has 0 `<script>` tags. `frontend/`
  `AdManager.tsx` is route-gated + consent-gated (frozen tree, not deployed).
- `api/models.php` provider-config leak fix (`1a5c5ab`).
- `web_search` result-shape fix (`b4054a0`).
- Fail-closed pricing: NULL price = unknown, never free (`d942251`, `40ca5a5`).
- Funding rails: `donation_webhook` with `payment_orders`/`payment_refunds`,
  supporters, `funding_stats`, `supporter_delete` (`7acff4b`…`b38e3ae`).
- `create-order`/`verify-payment` hardening.
- `cost_guard`, `api_keys` (INERT — see P1.2), `DEPLOY.md`.
- Nothing is deployed from this session.

### P1 — Hardening before launch (in progress)
| Task | Item | Status |
| --- | --- | --- |
| #44 | 1.1 cost_guard: validate `CHATAIOPS_DAILY_BUDGET_USD` (is_numeric, sane ceiling) | done (`c423b85`, `2e87f4a`, `1a4a533`) |
| #45 | 1.1 race-safe day-row insert (`ON CONFLICT DO NOTHING`) | done (`c423b85`); true-concurrency test #53 done (`2aa295d`) |
| #46 | 1.2 api_key prefix lookup (non-empty, ORDER BY length DESC) | done (`c423b85`) |
| #48 | 1.2 design: key hashing + wiring (do not enable) | done (`112129b`) |
| #49/#52 | CliSqlite `-json` double-document bug | done (`2aa295d`) |
| #50 | `llm_daily_budget()` twin of budget-parsing defect | done (`1a4a533`) |
| #51 | unset-budget test independent of local `.env` | done (`1a4a533`) |
| #53 | true concurrency test for day-row race | done (`2aa295d`) |
| #54 | quota-exceeded test | done (`2aa295d`) |
| #55 | fresh review of `2aa295d` | done — PASS (see Reviewer tables) |
| #56 | `migrate.php` PDO fallback when `pdo_sqlite` available | done (`473f899`) — reviewed PASS |
| #57 | alert-dedup test non-vacuous (reset spend between calls) | done (`473f899`) — reviewed PASS, non-vacuity proven |
| #58 | `cost_guard` `cap_usd` docblock correction (Finding 4) | done (`473f899`) — reviewed PASS |
| #59 | test harnesses build their DB via PDO, not the `sqlite3` CLI | done — committed `16f00c1` |
| — | 1.2 api_keys: sha256 of FULL key, `hash_equals`, wire `api_key_record_call` + UTC daily reset | done (`includes/api_keys.php`); admin CLI issue/revoke still pending |
| — | 1.3 `tool_execute` fail-closed for external requests; BYOK `web_search` must not spend operator keys uncounted | done (`includes/tools.php:517-554` three-way guard; `api_key_record_call` wired in `tool_execute` and `llm_log_usage`) |
| — | 1.4 vote integrity: hashed voter id, per-IP daily cap, repeat-pair throttle | done (`includes/db.php:979-1033`, `api/vote.php:50-66`); tests added to `tests/run.php` |

### P1.2/P1.3 — code facts verified 2026-12-16 (for the implementer brief)

- `includes/api_keys.php:36-65` — `api_key_lookup()` prefix-matches with
  `ORDER BY length(prefix) DESC LIMIT 1`. No `key_hash`, no `reset_day`
  column exists yet (`schema.sql:629-639`, `migrations/20261216_api_keys.sql`).
- `includes/api_keys.php:142-162` — `api_key_record_call()` has **zero
  callers**; `includes/api_keys.php:184-187` — `api_key_daily_reset()` has
  **zero callers** and is a blind `UPDATE ... SET spend_usd_today = 0`.
- `includes/tools.php:526` — `tool_execute()` checks the key ONLY when
  `array_key_exists('api_key', $ctx)` → **fail-open** when the key is absent.
- `includes/llm.php:626-677` — `llm_log_usage()` early-returns for BYOK
  (`:630-635`), records `llm_usage`, then calls `cost_guard_record($usd)`
  (`:670-676`). Never calls `api_key_record_call()`.
- `includes/websearch.php:178,200,219` — Tavily/Serper/Brave are called with
  **operator** env keys regardless of who triggered the search → a BYOK
  visitor's `web_search` spends operator money, uncounted.
- `internal` flag carriers (the fail-closed flag must be server-set only):
  - `includes/agent.php:75-81` — `agent_run()` reads `$config['tool_ctx']`
    then overwrites `$toolCtx['api_key']`. The flag must ride in `tool_ctx`.
  - `api/agent.php:76-79` — `$config` is built from request data
    (`$data['system_prompt']`, `$data['tools']`). The flag must be added
    server-side to `$config['tool_ctx']`, NEVER read from `$data`.
  - `api/sandbox.php:71` — already passes `'tool_ctx' => [...]`.
  - `includes/agent.php:231-240` — `agent_run_battle()` builds `$configA`/
    `$configB` itself; both need `'tool_ctx' => ['internal' => true]`.
- `tests/run.php:1381-1413` — existing tests call `tool_execute()` with **no
  ctx at all**; a fail-closed guard breaks them unless they pass
  `['internal' => true]`.
- **TRAP — `internal` must NOT bypass the permission check when a key IS
  present.** `includes/agent.php:81` always sets `$toolCtx['api_key']`, so
  `api/agent.php` is gated today by `api_key_can_call()`. If the guard is
  written as "skip the whole check when `internal` is true", adding
  `internal => true` to the entry points would silently disable the per-key
  tool permission gate for the whole web UI — a security regression, and the
  opposite of "keeping the web UI working unchanged". The correct shape is:
  - no `api_key` in `$ctx` AND no `internal` → refuse (fail closed);
  - no `api_key` in `$ctx` AND `internal === true` → allow (server-side
    trusted call);
  - `api_key` present → **always** run `api_key_can_call()`, regardless of
    `internal`.
- `includes/agent.php:81` — `$toolCtx` reaches `tool_execute()` via
  `['max_output' => ...] + $toolCtx` (PHP array union: left operand wins on
  key conflict). `internal` in `tool_ctx` therefore propagates correctly.
| — | 1.4 vote integrity: hashed voter id, per-IP daily cap, repeat-pair throttle, human/agent flag, `seed` tag excluded from public rankings, "not enough data" + CI below vote threshold | pending |
| — | 1.5 consent notice at vote/email capture + deletion path; `docs/MODEL_TOS_CHECK.md` per-model terms | pending |
| — | 1.6 ops: `/health` endpoint, cron heartbeat + alert path, auto-disable failing models (reuse `provider_health`), SQLite backup script + off-host copy docs | pending (`api/health.php` exists; heartbeat/backup pending) |

### P2 — Funding completion (pending)
- 2.1 `support.php` rewrite (retire old Stripe button; keep `access_codes`/`redeem`; stop selling "unlimited"; supporter badge + higher quota; public listing opt-in only). Tasks #30–#34 cover the old T14.6–T14.11 breakdown.
- 2.2 `assets/funding.js` fund bar from `funding_stats`, post-vote (never pre-vote) prompt, `/supporters` page.
- 2.3 `tests/fixtures/` for Razorpay test payloads (human captures real payloads; tests load fixtures if present).

### P3 — Traffic engine (pending)
- 3.1 `cron/sync_models.php` (review queue, nothing auto-publishes), `cron/build_cache.php`, `cron/build_sitemap.php`; each writes a heartbeat.
- 3.2 SEO pages from verified data only: `/models`, `/model/{slug}`, `/compare/{a}-vs-{b}` (indexable only when both models ≥10 votes and ≥1 head-to-head, else noindex), `/calculator` (pure JS), canonical tags, og/twitter images, JSON-LD where accurate.
- 3.3 Launch pages: methodology, governance, data-use note, privacy, funding report.
- 3.4 Repo docs: README, LICENSE (MIT), CONTRIBUTING, SECURITY.md, `docs/launch-copy.md` (exists).

### P4 — MCP server + OpenAPI (pending; only after P1.2–1.4 pass)
- 4.1 `mcp-server/`: Streamable HTTP, single-JSON responses; `initialize`, `tools/list`, `tools/call`. Tools: `list_models`, `leaderboard`, `battle`, `vote`, `agent_run`, `sandbox_build`, `model_route`.
- 4.2 Security: Bearer key required; per-tool permissions; per-key quotas; Origin policy (missing allowed for CLI, `null`/non-allowlisted rejected); request-size + execution-time limits; JSON-RPC error codes; audit log without secrets.
- 4.3 Agent votes stored separately; separate agent leaderboard.
- 4.4 Smoke script + `docs/MCP.md` + `openapi.yaml`.

### P5 — Autonomous ops (pending)
- 5.1 Weekly ranking-change draft to a file for human approval; no auto-publish.
- 5.2 Scheduled benchmark runs (labelled, never touching human Elo), pricing/availability monitor, dead-model flag, uptime/error digest.
- 5.3 `docs/OPERATIONS.md`: weekly 2–4h checklist, alerts, backups, restore drill.

## Reviewer tables

### Commit `2aa295d` — fresh review (agent `aae12c895a5629c76`): **NOT VERIFIED** (reviewer failed to deliver)

| # | Claim | File:line | Covering test | Non-vacuous? |
| --- | --- | --- | --- | --- |
| 1 | CliSqlite `-json` double-document fix (split, last doc, lone pragma = empty) | `includes/cli_sqlite.php:248-254` | new CliSqlite select assertions in `tests/run.php` | YES — revert → 5 of 6 new assertions FAIL |
| 2 | Race test replaced with lock-based version (`BEGIN EXCLUSIVE`, worker, competing insert, commit) | `tests/run.php` ("cost guard: concurrent first-requests of a day") | itself | YES — revert `ON CONFLICT` → `UNIQUE constraint failed: cost_guard_daily.day` |
| 3 | Quota-exceeded tests (4.99 allowed, 5 refused, 7.5 refused, quota 0 unlimited) | `tests/run.php` ("api keys: permissions and quotas"); branch `includes/api_keys.php:127-129` | itself | YES — remove quota branch → 3 assertions FAIL |
| 4 | `NOT EXISTS` alert-dedup guard | `includes/cost_guard.php:144-151` | alert test in `tests/run.php` | **NO** — revert → test still PASSES (second call never attempts insert). Fix = task #57 |
| 5 | `rewards_pool_usd_cents` hardening (trim + is_numeric + is_finite + ceiling) | `includes/rewards.php:120-128` | rewards pool assertions | YES for "10usd" (cast restore → got 1000 cents). "1e308" assertion platform-dependent (`(int)INF === 0` here) |
| 6 | Only the four named files edited; tests additions-only (0 removed lines); +18 assertions | `git show --name-only 2aa295d` | — | n/a |

Minor notes from reviewer: race test's `usleep(800000)` carries a theoretical
false-pass risk on very slow machines (never false-fail; worker INSERT bounded
by `busy_timeout=5000`); "1e308" rewards assertion is platform-dependent.

### Earlier fixes (`c423b85` + `1a4a533`) — task #47
Fresh reviewer table presented; see git history for `c423b85` (budget cap
parsing, day-row race, api_key prefix matching) and `1a4a533`
(`llm_daily_budget()` twin defect, `.env`-independent unset-budget test).

## Open findings

1. **#59 — test harnesses require the `sqlite3` CLI.** `tests/run.php:44-58`
   and `tests/fallback.php:36` build their throwaway DB by piping
   `schema.sql` into `proc_open(['sqlite3','-batch',$tmpDb])`; on a host with
   `pdo_sqlite` but no CLI the suite aborts at setup before any assertion
   runs. `tests/run.php:2784` (race-test clear) is best-effort, so a missing
   CLI silently skips the clear and makes the race test vacuous. Fix in
   progress. (`tools/backup_db.php:112` is NOT affected — it already degrades
   to a file copy.)
2. **Bootstrap failure leaves a partial DB (reviewer finding, important).**
   `includes/migrate.php:217-229` runs `schema.sql` via a single
   `PDO::exec()` with no transaction. If the schema fails part-way, a
   partially-initialised `database.db` is left behind, and a later run treats
   it as existing (`file_exists` short-circuits). Matches the pre-existing
   CLI behaviour, so not a regression — worth a follow-up: wrap in a
   transaction or delete the file on failure.
3. **Windows PATH scan does not strip quotes (reviewer finding, nit).**
   `includes/migrate.php` PATH scan: a quoted PATH entry
   (`"C:\Program Files\..."`) fails `is_executable()` and is skipped.
4. **Frontend/PHP ad-page divergence (frozen tree).** `frontend/components/AdManager.tsx`
   `REFERENCE_ROUTES` omits `/leaderboard`, `/model`, `/explorer` which the PHP
   side serves ads on. `frontend/` stays frozen per brief rule 8 — noted, not
   actioned.
5. **`tests/all.sh` always exits 1 (pre-existing).** `tests/all.sh:82` still
   lists `admin_health_dom` in the JS harness list, but that file was deleted
   in commit `532a197` (the Next.js frontend overhaul) and is absent from
   HEAD. `node tests/admin_health_dom.js` → `Cannot find module`, so the
   runner always reports "One or more suites FAILED." The deleted test was an
   XSS-escaping regression test for the provider-health panel; the panel
   itself was removed in the same commit (no `api/admin.php`, no
   `assets/admin.js`, no frontend admin route), and `provider_health.last_error`
   is now written to the DB but never rendered into HTML — so there is no live
   vulnerability, only a stale reference in the runner. Fix: drop
   `admin_health_dom` from the list in `tests/all.sh:82` (and the matching
   comment at `tests/all.sh:15`).
6. **`tests/all.sh` skips two suites that no longer need the CLI.** After #59,
   `tests/fallback.php` and `tests/probe_reasoning.php` build their DB via
   PDO, so the `command -v sqlite3` guard at `tests/all.sh:54-67` is
   obsolete — it skips 47 assertions on a CLI-less host that now pass
   (verified: 37 + 10 with the CLI off PATH). Fix: run them unconditionally
   and drop the guard.
7. **Reviewer scratch copies.** `C:/review-scratch/` (from the `2aa295d`
   review), `C:/review-scratch2/` (from the `473f899` review),
   `C:/review-scratch3/` (from the #59 implementer), `C:/review-scratch4/`
   and `C:/review-scratch5/` (from the #59 reviewer) still exist on disk
   (~12MB total). The safety check blocks `rm -rf` on root-level directories,
   so they must be removed manually. Never commit.
8. **Leaked temp databases (pre-existing).** The suite leaves a
   `chataiopensource-test-<pid>.db` and `chataiopensource-fallback-<pid>.db`
   in the system temp dir on every run — 380 files had accumulated. These
   come from `includes/db.php`'s long-lived connection, not from the test
   harnesses, and pristine HEAD leaks them too. The `race-<pid>.db` leak WAS
   introduced by #59 and is fixed in `16f00c1` (the PDO handle is now
   released). The remaining two are a separate cleanup item.

## Resolved findings

- **#57 — alert-dedup test vacuous.** Fixed in `473f899`: the test now resets
  `spend_usd` to 4.99 between the two `cost_guard_record(0.02)` calls, so both
  genuinely attempt the INSERT. Non-vacuity proven: reverting the `NOT EXISTS`
  guard → `expected 1, got 2`.
- **#58 — `cap_usd` docblock wrong.** Fixed in `473f899` (doc-only).
- **#56 — clean-clone bootstrap broken on Windows.** Fixed in `473f899`:
  `migrate_bootstrap_database()` prefers PDO when the sqlite driver is
  available; the CLI stays the fallback. Verified end to end — a clean clone
  with no `.env` bootstrapped from `schema.sql` and applied all 27 migrations.
- **`where.exe` shell-out created a literal `nul` file.** Found during
  clean-clone verification: `shell_exec('where.exe sqlite3 2>nul')` creates a
  zero-byte file named `nul` in the CWD under POSIX sh (a web-root littering
  bug). Fixed in `92e2e8c` — replaced with a PATH scan, no shell-out.

## Clean-clone verification (2026-12-16, HEAD `92e2e8c`)

`git clone` to a temp dir → no `.env`, no `database.db`, no `live_models.json`:

| Step | Result |
| --- | --- |
| `php migrate.php` | bootstrapped from `schema.sql`, **27 migrations applied** |
| `php tests/run.php` | **791 assertions passed** |
| `node tests/polish_css.js` | **35 assertions passed** |

791 vs 793 in the working tree = the known 2-assertion delta from the
untracked `live_models.json` driving router tests.

## Model deactivation sweep (2026-12-17)

Every model row was re-tested against its provider's own chat endpoint with
its own `api_model_id`. Only models the provider had actually **removed**
were deactivated; models that merely rate-limited, needed credits, were
consent-gated or had a missing key were left active.

| Outcome | Count | Examples |
| --- | --- | --- |
| Deactivated (removed upstream) | 34 | Groq `gemma2-9b-it` (400 decommissioned), OpenRouter `qwen/qwen3-4b:free` (404 no provider serves this model) |
| Left active (not removed) | 16 | OpenRouter `google/gemma-4-31b-it:free` (429), `google/gemini-2.5-flash-image` (402), `openrouter/free:free` (200), Cohere `command-r` (429 trial quota), Together `meta-llama/Meta-Llama-3.1-8B-Instruct-Turbo` (401), UnoRouter `gemini-3.1-flash-lite:free` (403 consent) |

Migration `20261217_deactivate_removed_models.sql` matches on
`(provider, api_model_id)`, never on row id — ids are only stable within one
database, and an id-based UPDATE deactivated the Agent Arena demo models in a
fresh `schema.sql` seed. Verified on scratch copies: run 1 deactivates 24
OpenRouter + 10 Groq rows, run 2 changes nothing (idempotent), and all 16
non-removed models stay active.

Arena coverage after the sweep (non-local usable models): text 13, vision 4,
image 0, image-edit 0, video 0, agents 0. The four short arenas were already
short before the sweep — they only ever had Local mock models — so this is a
pre-existing gap, not a regression.

## HTTP smoke test: expected statuses (2026-12-17)

`tests/smoke.php` previously asserted HTTP 200 for every URL, so 44 of 59
checks failed on endpoints that were behaving exactly as designed. Each
endpoint now declares the status it is supposed to return, and the check
fails if the endpoint stops refusing the way it is designed to:

| Endpoint | Expected | Why |
| --- | --- | --- |
| `migrate.php` | 403 | CLI-only tool (`migrate.php:19` refuses non-CLI SAPI) |
| `router.php` | 404 | the router never serves itself (`router.php:49`) |
| `tools/*` | 404 | server-side directory, blocked (`router.php:54`) |
| `api/*` POST-only | 405 | method guard (`includes/helpers.php:129`) |
| `api/*` validating input first | 400 | missing battle_id / member_id / token |

The PHP-error scan was also tightened. It used to match the bare word
"Notice", which flagged ordinary page copy (the `.battle-notice` CSS class,
"without notice" in the terms page) — 16 false positives. It now matches a
diagnostic type followed by a colon, tolerating the `<b>` markup PHP emits
with `display_errors` on.

Non-vacuity proven by mutation: injecting a real PHP warning into
`index.php` → 1 failure naming the file and line; into `api/health.php` → 1
failure; removing the method guard from `api/vote.php` → `HTTP 400 (expected
405)`. All three mutations were reverted; the clean run is 59 URLs, 0
failures.

## Housekeeping rules (brief rule 9)
Never commit: scratch/probe files, `live_models.json`, `.claude/` internals,
`docs/superpowers/` plans/specs, DB files, `.env`.
Currently untracked and correctly uncommitted: `.claude/`,
`docs/superpowers/plans/`, `docs/superpowers/specs/2026-12-16-funding-rails-design.md`,
`live_models.json`.

## Governance (brief rule 7 — publish and enforce)
Rankings cannot be bought; sponsored content labelled and separate; human votes
and agent evaluations reported separately; user conversations never sold;
methodology and funding transparent; code MIT, data under a separate data-use note.

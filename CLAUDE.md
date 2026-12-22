# CLAUDE.md — chataiopensource web app

This file is the canonical guide to the app: what it is, what exists today, how to run and test it, how to work on it without breaking things, and what still needs work before/after deployment.

Last reviewed: 2026-12-22.

---

## What the app is

`chataiopensource` is a self-hosted, LMArena-style **open-source model comparison app**. A visitor battles two models side-by-side on a prompt (blind), then votes; models are ranked per arena with Elo + Bradley-Terry; and the app also provides leaderboards, model detail pages, direct chat, a persistent workspace, a coding sandbox, agent battles, image/video arenas, funding/support, accounts, and meta pages.

Core value loop: **Battle → Vote → Reveal → Elo update → Leaderboard**.

### Arenas
The registry (`includes/arena.php`) defines **12 arenas**: Text, Code, WebDev, Copilot, Vision, Search, Document, Text-to-Image, Image Edit, Text-to-Video, Agent, Audio. Landing pages exist for the main ones (`*.php`); arenas are stored in the `arenas` table and filtered by `model_can_fight()` in `includes/db.php`.

### Ranking model
- **Elo** with K=32, starting rating 1000, floor 100.
- **Bradley-Terry** pair probabilities (`includes/bt.php`); background refresh via `tools/bt_refresh.php`.
- Bootstrap confidence intervals on leaderboard ratings (`includes/elo.php`).
- Filters for license, price, context window, free/verified models.
- Fail-closed pricing: a NULL price means unknown, never free (`model_has_cost()`).

---

## Tech stack

- **Backend:** PHP 8+ with PDO/SQLite (`database.db`). Fallback SQLite CLI driver `includes/cli_sqlite.php` when `pdo_sqlite` is unavailable. WAL is the default journal mode; `CHATAIOPS_DB_JOURNAL=delete` is the shared-hosting fallback.
- **Main frontend:** Vanilla HTML5, CSS3, JavaScript. No frameworks, no Composer, no npm, no build step.
- **Archived frontend:** `frontend/` is a Next.js 16 / React 19 copy. It is a **separate deployment target (Vercel)** and must never be uploaded to the PHP web root; it has its own `package.json`, `.env.local`, `.vercel`, and proxy route `app/api/[...path]/route.ts`.
- **Storage:** SQLite `database.db`; schema in `schema.sql`; incremental changes in `migrations/`, applied by `migrate.php`.
- **Providers:** LLM calls go through `includes/llm.php` + `includes/provider_health.php` (DB-backed circuit breaker via `health_is_open()`, consulted by `llm_check_circuit_breaker()`) + `includes/cost_guard.php`. Mock mode `local://mock` works with no keys. Live keys come from `.env`.
- **Security posture:** CSP nonces + security headers (`includes/shell.php`), `.htaccess` + `router.php` hardening, `CHATAIOPS_PROXY_SECRET` gate (`require_proxy()`), rate limiting (`rate_limit()`), hashed API keys (`includes/api_keys.php`), session auth (`includes/auth.php`), Razorpay webhook HMAC-SHA256 verification (`api/donation_webhook.php`).

---

## Project layout (actual files)

### Root pages (routes)
| File | Purpose |
| --- | --- |
| `index.php` | Battle Mode + main UI (flagship screen) |
| `code.php`, `webdev.php`, `copilot.php`, `vision.php`, `search-arena.php`, `document.php`, `image.php`, `image-edit.php`, `video.php` | Arena landing pages |
| `agent.php`, `agents.php` | Agent arena / agent battles |
| `leaderboard.php` | Global + per-arena leaderboard |
| `model.php` | Model detail page |
| `explorer.php` | Model explorer (SVG chart) |
| `compare.php` | Side-by-side model comparison |
| `direct.php` | Direct chat with one model |
| `workspace.php` | Persistent multi-model chat (threads) |
| `sandbox.php` | Coding sandbox |
| `battle.php` | Public read-only battle share page (masked until voted, noindex) |
| `support.php`, `supporters.php` | Donation/support page + supporter list |
| `blog.php`, `faq.php`, `datasets.php`, `about.php`, `how-it-works.php`, `terms.php`, `privacy.php`, `search.php` | Content/reference pages |
| `404.html` | Branded 404 page |
| `migrate.php` | CLI-only migration runner (returns 403 over HTTP) |
| `router.php` | Local dev-server router (route + static file handling + hardening) |
| `.htaccess` | Apache routing/protection/cache/security headers |

There is **no** `admin.php` in the root and **no** `api/admin.php`; the admin panel was retired. Admin functions live in `tools/` CLI scripts only.

### `api/` — JSON endpoints (23)
`activity.php`, `agent.php`, `agent_battle.php`, `analytics.php`, `auth.php`, `chat.php`, `config.php`, `create-order.php`, `donation_webhook.php`, `feedback.php`, `funding_stats.php`, `health.php`, `leaderboard.php`, `models.php`, `redeem.php`, `reveal.php`, `rewards.php`, `sandbox.php`, `supporter_delete.php`, `threads.php`, `upload.php`, `verify-payment.php`, `vote.php`.

Key flows:
- `chat.php` — streams a model response (mock or live), enforces usage gate, style controls, and history. Rate limit: 20/min/IP.
- `vote.php` — records a vote (claim token CAS), updates Elo + Bradley-Terry, invalidates leaderboard cache, returns reveal data. Rate limit: 30/min/IP.
- `reveal.php` — reveals the two model identities after a vote (POST only). Rate limit: 60/min/IP.
- `leaderboard.php` — ratings, confidence intervals, filters. File-cached; bust on vote.
- `models.php` — model list + metadata/filters (no provider config leak).
- `threads.php` — workspace threads CRUD + message append.
- `sandbox.php` — sandbox sessions/files/votes.
- `rewards.php` — community rewards ledger.
- `config.php` — composer config (presets, categories, arenas, limits); ETag/1h cache.
- `health.php` — uptime probe: DB readable + write-lock test + journal mode, 200/503. `?deep=1` adds `PRAGMA quick_check`. **Returns 503 when DB is unavailable or write-locked.**
- `auth.php` — email/password accounts (register/login/logout, session cookie SameSite=Lax httpOnly). Rate limits: login 10/min, register 5/5min.
- `analytics.php` — first-party pageview beacon (consent-gated; path/referrer only). Rate limit: 120/min/IP.
- `create-order.php`, `verify-payment.php`, `donation_webhook.php`, `funding_stats.php`, `supporter_delete.php` — Razorpay funding rails. Webhook HMAC-verified; supporter_delete rate-limited 30/min/IP.
- `redeem.php` — access-code redemption (free-chat gate / premium).
- `upload.php` — image uploads, stored content-addressed as `uploads/<sha256>.<ext>`. Rate limit: 30/300s.
- `feedback.php` — post-vote feedback reasons. Rate limit: 30/min.
- `activity.php`, `agent.php`, `agent_battle.php` — activity feed and agent loop endpoints.

### `includes/` — shared logic (30 PHP files)
`db.php` (DB helpers + model access), `cli_sqlite.php` (CLI fallback driver), `env.php` (`.env` loader; disables `display_errors` unless `CHATAIOPS_DEBUG=1`), `helpers.php` (JSON responses, CSRF, method guard, IP/rate limit/proxy/error handler), `shell.php` (shared chrome, CSP nonce/header, ad tag, consent), `arena.php`, `elo.php`, `bt.php`, `llm.php`, `style.php`, `agent.php`, `media.php`, `tools.php`, `websearch.php`, `imagegen.php`, `share.php`, `threads.php`, `rewards.php`, `sandbox.php`, `cache.php`, `provider_health.php`, `cost_guard.php`, `api_keys.php`, `auth.php`, `usage.php`, `funding.php`, `monetize.php`, `mail.php`, `battle-page.php`, `migrate.php`.

**No `.bak` files in `includes/`.** The former `llm.php.bak`, `tools.php.bak`, and `websearch.php.bak` have been removed.

### `assets/` — frontend
**JS:** `app.js` (shell: theme, sidebar, collapse, history, command search, consent), `script.js` (battle flow), `response.js`, `compare.js`, `direct.js`, `model.js`, `leaderboard.js`, `workspace.js`, `sandbox.js`, `rewards.js`, `agent.js`, `notify.js`, `style-control.js`, `feedback.js`, `search.js`, `share.js`, `model-explorer.js`, `razorpay.js`.

**CSS (load order matters, last wins):**
1. `style.css` — base system, tokens, layout.
2. `polish.css` — legacy additive design layer (aurora, spectrum rings, glass). Pinned by `tests/polish_css.js` — do not strip its required features.
3. `responsive.css` — breakpoint behavior.
4. `tokens.css` + `base.css` — Hallmark scaffold.
5. `assets/lumen-apply.css` — **current design layer**, loaded last.

Other assets: `favicon.svg`, `icons.svg`.

### `tests/`
- `run.php` — PHP regression suite (**923 assertions** at last run) against a throwaway SQLite DB. Exit non-zero on failure.
- `polish_css.js` — node static checks for CSS layers (**35 assertions**).
- `smoke.php` — HTTP smoke test against a scratch DB + `php -S` (59 URLs, expected statuses, PHP diagnostic scan).
- `fallback.php`, `probe_reasoning.php` — provider fallback / reasoning parsing suites. Both build throwaway DB via PDO (no sqlite3 CLI required).
- JS suites: `threads_smoke.js`, `sandbox_smoke.js`, `rewards_smoke.js`, `monetize_smoke.js`, `seo_smoke.js`, `notify_smoke.js`, `reveal_facts_smoke.js`, `practice_smoke.js`, `code_blocks_smoke.js`, `responsive_css.js`, `style-control.test.js`, `feedback.test.js`, plus DOM harnesses (`direct_dom.js`, `leaderboard_dom.js`, `vote_gate_dom.js`, `stream_dom.js`).
- `all.sh` — runs every suite (skips JS if node is missing). **Fixed 2026-12-22:** removed stale `admin_health_dom.js` reference (deleted in commit `532a197`) and removed obsolete sqlite3-CLI guard for `probe_reasoning`/`fallback` (both now run unconditionally).
- `list_openrouter.php`, `list_or_free.php`, `probe_providers.php`, `undefined_fns.php` — dev probes.

### `tools/` and `scripts/`
- `tools/` — CLI jobs: `backup_db.php`, `bt_refresh.php`, `api_key_reset.php`, `model_health.php`, `site_health.php`, `make_arena_page.php`, etc. Not web-reachable.
- `scripts/` — `deploy.sh` (git-archive release + backup + migrate + health check; `HEALTH_URL` must be the PHP origin, not the Vercel apex), `deploy.conf` (gitignored; real host/user), `deploy.conf.example`, `cron/` (`backup.sh`, `health_check.sh`, `maintenance.sh`, `model_health.sh`).

### Other
- `schema.sql` — canonical schema (seeds models, categories, arenas, reasons, presets).
- `migrations/` — dated `*.sql` (+ optional `.php`) migrations, applied by `migrate.php`.
- `.env` — environment secrets (copy from `.env.example`; never commit).
- `.htaccess`, `router.php` — routing/protection. Nested `.htaccess` exist in `includes/`, `migrations/`, `tools/`, `tests/`, `uploads/`.
- `uploads/` — user images only (allow-listed image types via `uploads/.htaccess`); `uploads/*` is gitignored except `.htaccess`.
- `robots.txt`, `sitemap.xml`, `ads.txt`, `manifest.webmanifest`, `sw.js`.
- `docs/` — `DEPLOY.md` (full runbook), `HUMAN_TODO.md`, `BUILD_STATE.md`, `AUTOMATION.md`, `REVIEW.md`, `launch-copy.md`.
- `backups/` — local DB dumps and site archives. **Never deploy; keep outside the web root.**
- `frontend/` — Next.js 16/React 19 app (separate Vercel deploy target; never upload to PHP web root). `frontend/.vercel-deploy/` holds local Vercel helper scripts/token scratch — gitignored and eslint-ignored; never commit it.
- `.claude/`, `.hallmark/`, `.hostinger/`, `.superpowers/`, `.freebuff/` — tooling (ignore in normal work).

---

## Database (schema.sql)

Tables: `models`, `arenas`, `categories`, `votes`, `style_presets`, `vote_reasons`, `vote_feedback`, `battle_turns`, `conversations`, `battle_media`, `citations`, `agents`, `agent_steps`, `sandbox_sessions`, `sandbox_files`, `sandbox_votes`, `threads`, `thread_messages`, `rewards_members`, `rewards_ledger`, `analytics_events`, `llm_usage`, `access_codes`, `users`, `chat_usage`, `paid_orders`, `api_keys`, `api_key_usage`, `cost_guard_daily`, `cost_guard_alerts`, `supporters`, `payment_orders`, `payment_refunds`. Plus `schema_migrations`, `meta`, and the runtime-created `provider_health` table (provider circuit-breaker state; there is no separate `provider_circuit_breaker` table).

Schema changes go through `migrations/` (new dated file), applied by `migrate.php`, not by editing `schema.sql` alone.

---

## Threads & workspace

Persistent multi-turn chat. Tables `threads` + `thread_messages`. API `api/threads.php`:
- `GET ?list=1` — list threads (message count, preview).
- `GET ?id=N` — thread + messages.
- `POST {action:'create'|'log'|'title'|'delete'}`.

Core helper `includes/threads.php`: `threads_create`, `threads_list`, `threads_get`, `threads_messages`, `threads_append`, `threads_set_title`, `threads_delete`. `threads_get` returns computed `message_count` and `last_preview`; role normalization is case-insensitive (`'ASSISTANT'` → `'assistant'`).

---

## Design system (current look)

**Next.js/Vercel-style, light, modern-minimal**, implemented in `assets/lumen-apply.css` (loaded last):

- **Palette:** light paper (`#fafafa`), white surfaces, near-black ink (`#0a0a0a`), hairline neutral borders, small neutral shadows. Dark mode mirrors the system on near-black.
- **Type:** **Geist** (UI/display) + **Geist Mono** (code/readouts). Headings are Geist semibold, sentence case, tight-tracked. No serif.
- **Primary action:** near-black block button with white text; one restrained OKLCH blue for links (`--accent-2`).
- **Surfaces:** white cards with 1px edge, 8px radius, subtle hover shadow. No glass blur, no spectrum gradients, no glow.

### Layers
- `tokens.css` / `base.css` are the Hallmark scaffold; `lumen-apply.css` maps the design onto the app's tokens and overrides the legacy `polish.css` tells at runtime.
- Legacy `polish.css` features (aurora, spectrum rings, glass) stay because `tests/polish_css.js` pins them, but `lumen-apply.css` neutralizes them visually.
- `ASSET_VERSION` in `includes/shell.php` stamps CSS/JS URLs (`?v=4`); bump it when assets change.

### Sidebar collapse (desktop)
- Collapses to a 60px icon rail via `.sidebar-collapse-toggle` / `data-sidebar-collapse`.
- State = `body.sidebar-collapsed` (`lumen-apply.css`, `@media (min-width: 981px)`); `.app-main` reflows; labels hide and become hover tooltips.
- Logic in `assets/app.js` (`setSidebarCollapsed`), persisted to `localStorage['arena-sidebar-collapsed']`.
- Mobile (<981px) drawer behavior is separate.

### Theme toggle
- Light/dark chosen from `localStorage['arena-theme']` (default `system`); applied via `data-theme` on `<html>` by inline script in `includes/shell.php`. Toggle buttons use `data-theme-toggle`.

### Security / consent in the frontend
- CSP with a per-request nonce is emitted from `csp_header()` in `includes/shell.php`. Do not add a static CSP in `.htaccess`/`router.php` (browsers would intersect both).
- Ad tag (`5gvci.com`) is opt-in per page, deferred behind the consent banner, and forbidden on battle/vote/share/admin pages.
- Uploaded images are served from `uploads/` with a strict image-only `.htaccess`.

---

## Development rules (always follow)

1. **Zero build steps** for the main app. Pure PHP + Vanilla JS + CSS. No npm/Composer/webpack in the PHP app. (`frontend/` is a separate, optional Next.js tree.)
2. **PHP 8+.** Strict typing where appropriate; use `json_response()` / `json_error()`; declare helper functions **before** the first response call (response helpers call `exit`; PHP does not hoist conditionally declared functions).
3. **Environment:** secrets in `.env` (copy `.env.example`). Never commit API keys. Real environment variables win over `.env`.
4. **Routing/protection:** `.htaccess` and `router.php` must block `includes/`, `migrations/`, `tests/`, `tools/`, `storage/`, `docs/`, `scripts/`, `backups/`, `frontend/`, `browser_shots/`, dotfiles, dot-directories (except `.well-known`), `database.db*`, `*.sql`, `*.conf`, archives, `.env`, and lookalike backups. Keep both in sync; `router_decide()` is pure and tested.
5. **State-changing APIs:** call `require_proxy()` (when `CHATAIOPS_PROXY_SECRET` is set), validate input, rate-limit where applicable, use prepared statements only (no string interpolation into SQL). Admin panel was retired; admin CLI tools live in `tools/`.
6. **DB:** use `includes/db.php` helpers (`db_exec`, `db_row`, `db_all`) so both `pdo_sqlite` and `CliSqlite` work. For a health probe use `db()` inside `try/catch` (not `get_db()`, which exits with its own 500). Schema changes = new migration file, applied via `migrate.php`.
7. **Tests:** run `php tests/run.php` and `node tests/polish_css.js` after changes; for deploy checks also run `php tests/smoke.php` and `bash tests/all.sh`. Pages return 200, APIs return JSON; both mock (`local://mock`) and live modes must work.
8. **Don't break pinned tests.** `tests/polish_css.js` pins CSS structure; do not edit tests to make work pass — work with the layers instead.
9. **Never print PHP errors to users.** `includes/env.php` sets `display_errors=0` unless `CHATAIOPS_DEBUG=1`; errors go to the server error log.
10. **SQL must use prepared statements.** Never interpolate user-supplied or provider-supplied values directly into SQL strings. The standalone `includes/circuit_breaker.php` was removed on 2026-12-22 — circuit-breaker state lives in `provider_health` (see fixes below).

---

## Quick commands

- **Start server:** `php -S localhost:8000 router.php` (router is mandatory; bare `php -S` ignores `.htaccess`)
- **Init/migrate DB:** `sqlite3 database.db < schema.sql && php migrate.php`; status: `php migrate.php --status`
- **Run PHP tests:** `php tests/run.php` (923 assertions)
- **Run CSS/design checks:** `node tests/polish_css.js` (35 assertions)
- **HTTP smoke test:** `php tests/smoke.php`
- **All suites:** `bash tests/all.sh`
- **Health check (local or live):** `curl -s http://127.0.0.1:8000/api/health.php`; deep check: `?deep=1`
- **Backup DB:** `php tools/backup_db.php` (verify target is outside the web root)
- **Hallmark lint:** `node <hallmark>/scripts/sloplint.mjs assets/lumen-apply.css --genre modern-minimal --scope app`
- **Deploy dry run:** `bash scripts/deploy.sh --dry-run` (needs `scripts/deploy.conf`)

---

## What we have (complete inventory)

### Working features
- **Full battle loop:** Battle → Vote → Reveal → Elo update → Leaderboard → share page. Multi-turn follow-ups, anonymous until voted.
- **12 arenas:** Text, Code, WebDev, Copilot, Vision, Search, Document, Image, Image Edit, Video, Agent, Audio (pages exist for all; Image/Video/Audio require provider keys).
- **Mock mode** (`local://mock`): full demo with zero API keys.
- **Direct chat:** single-model named conversations. **Sidebyside:** two named models, unranked. **Max:** router-chosen best model.
- **Streaming SSE:** first-turn text battles stream tokens; fallback to blocking call if provider does not stream.
- **Leaderboard:** Elo + Bradley-Terry global + per-arena, with 95% bootstrap CI, license/price/context filters. File-cached, invalidated on each ranked vote.
- **Model explorer:** SVG scatter chart of Elo vs. usage.
- **Model detail pages:** per-model stats, recent battles, rank history.
- **Workspace:** persistent multi-model chat with threads (CRUD + title).
- **Sandbox:** coding sandbox with sessions, file storage, votes.
- **Agent arena:** tool-using autonomous agents battle blind; steps visible after vote.
- **Funding rails (Razorpay):** create-order, verify-payment, HMAC-verified webhook, supporter list, access-code redemption, supporter self-delete via secure token.
- **Accounts:** email/password register/login/logout; session cookie SameSite=Lax httpOnly; session regenerated on login.
- **Free-chat gate:** per-IP cap lifted by access code or premium account.
- **Cost guard:** `CHATAIOPS_DAILY_BUDGET_USD` cap with 50/80/100% alerts.
- **Provider health + circuit breaker:** `provider_health.php` — DB-backed (`provider_health` table, created at runtime), records failures, opens a timed cooldown per model, closes on next success; consulted by `llm_check_circuit_breaker()` in `llm.php` before every call.
- **Image uploads:** content-addressed `uploads/<sha256>.<ext>`; allow-listed extensions; vision/image-edit arenas use them.
- **Search grounding:** Tavily/Serper/Brave web search injects cited sources into the system prompt for the Search arena.
- **Analytics:** consent-gated first-party pageview beacon (path/referrer only); rate-limited.
- **SEO/meta:** `sitemap.xml` (28 static + model pages), `robots.txt`, `manifest.webmanifest`, `sw.js` (shell-only service worker), structured `<head>` per page.
- **Next.js frontend** (`frontend/`): builds clean, lint clean, nonce-based CSP per request (`frontend/proxy.ts`), API proxy with allowlist/body caps/real-IP forwarding/SSE-safe timeout/cookie passthrough.

### Security posture (what's in place)
| Layer | Status |
|---|---|
| `.htaccess` deny rules (dotfiles, DB, SQL, includes, scripts, backups, docs, frontend, archives, conf) | ✅ |
| `router.php` mirrors all `.htaccess` denials for `php -S` | ✅ |
| Nested `.htaccess` in `includes/`, `migrations/`, `tools/`, `tests/`, `uploads/` | ✅ |
| CSP nonce per request (PHP pages) | ✅ |
| Security headers: `X-Content-Type-Options`, `Referrer-Policy`, `Permissions-Policy`, `X-Frame-Options`, HSTS on HTTPS | ✅ |
| `display_errors=0` in production | ✅ |
| Rate limiting on all state-changing APIs | ✅ |
| `require_proxy()` gate on all state-changing APIs | ✅ (requires `CHATAIOPS_PROXY_SECRET` to be set) |
| Prepared statements on all DB queries | ✅ (verified 2026-12-22) |
| Razorpay HMAC-SHA256 webhook verification; fail-closed if secret unset | ✅ |
| Session cookie SameSite=Lax; session ID regenerated on login/register | ✅ |
| Password hashed with `password_hash()`; capped at 200 chars | ✅ |
| Fail-closed pricing (NULL price = unknown, never free) | ✅ |
| `api/health.php` returns real 503 when DB is down or write-locked | ✅ |
| Provider-config never exposed from `api/models.php` | ✅ |
| `tool_execute()` fail-closed (no key + not internal = refuse) | ✅ |
| API key hashing migration | ✅ (wiring partially inert — see P1 backlog) |
| Vote claim token (compare-and-swap to prevent double-vote) | ✅ |
| `uploads/` image-only allow-list; content-addressed storage | ✅ |

### Test baseline (2026-12-22)
| Suite | Command | Result |
|---|---|---|
| PHP regression | `php tests/run.php` | 923 assertions passed |
| CSS/design | `node tests/polish_css.js` | 35 assertions passed |
| HTTP smoke | `php tests/smoke.php` | 59 URLs, 0 failures |
| Provider fallback | `php tests/fallback.php` | 37 assertions passed |
| Reasoning extraction | `php tests/probe_reasoning.php` | 10 cases passed |
| SEO smoke | `node tests/seo_smoke.js` | 23 passed, 0 failed |
| `tests/all.sh` | `bash tests/all.sh` | Passes (stale `admin_health_dom.js` reference removed) |
| Next.js lint | `npm run lint` (in `frontend/`) | Clean |
| Next.js build | `npm run build` (in `frontend/`) | Succeeds (all routes compile) |

---

## What we still need to improve (deployment backlog)

### P0 — do before the first public launch

- [ ] **Hostinger deploy automation.** No credentials on this machine; every PHP change needs a manual hPanel upload. Create an hPanel API token (dashboard → My Profile → API Tokens, File Manager scope) and script the upload, or set up Hostinger Git Sync with a remote.
- [ ] **Add a git remote.** The repo has none — all history is local-only and unpushed; uncommitted edits (e.g. the About section) have no backup.
- [ ] **Deploy code only.** Follow `docs/DEPLOY.md`. Never upload `database.db`, `.env`, `uploads/` content, `backups/`, `docs/`, `tests/`, `scripts/`, `frontend/` to the PHP web root.
- [ ] **Keep `backups/` outside the web root.** The local tree has DB dumps and site archives in `backups/`; move them out and update `tools/backup_db.php`/cron so backups never land under `public_html`. Stale root-level files `database.db.pre-rebuild-20261217-013221` and `live_models.json` have been deleted from the working tree (2026-12-22).
- [ ] **Set host `.env` values:** `CHATAIOPS_BASE_URL=https://chataiopensource.com`, `CHATAIOPS_PROXY_SECRET` (and matching `BACKEND_PROXY_SECRET` on Vercel), real Razorpay keys + webhook secret, provider keys, `CHATAIOPS_SITE_URL`, and `CHATAIOPS_DB_JOURNAL=delete` if the host filesystem is NFS-backed.
- [ ] **Run exposure checks** after upload: `/.env`, `/database.db`, `/migrate.php`, `/includes/*`, `/migrations/*`, `/tests/*`, `/tools/*`, `/scripts/deploy.conf`, `/backups/*`, `/docs/*`, `/frontend/*` must all return 403/404. Confirm security headers (including HSTS on HTTPS) on a normal page.
- [ ] **Run `php migrate.php --status`** on the host; expect 0 pending.
- [ ] **Verify mock + live modes** and the full battle → vote → reveal → feedback → leaderboard loop on the live host.
- [ ] **Test Razorpay in test mode** (create order, pay with test card, webhook creates supporter, access code redeems, delete link works) before switching to live keys.
- [ ] **Verify Vercel env:** confirm `BACKEND_BASE`, `BACKEND_PROXY_SECRET`, and `NEXT_PUBLIC_AD_ZONE` are set; confirm `frontend/.env.local` is not committed.

### P1 — hardening and reliability

- [x] **`includes/circuit_breaker.php` removed (2026-12-22):** the standalone secondary breaker was deleted — it had MySQL-only `ON DUPLICATE KEY UPDATE` syntax, an unresolved `{{CIRCUIT_BREAKER_TABLE}}` placeholder, and SQL built by string interpolation. Circuit breaking is now solely `provider_health.php` + `llm_check_circuit_breaker()`; `tests/run.php` asserts the file stays gone.
- [x] **`tests/all.sh` fixed (2026-12-22):** removed stale `admin_health_dom.js` reference (was causing `bash tests/all.sh` to always exit 1); removed obsolete sqlite3-CLI guard for `probe_reasoning` and `fallback` (both suites now run unconditionally since they build their DB via PDO).
- [x] **`api/health.php` write check (2026-12-22):** now attempts `BEGIN IMMEDIATE` / `ROLLBACK` to verify SQLite write-lock acquisition; returns 503 with `database_write: "failed"` on read-only mounts or permission issues.
- [x] **`.htaccess` / `router.php` parity** for blocked paths — done and covered by regression tests.
- [x] **`api/analytics.php`:** rate limit (120/min/IP) and graceful 503 on write failure — done.
- [x] **`api/auth.php` + `includes/auth.php`:** brute-force rate limits (login 10/min, register 5/5min), `SameSite=Lax`, `session_regenerate_id(true)`, 200-char password cap — done.
- [x] **`api/supporter_delete.php`:** rate limit (30/min/IP) — done.
- [x] **`includes/env.php`:** `display_errors=0` by default — done.
- [ ] **Health monitoring:** point an uptime monitor at `/api/health.php` (without `deep=1`), alert on non-200; schedule `scripts/cron/health_check.sh` and `backup.sh`; confirm off-host backup copy and do a restore drill (`docs/HUMAN_TODO.md`).
- [ ] **`includes/api_keys.php` full wiring:** `api_key_record_call()` wiring (sha256 of full key, `hash_equals`, `api_key_daily_reset()`, UTC daily reset) is designed (see `docs/BUILD_STATE.md` P1.2) but the daily-reset and hash-verification paths have zero callers. Finish or deliberately leave disabled.
- [ ] **`tool_execute()` BYOK `web_search`:** operator env keys (Tavily/Serper/Brave) are spent for BYOK-triggered searches uncounted. Needs `internal` flag wiring or per-call key routing (see `docs/BUILD_STATE.md` P1.3).
- [ ] **Vote integrity controls:** no hashed voter ID, no per-IP daily vote cap, no repeat-pair throttle. Documented as `docs/BUILD_STATE.md` P1.4; pending.
- [ ] **`includes/migrate.php` partial-DB bootstrap:** schema bootstrap runs in a single `PDO::exec()` with no transaction wrapper; a mid-way failure leaves a partial DB that blocks future runs. Wrap in a transaction or delete the file on failure.

### P2 — product and performance improvements

- [ ] **Bradley-Terry precompute:** `bt_refresh_models()` runs synchronously on every ranked vote — O(models × votes). Move to `tools/bt_refresh.php` scheduled via cron. The tool exists; wiring it to cron is the remaining step.
- [ ] **Asset fingerprinting:** currently `?v=4` cache-busting only. Consider content-hashed filenames for `max-age=1year` on CSS/JS. No build step required — a PHP helper can compute `sha256` of the file at request time (or once at deploy) and append it as a query string.
- [ ] **SEO improvements:** `sitemap.xml` lists static pages only. Consider dynamically generating it to include model detail pages (`model.php?slug=...`) when models have ≥10 votes. Add JSON-LD (`WebSite`, `Organization`, `FAQPage`) to reference pages.
- [ ] **Accessibility audit:** keyboard focus states on new arenas (agent, audio), `aria-live` regions for streaming responses, reduced-motion behavior in CSS transitions.
- [ ] **`support.php` rewrite (P2.1):** retire old Stripe button; keep `access_codes`/`redeem`; add supporter badge + higher quota; public listing opt-in only.
- [ ] **Consent notice** at vote/email capture + deletion path. `docs/MODEL_TOS_CHECK.md` per-model terms (human gate: identify and disable models whose ToS forbid public display of outputs).
- [ ] **Leaderboard latency:** bootstrap CI (200 resamples × N models × M votes) is expensive on first post-vote load. Caching is in place; consider reducing resamples or moving CI to background refresh.

### P3 — traffic engine and ops (pending)
- 3.1 `cron/sync_models.php` (review queue, nothing auto-publishes), `cron/build_cache.php`, `cron/build_sitemap.php`; each writes a heartbeat.
- 3.2 SEO pages from verified data: `/models`, `/model/{slug}`, `/compare/{a}-vs-{b}` (indexable only when both models ≥10 votes and ≥1 head-to-head), `/calculator`, canonical tags, og/twitter images, JSON-LD.
- 3.3 Launch pages: methodology, governance, data-use note, privacy, funding report.
- 3.4 Repo docs: README, LICENSE (MIT), CONTRIBUTING, SECURITY.md.

### P4 — MCP server + OpenAPI (pending; only after P1.2–1.4 pass)
- 4.1 `mcp-server/`: Streamable HTTP, single-JSON responses; `initialize`, `tools/list`, `tools/call`. Tools: `list_models`, `leaderboard`, `battle`, `vote`, `agent_run`, `sandbox_build`, `model_route`.
- 4.2 Security: Bearer key required; per-tool permissions; per-key quotas; Origin policy; request-size + execution-time limits; JSON-RPC error codes; audit log without secrets.

---

## Changes in this pass (2026-12-22)

| File | Change | Reason |
|---|---|---|
| `includes/circuit_breaker.php` | Deleted | Broken secondary breaker (MySQL-only upsert, unresolved table placeholder, interpolated SQL); functionality consolidated into `provider_health.php` |
| `tests/all.sh` | Removed stale `admin_health_dom.js` from harness list; removed obsolete sqlite3-CLI guard for `probe_reasoning`/`fallback` | Fixes `bash tests/all.sh` always exiting 1 (open findings #5 and #6 in BUILD_STATE.md) |
| `api/health.php` | Rewritten with explicit read check, write check (`BEGIN IMMEDIATE`/`ROLLBACK` with separate try/catch), and deep check; returns 503 on `degraded` too | Write-lock detection for read-only mounts; cleaner error separation |
| `database.db.pre-rebuild-20261217-013221` | Deleted | Stale backup copy in web root (blocked by .htaccess but should not be deployed) |
| `live_models.json` | Deleted | Untracked dev artifact, documented in BUILD_STATE.md as a housekeeping item |
| `CLAUDE.md` | This update | Full inventory of what we have, what works, what is fixed, and what remains |

---

## Deployment and application inventory (runtime surfaces)

### Live hosts (verified 2026-12-22)

The brand runs on **two separate live deployments** that must be kept in sync by hand:

| Host | Backend | URL form | Deploy method |
|---|---|---|---|
| `www.chataiopensource.com` | PHP app (this repo root) | `/*.php` | Manual upload to Hostinger (hPanel File Manager / FTP). **No Hostinger credentials exist on this machine** — needs an hPanel API token (dashboard → My Profile → API Tokens) or a manual upload per change. |
| `chataiopensource.com` (non-www) | Next.js build (`frontend/`) | clean URLs (`/about`, `/leaderboard`) | `cd frontend && vercel deploy --prod --yes` — CLI is authenticated (account `khanajmalprojects-4287`, project `frontend`, linked via `frontend/.vercel/project.json`). |

Facts that matter when deploying:

- **This folder is a local working copy, not the server.** Editing `about.php` here does not change the live site. There is **no git remote** — nothing pushes anywhere automatically; commit history is local-only.
- **URL schemes differ and old links 404.** Vercel has no `/battle` (battle UI is at `/`) and no `/search-arena` (it is `/search`), and 403s every `*.php` URL. Hostinger has no clean URLs. Cross-linking between the two schemes is a known gap.
- **Vercel env vars** (dashboard-managed): `BACKEND_URL`, `API_BASE_URL`, `NEXT_PUBLIC_API_BASE_URL`, `NEXT_PUBLIC_RAZORPAY_KEY_ID`.
- `vercel build` fails locally on Windows with EPERM symlink errors in the CLI cache — platform builds still succeed; ignore the local error.
- **Every content change must land in both trees** — `*.php` (root) and `frontend/app/**/page.tsx` — then be deployed to both hosts. Working example (2026-12-22): the "AI for Business" About section, whose copy points at the real managed-install offering on `support.php` / `/support`. It is live on Vercel; the Hostinger `about.php` upload is still pending (no credentials).

- **Canonical PHP app:** the project root is the production PHP/SQLite application. Public entry points are PHP pages; JSON services live in `api/`; shared database, model, media, payment, auth, and provider code lives in `includes/`.
- **Next.js deployment:** `frontend/` is a separate Next.js 16 / React 19 application that proxies selected PHP APIs through `frontend/app/api/[...path]/route.ts`. Deploy to Vercel; never upload to the PHP web root.
- **Vercel proxy:** `BACKEND_BASE` selects the PHP origin and `BACKEND_PROXY_SECRET` must match `CHATAIOPS_PROXY_SECRET` on the PHP backend. Allowlisted endpoints only; never a catch-all.
- **Database:** SQLite WAL is the source of truth. Use `CHATAIOPS_DB_PATH` to override the default location. Keep backups outside the web root. Set `CHATAIOPS_DB_JOURNAL=delete` on NFS hosts.
- **Migrations:** initialize from `schema.sql`, then run `php migrate.php`. Verify with `php migrate.php --status`. Do not deploy schema edits only in `schema.sql`.
- **Apache:** uses root and nested `.htaccess` files. `AllowOverride All` must be set on the vhost for the deny rules to take effect. `router.php` is for `php -S` only; Apache must not publish it.

### Deployment checklist

1. Configure all required env variables at the host (never rely on a deployed `.env` with real secrets).
2. Set `CHATAIOPS_PROXY_SECRET` on PHP and matching `BACKEND_PROXY_SECRET` on Vercel.
3. Set `CHATAIOPS_SITE_URL`, `CHATAIOPS_BASE_URL`, Razorpay keys/secrets, SMTP vars, and provider keys.
4. Run `php migrate.php --status`; expect 0 pending. Run migrations against a backed-up database.
5. Verify `api/health.php` returns `{"ok":true,"status":"ok","checks":{"database":"readable","database_write":"ok",...}}`.
6. Confirm all blocked paths return 403/404 (`.env`, `database.db`, `includes/`, `migrations/`, `tools/`, `tests/`, `scripts/deploy.conf`, `backups/`, `docs/`, `frontend/`).
7. Confirm security headers on a normal page: `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, HSTS (on HTTPS).
8. Run `php tests/run.php`, `node tests/polish_css.js`, `php tests/smoke.php`, `bash tests/all.sh`, `npm run build`, `npm run lint` (from `frontend/`) before release.
9. Exercise battle, vote/reveal, streaming, uploads, leaderboards, auth/redeem, payments/webhooks, and agent arenas on staging with mock and live provider keys.
10. Test Razorpay in test mode (create order → pay → webhook → supporter created → access code redeems → delete link works) before switching to live keys.

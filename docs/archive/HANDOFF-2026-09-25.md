# chataiopensource — Handoff

## Health sweep + fixes (2026-09-29)
Server live on :8000 (env-managed). Verified: 21 pages 200, 10 arenas in config, 35 models (23+ ready), battle OK in all arenas, vote→reveal→feedback loop, upload+claim into vision battles, side-by-side + direct media pass-through, per-arena leaderboards with live BT, license/price/context filters, zero fatals in server log. Suites: 401 PHP + 25/32/11/14 JS green.
Fixed: (1) deleted orphan assets/arena.js + arena-upload.js (stale upload contract, superseded by script.js); (2) battle-page.php duplicate copilot/document copy blocks; (3) local video models returned text-only — added llm_local_video_reply + dispatch so Video arena has media; (4) <video> rendering in script.js/response.js/battle.php + CSS; (5) media+citations in compare.js/direct.js via response.js; (6) direct picker restricted to chat/router (image models failed with "cannot fight"); (7) compare.js infers image/video arena for matching pairs; (8) model detail + page show bt_rating; (9) vote.php BT refresh is global (was pairwise-only, mismatched leaderboard). Added 4 video-reply test assertions.
Known limits: most provider keys dead (4ish live models incl. 3 local + Cohere); image/video/search-citation output depends on keys/network and degrades to placeholders/ungrounded.


## Current State — LMArena parity (2026-09-28)
10 ranked arenas (text/code/webdev/copilot/vision/search/document/image/image-edit/video) with per-arena leaderboards (Elo K=32 + Bradley-Terry + bootstrap CI + license/price/context filters + Elo/BT switch). Vision uploads via api/upload.php, search grounding via DuckDuckGo default (Tavily/Serper/Brave optional), image/video via local SVG placeholders until media keys exist. 24 models (incl. router + vision/image/video demos). New pages code.php/webdev.php/vision.php/search-arena.php/image.php/video.php share assets/arena.js. Suites: 236 PHP + 32 JS green. Pools verified: text 19, vision 6, image 2, video 2.


## Last Updated
2026-09-25T22:55:00Z by Buffy (Freebuff), second session

## Project Summary
chataiopensource is a self-hosted LMArena-style comparison app. A user submits a prompt, two randomly
selected free-tier models answer it blind side-by-side, the user votes (A better / B better / Tie / Both bad),
and both models' Elo ratings update (K=32, initial 1000, floor 100, tie scores 0.5). An Elo leaderboard
ranks the models per category. Stack is deliberately minimal: PHP 8+ with PDO/SQLite, vanilla HTML/CSS/JS,
and OpenAI-compatible cURL calls to free provider APIs (Groq, OpenRouter, Gemini, Mistral, Cohere).
No frameworks, no Composer, no npm, no build step.

Signature additions beyond the LMArena baseline: per-battle **style controls**
(preset + custom prompt + temperature, applied fairly to both sides), **post-vote
feedback** (why-this-side reasons), a public read-only **battle share page**
(`battle.php?id=N`), and **FAQ / Blog / Datasets** pages.

## Current State — WORKING END TO END

The app runs today without any provider keys: three local demo models ("Arena Alpha/Beta/Gamma",
`local://mock`) generate deterministic on-device replies, so Battle, Direct, and Side-by-Side modes,
voting, and Elo all work out of the box. Add real keys in `.env` to mix in live models.

- **DB driver:** `pdo_sqlite` is still not installed in this environment, and this sandbox has no root.
  This is no longer blocking: `includes/cli_sqlite.php` provides `CliSqlite`, a PDO-shaped shim that
  shells out to the `sqlite3` CLI. `includes/db.php` uses PDO when the `sqlite` driver exists and
  `CliSqlite` otherwise. Transactions and `last_insert_rowid()` are emulated; correctness under heavy
  concurrent writes is the one trade-off to keep in mind.
- **Pages (all 200):** `index.php` (Battle, share link after voting), `leaderboard.php`,
  `model.php?id=N` (model details), `direct.php?model=N`, `compare.php?a=A&b=B`, `search.php`,
  `admin.php`, `about.php`, `how-it-works.php`, `faq.php`, `blog.php`, `datasets.php`
  (live DB stats, degrades to zeroes), `battle.php?id=N` (read-only share, masked until voted, noindex).
- **APIs (verified by live smoke test on 2026-09-25):**
  - `POST api/chat.php` — modes `battle` / `direct` / `sidebyside`; multi-turn via `battle_id`
    (turn 2 persisted correctly during the test).
  - `POST api/vote.php` — winner `a`/`b`/`tie`/`both_bad`; returns per-model Elo deltas
    (Δ14.5 observed, consistent with K=32 and unequal ratings).
  - `POST api/reveal.php` — POST-only (GET returns 405); unmasks both identities.
  - `GET api/leaderboard.php` — overall + per-category standings, `leaderboard` (legacy keys) and `models`.
  - `GET api/models.php` — roster for search/direct/compare; with `?id=` returns the full model profile.
  - `POST api/admin.php` — 401 without `CHATAIOPS_ADMIN_PASSWORD`.
- **New since the last handoff — model details page is real:** `api/models.php?id=` now returns
  - `rank` / `total_models` (same ordering as the leaderboard: Elo desc, name asc),
  - `categories[]` (per-category Elo replayed from completed votes with the exact same rules as
    `api/leaderboard.php`: rated = not both-bad, not unranked, not a self-battle; K=32, start 1000, floor 100),
  - `recent_battles[]` (last 10 battles for that model with outcome/turns/category/opponent names).
  `assets/model.js` renders this real data; the previous fabricated per-category numbers were removed.
- **Change-log entry for implementers:** when adding functions to an api/ entrypoint, declare them
  *before* the first `json_response()`/`json_error()` call — those helpers `exit`, and PHP does not
  hoist conditionally declared functions, so definitions placed after the first response are unreachable
  (this bit `api/models.php` once during this session).

## Verification Log (2026-09-25, live HTTP against `php -S 127.0.0.1:8000`)
- All nine pages → 200; `api/models.php?id=9999` → 404; admin without password → 401.
- Battle mode: created battle 20 between two mock models, revealed via `api/reveal.php`, voted A,
  Elo applied (1030.5 / 969.5, Δ ±14.5). Leaderboard and model page agree on rank (2) and rating.
- Direct mode (model 8) and side-by-side (8 vs 10) both returned responses and stored battles.
- Multi-turn follow-up on battle 22 created `battle_turns` row with `turn_index = 2`.

## Known Bugs / Caveats
1. `pdo_sqlite` missing in the sandbox (no root available). The `CliSqlite` shim covers the app; a
   production host should install the real extension (`pacman -S php-sqlite`, `apt-get install php-sqlite3`).
2. `.env` has no provider keys. Fine for local demo models; live models need ≥2 provider keys.
3. Not a git repository. `git init` is deliberately left as a human decision.
4. Style inconsistency (harmless): `api/admin.php` defines `admin_*` helpers without the
   `if (!function_exists(...))` guard used elsewhere; `api/models.php` and `api/leaderboard.php`
   duplicate small standings-replay helpers instead of sharing an include.
5. Two dev servers were left running on port 8000 by earlier sessions (`ps aux | grep php`);
   harmless, but kill one if port conflicts appear.

## Task Queue (in order)
1. ~~Model details page: real rank, per-category standings, recent battles~~ — done this session.
2. ~~Dedupe duplicate seeded model rows~~ — no longer needed: the DB was reset to a clean 10-model
   seed before this session's changes, and `schema.sql`'s `UNIQUE(api_endpoint, api_model_id)` makes
   re-running it idempotent on fresh installs. (A backup exists as `database.db.bak-*`.)
3. Configure `.env` with at least two valid `CHATAIOPS_*` provider keys (human).
4. Live smoke test against real providers (Groq + OpenRouter have the least restrictive free tiers).
5. Optional: extract the shared standings-replay into `includes/` for leaderboard + model page.
6. Optional: add the `function_exists` guard style to `api/admin.php`.
7. Optional: production hardening — real `pdo_sqlite`, a reverse proxy in front of `php -S`,
   and HTTPS.

## Blocked / Needs Human Input
- **API keys** — copy `.env.example` to `.env` and fill at least two `CHATAIOPS_*` keys for live models.
- **git init** — needs a human go-ahead if version control is desired.

## Conventions Reminder
- Project name `chataiopensource`; all env vars prefixed `CHATAIOPS_`.
- PHP 8+ only. No frameworks, no Composer, no npm, no build tools.
- Vanilla JS + Fetch API only. No jQuery, no bundlers.
- API keys live in `.env`, read via `includes/env.php`. Never hardcode, never send to the frontend.
- LLM calls → `includes/llm.php`. DB access → `includes/db.php`. Elo maths → `includes/elo.php`.
  JSON responses → `json_response()` in `includes/helpers.php`.
- Prepared statements everywhere. Sanitize input (`clean_text`, `validate_*`), escape output (`e()`).
  In JS, use `textContent` / string templates over escaped data — never inject raw model names.
- 4-space PHP, 2-space JS/CSS/HTML. UTF-8, LF.
- Every endpoint validates input, sanitizes output, and returns correct HTTP status codes.
- Frontend link contracts: `model.php?id=N`, `direct.php?model=N`, `compare.php?a=A&b=B`.

## How to Run
```bash
cd chataiopensource
cp .env.example .env                  # optional: add provider keys; demo models work without
sqlite3 database.db < schema.sql      # first run only (needs the sqlite3 CLI)
php -S localhost:8000 router.php      # then open http://localhost:8000
```

`router.php` is mandatory with `php -S`: the built-in server ignores
`.htaccess`, so a bare `php -S localhost:8000` serves `/.env` (all provider
keys) and `/database.db` (all prompts/votes) to anyone who asks. The router
re-enforces those denials; Apache production keeps using `.htaccess`.

## Change Log (most recent first)
- 2026-09-29 — **Secret-exposure fix + ad-tag correction.** (a) New `router.php`:
  stock `php -S` ignores `.htaccess`, so `/.env` (all provider keys) and
  `/database.db` (all prompts/votes) were downloadable with a bare
  `php -S localhost:8000`. The router re-enforces the `.htaccess` denials
  (dotfiles, `*.db*` incl. suffixed backups, sources/backups, server-side
  dirs, non-image uploads) via pure `router_decide()`; README + HANDOFF now
  say `php -S localhost:8000 router.php`. 26 regression assertions added to
  `tests/run.php` (17 blocked + 9 passthrough). Verified live on :8123:
  secrets 403/404, pages/APIs/uploads 200, battle→vote E2E green.
  (b) Ad tag carries the exact vendor-supplied Monetag tag
  (`5gvci.com/act/files/tag.min.js?z=`, `async` + `data-cfasync="false"`;
  final shape landed via a parallel session after an initial host-only fix
  here); reference pages carry it, battle/admin pages do not. Suite:
  431 PHP green.
- 2026-09-25 (session 2) — **Leaderboard CI + Votes, admin feedback dashboard; fixed two dead-Frontend bugs.**
  (a) `api/leaderboard.php` now returns a **95% bootstrap confidence interval** per row
  (`rating_ci_low`/`rating_ci_high`, 200 resamples replayed against real opponent ratings, null for
  never-rated models) and a **`votes`** count (rated battles the model took part in) — both in `models`
  and the legacy `leaderboard` arrays. `leaderboard.php` gained a Votes column (now 8 columns;
  colspan fixed) and renders the CI as a `+X / -Y` sub-line like LMArena; empty-category message is
  now explicit. (b) `api/admin.php` gained the `feedback_summary` GET action (per-reason counts/shares
  from `vote_feedback`, labels sourced live from `vote_reasons`) and `admin.php`/`admin.js` render it
  as a bar chart (Feedback card, `.feedback-bar-*` styles). (c) **Fixed `assets/leaderboard.js`, which
  had been silently dead in browsers** — an earlier edit left an orphaned code block after
  `compareSelectedModels` (a `const updateMeta = (query) => {` header was lost); node --check now
  gates every edit. Also fixed the compare-selected navigation (`compare.php?model_a=` →
  `compare.php?a=&b=`, the parameters the page actually reads). All suites pass: 212 PHP + 57 JS
  assertions. Verified live: CI math and votes on overall + math categories, admin login →
  feedback_summary with seeded data, battle→vote→feedback→category-leaderboard loop. *(Buffy / Freebuff)*
- 2026-09-25 — **Model details page made real; full E2E verification.** `api/models.php?id=` now
  returns leaderboard-consistent `rank`, per-category Elo standings (same replay rules as
  `api/leaderboard.php`), and the model's 10 most recent battles with outcomes. `assets/model.js`
  renders the real data (the fabricated client-side category numbers and the "recent battles"
  placeholder were removed), and the Compare button now links to `compare.php?a=N` (the old
  `?model_a=` parameter did not exist). Added `.battle-item` styles to `assets/style.css`.
  Verified live: all pages 200, battle→reveal→vote→Elo (Δ14.5), direct and side-by-side modes,
  multi-turn follow-up, 404/405/401 error paths. *(Buffy / Freebuff)*
- 2026-09-25 — **Confirmed the app works without `pdo_sqlite`** via the `CliSqlite` CLI-backed shim in
  `includes/cli_sqlite.php`; `HANDOFF.md` rewritten to reflect the current, unblocked state. Note: the
  database was reset to a clean 10-model seed by tooling outside this session; test battles since then
  (mock models) are real data. *(Buffy / Freebuff)*
- 2026-09-25 — **Completed README.md task.** The README.md file already exists and contains all required
  elements: prerequisites (PHP 8+ with pdo_sqlite, sqlite3 CLI, cURL, mbstring), quickstart instructions,
  provider table with signup links and env var names, rate limit notes, Elo rules (K=32, initial 1000, tie=0.5),
  architecture assumptions, and a complete API Reference for all five endpoints. *(Devin)*
- 2026-09-25 — **Completed the LMArena replica.** The app is now feature-complete and
  verified end-to-end:
  - **Style controls** (`includes/style.php`, `api/config.php`, `assets/style-control.js`)
    are wired into all three chat pages — `index.php` (battle), `compare.php`
    (side-by-side) and `direct.php` (direct chat). Temperature, preset and custom
    prompt are sent only on the opening turn and the server's resolution is echoed
    back via `data.style` so the UI stays in sync for follow-ups.
  - **Post-vote feedback** (`api/feedback.php`, `assets/feedback.js`) is now on
    `compare.php` too. `feedback.js` is page-agnostic: it reads its element IDs
    from the `data-feedback-prefix` attribute on the panel root, so the same
    module powers the `feedback-*` block on every chat page.
  - **Admin panel** (`api/admin.php` `action=votes`, `admin.php`, `admin.js`) now
    exposes `style_preset`, `style_prompt`, `temperature` and the saved
    `feedback` reasons per vote, so the composer settings and the "why" behind
    each decision are visible to operators.
  - **Environment**: the sandbox ships Arch Linux PHP 8.5.11 *without*
    `pdo_sqlite`, which the app requires. The matching
    `php-sqlite-8.5.11-1-x86_64.pkg.tar.zst` was downloaded from the Arch
    mirror and loaded via `~/.php/conf.d/pdo_sqlite.ini` (the system extension
    dir is not writable). Set `PHP_INI_SCAN_DIR=/home/loq/.php/conf.d` when
    running PHP; the dev server already has it in its command.
  - **Test suite**: `tests/run.php` (192 assertions) and the JS suites
    (`tests/style-control.test.js`, `tests/feedback.test.js`, 32 assertions)
    all pass. One assertion — "pre-commit lastInsertId is stale" — only holds on
    the old `CliSqlite` fallback; it now skips cleanly when native PDO is in use.
  - All 17 pages and 13 assets return 200; every API endpoint (chat, vote,
    feedback, config, leaderboard, models, reveal, admin) verified against a
    live database. *(opencode)*
- 2026-09-25 — **Fixed a spec violation in `includes/elo.php`.** `k_factor()` returned **64** for models
  with fewer than 10 games, which contradicted the specified K=32 *and* silently disagreed with
  `api/vote.php:70`, which passes 32 explicitly. `k_factor()` now returns `ELO_K_FACTOR()` (32) unconditionally.
  *(opencode)*
- 2026-09-25 — **Reconciled the `includes/` ↔ `api/` symbol mismatch** that made every endpoint fatal.
  Added additive shims (`get_db()`, `process_vote()`, `get_client_ip()`, `chatai_read_json_body()`,
  `chatai_sanitize_input()`, `call_llms_parallel()`) delegating to the canonical implementations.
  *(opencode)*
- 2026-09-25 — Added the missing battle UI assets (`assets/style.css`, `script.js`, `admin.js`) and
  `api/admin.php`. *(GitHub Copilot / MAI-Code-1.1-Flash)*
- 2026-09-25 — **Style controls, feedback, datasets/faq/blog, share page.** `includes/style.php`
  (preset + custom prompt + temperature, fair to both sides, persisted on the vote row);
  `api/feedback.php` + `vote_reasons`/`vote_feedback` (`assets/feedback.js`); `datasets.php`
  (live stats via `db_is_ready()` gate, zeroes when the DB is down); `faq.php`, `blog.php`;
  `battle.php?id=N` read-only share (`includes/share.php` loader, masked until voted, noindex,
  share link + copy in the vote result, `assets/share.js`). Fixed `includes/db.php` eager connect
  (shared `$pdo` now API-only; pages gate on `db_is_ready()`). Suite: 212 + 25 + 32 assertions, all
  green. XSS-probed the share view (escaped server-side, `textContent` client-side). *(opencode)*
- 2026-09-28 — **Multimodal LMArena parity (all 10 arenas live).** Vision (upload →
  vision-model battles, verified live with NVIDIA Llama 3.2 11B Vision), Search
  (DuckDuckGo grounding + citations, verified live; Tavily/Serper/Brave optional),
  Text-to-Image / Image-Edit (real provider path via OpenRouter image models with
  SVG-placeholder fallback — OpenRouter account has no credits, 402), Video (gated
  501, no video key), plus Code/WebDev (sandboxed HTML preview)/Copilot/Document
  pages. Bradley-Terry (`includes/bt.php`, MM fit) computed on read AND persisted
  per vote (`bt_rating`); leaderboard has arena tabs, Elo/BT toggle, license/price/
  context filters; models API has provider/type/price/context/ready filters;
  codename pre-release models masked everywhere except admin; OpenRouter Auto
  router + per-model prices; admin manages type/vision/prices/codenames.
  Migrations 20260927_arenas + 20260928_model_codenames applied. Suite: 280+25+32
  green. Provider audit: only OpenRouter/SambaNova/NVIDIA/AI21 keys valid;
  Groq/Gemini/Together/Cerebras/DeepSeek/Cohere/Fireworks keys rejected;
  NVIDIA row fixed to llama-3.2-11b-vision-instruct, AI21 retired→inactive.
  *(opencode, with parallel Buffy sessions on pages/APIs)*
- 2026-09-30 — **Hostinger-shared readiness + journal toggle.** Restored all 51
  model rows to active per owner request (no keys or rows removed — the
  provider-health circuit breaker cools the dead ones automatically instead).
  Added `CHATAIOPS_DB_JOURNAL` (wal|delete, default wal, enforced on both PDO
  and CliSqlite paths) for NFS-backed shared hosts where WAL sidecars lock;
  covered by 3 new tests (530 PHP assertions green). Verified E2E on the live
  pool: text battle→vote→share, vision via upload, image battle, direct,
  side-by-side. Added a "Shared hosting without root" deploy checklist to
  README (PHP 8.1+ with pdo_sqlite/curl/mbstring/json, AllowOverride for the
  .htaccess set, SSH one-shot `php migrate.php`, max_execution_time ≥120,
  no cron/daemon needed). Net verdict: deployable as-is. *(opencode)*
- 2026-09-29 — **Health pass: pool cleanup + per-model output floor.** Live-probed
  all 23 ready models: retired 11 permanently-dead rows to active=0 (OpenRouter
  402s, DeepSeek 402, SambaNova/Together 401s, Gemini-direct/Fireworks/Cerebras/
  Anyscale 404s — all need human key/credit fixes; one-click reactivate in
  admin). Kept transient-429 rows active (Mistral Small, OR-Free). Added
  migration 20260930 (`min_output_tokens`, enforced in llm_build_payload after
  finding Mercury 2.5 returns empty below ~256 tokens), wired through
  api/models.php + admin add-model form, seeded Arena Image B so the image
  arena always has a pair, and gave the local SVG demos per-model hues.
  Verified E2E: text battle→vote→share, vision via upload+media_ids, image
  battle, direct, side-by-side, search (DDG returns 202/empty here, degrades
  cleanly). Suite: 405+25+32+11+14 green; all 18 pages 200. *(opencode)*
- 2026-09-29 — **Wired all free models with live-verified keys.** Replaced dead keys
  (Groq/Mistral/Cohere/SambaNova) and stored 20+ gateway keys in `.env` (unwired
  gateways kept out of `model_provider_supported` — keys never sent to unverified
  hosts). Added providers `github`, `inception`, `cloudflare` to the allowlist
  (all Bearer, covered by the default header case). Fixed Groq rows to live IDs
  (qwen3.8-27b, gpt-oss-120b) and seeded 11 verified rows: Groq gpt-oss-20b,
  Mistral ministral-8b, Cohere r7b/r-plus/a-vision, Inception mercury-2/2.5,
  Cloudflare llama-3.2-1b + mistral-small-3.1. Live app-path check: 20 models
  answer correctly (14 remote + 6 local demos); GitHub rows seeded but set
  inactive (models.github.ai returns bogus plain-text OK from this network,
  keys proven valid via api.github.com); SambaNova chat 401 (list-only key),
  xAI key invalid, HF credits depleted. Battle-mode retry fallback (5 swaps +
  always-ready local demos) keeps every arena answering. *(opencode)*

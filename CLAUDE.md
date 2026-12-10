# CLAUDE.md — chataiopensource web app

This file is the canonical guide to the app: what it is, how it is built, where everything lives, how to run and test it, and how to work on it without breaking things.

---

## What the app is

`chataiopensource` is a self-hosted, LMArena-style **open-source chat model comparison app**. It lets a visitor battle two models side-by-side on a prompt (blind), then vote; ranks models per arena with Elo + Bradley-Terry; and provides leaderboards, model detail pages, direct chat, a persistent workspace, a coding sandbox, news/blog, and meta pages.

Core value loop: **Battle → Vote → Reveal → Elo update → Leaderboard**.

### The 10 arenas
Text (Battle), Code, WebDev, Copilot, Vision, Search, Document, Text-to-Image, Image Edit, Text-to-Video. Each has its own landing (`*.php`), model pool, and leaderboard ranking. Arenas are stored in the `arenas` table and driven by `includes/arena.php`.

### Ranking model
- **Elo** with K=32, starting rating 1000, floor 100.
- **Bradley-Terry** pair probabilities (`includes/bt.php`).
- Bootstrap confidence intervals on leaderboard ratings (`includes/elo.php`).
- Filters for license, price, context window, free/verified models.

---

## Tech stack

- **Backend:** PHP 8+ with PDO/SQLite (`database.db`). Fallback SQLite CLI driver `includes/cli_sqlite.php` when `pdo_sqlite` is unavailable.
- **Frontend:** Vanilla HTML5, CSS3, JavaScript. No frameworks, no Composer, no npm, no build step.
- **Storage:** SQLite via `database.db`; schema in `schema.sql`; incremental changes as migration files in `migrations/`, applied by `migrate.php`.
- **Providers:** LLM calls are abstracted in `includes/llm.php`; model calls support a mock `local://mock` mode and live provider keys from `.env`.

---

## Project layout

### Root pages (routes)
| File | Purpose |
| --- | --- |
| `index.php` | Battle Mode + main UI (the flagship screen) |
| `code.php`, `webdev.php`, `copilot.php`, `vision.php`, `search-arena.php`, `document.php`, `image.php`, `image-edit.php`, `video.php` | Arena landing pages |
| `leaderboard.php` | Global + per-arena leaderboard |
| `model.php` | Model detail page |
| `compare.php` | Side-by-side model comparison |
| `direct.php` | Direct chat with one model |
| `workspace.php` | Persistent multi-model chat (threads) |
| `sandbox.php` | Coding sandbox |
| `explorer.php` | Model explorer (SVG chart) |
| `agents.php` | Agent battles |
| `admin.php` | Admin panel |
| `blog.php`, `faq.php`, `datasets.php`, `about.php`, `how-it-works.php`, `terms.php`, `privacy.php`, `search.php` | Content/reference pages |
| `migrate.php` | Applies pending migrations |
| `router.php` | Local dev-server router (route + static file handling) |
| `.htaccess` | Apache routing/protection rules |

### `api/` — JSON endpoints
`activity.php`, `admin.php`, `agent.php`, `agent_battle.php`, `chat.php`, `config.php`, `feedback.php`, `leaderboard.php`, `models.php`, `reveal.php`, `rewards.php`, `sandbox.php`, `threads.php`, `upload.php`, `vote.php`.

Key flows:
- `chat.php` — streams a model response (mock or live).
- `vote.php` — records a vote, updates Elo, returns reveal data.
- `reveal.php` — reveals the two model identities after a vote.
- `leaderboard.php` — ratings, confidence intervals, filters.
- `models.php` — model list + metadata/filters.
- `threads.php` — workspace threads CRUD + message append (see below).
- `sandbox.php` — sandbox sessions/files/votes.
- `rewards.php` — community rewards ledger.

### `includes/` — shared logic
`db.php` (DB helper), `cli_sqlite.php` (fallback driver), `env.php`, `helpers.php`, `shell.php` (shared chrome), `arena.php`, `elo.php`, `bt.php`, `llm.php`, `style.php`, `agent.php`, `media.php`, `toolbox.php`, `websearch.php`, `imagegen.php`, `share.php`, `threads.php`, `rewards.php`, `sandbox.php`, `cache.php`, `provider_health.php`, `battle-page.php`, `migrate.php`.

### `assets/` — frontend
**JS:** `app.js` (shell: theme, sidebar, collapse, history, command search), `script.js` (battle flow), `arena.js`, `response.js`, `compare.js`, `direct.js`, `model.js`, `leaderboard.js`, `workspace.js`, `sandbox.js`, `rewards.js`, `notify.js`, `style-control.js`, `admin.js`, `feedback.js`, `search.js`, `share.js`, `model-explorer.js`, `app.js`.

**CSS (load order matters, last wins):**
1. `style.css` — base system, tokens, layout (the core stylesheet).
2. `polish.css` — legacy additive design/` layer (aurora, spectrum rings, glass). Pinned by `tests/polish_css.js` — do not strip its required features.
3. `responsive.css` — breakpoint behavior.
4. `tokens.css` + `base.css` — Hallmark scaffold (design-system tokens + baseline rules).
5. `assets/lumen-apply.css` — **the current design layer** (see Design system). Loaded last, so it is the final word.

### `tests/`
- `run.php` — PHP regression suite (633 assertions) against a throwaway SQLite DB. Exit non-zero on failure.
- `polish_css.js` — node static checks for the CSS layers (selectors, keyframes, reduced motion, focus, class drift). Run with `node`.
- Assorted `.js` DOM/behavior tests (some need a browser).

### Other
- `schema.sql` — canonical schema (seeds models, categories, arenas, votes).
- `migrations/` — dated `*.sql` (+ optional `.php`) migrations.
- `.env` — environment secrets (copy from `.env.example`; never commit).
- `.htaccess`, `router.php` — routing/protection.
- `docs/`, `HANDOFF.md`, `README.md` — documentation.
- `.claude/`, `.hallmark/` — tooling (ignore in normal work).

---

## Database (schema.sql)

Tables: `agents`, `agent_steps`, `arenas`, `battle_media`, `battle_turns`, `categories`, `citations`, `conversations`, `models`, `rewards_ledger`, `rewards_members`, `sandbox_files`, `sandbox_sessions`, `style_presets`, `thread_messages`, `threads`, `vote_feedback`, `vote_reasons`, `votes`.

Schema changes go through `migrations/` (e.g. `20261211_threads.sql`, `20261213_rewards.sql`), not by editing `schema.sql` alone.

---

## Threads & workspace

Persistent multi-turn chat. Tables `threads` + `thread_messages`. API `api/threads.php`:
- `GET ?list=1` — list threads (message count, preview).
- `GET ?id=N` — thread + messages.
- `POST {action:'create'|'log'|'title'|'delete'}`.

Core helper `includes/threads.php`: `threads_create`, `threads_list`, `threads_get`, `threads_messages`, `threads_append`, `threads_set_title`, `threads_delete`. Note `threads_get` returns computed `message_count` and `last_preview`; role normalization is case-insensitive (`'ASSISTANT'` → `'assistant'`).

---

## Design system (the current look)

The app's current visual identity is a **Next.js/Vercel-style, light, modern-minimal system**, implemented in `assets/lumen-apply.css` (loaded last):

- **Palette:** light paper (`#fafafa`), white surfaces, near-black ink (`#0a0a0a`), hairline neutral borders, small neutral shadows. Dark mode mirrors the same system on near-black.
- **Type:** **Geist** (UI/display) + **Geist Mono** (code/readouts) — Vercel's own face. Headings are Geist semibold, sentence case, tight-tracked. No serif in the current look.
- **Primary action:** near-black block button with white text; one restrained OKLCH blue reserved for links (`--accent-2`).
- **Surfaces:** white cards with a 1px edge, small radius (8px), subtle shadow on hover. No glass blur, no spectrum gradients, no glow.

### Layers
- `tokens.css` / `base.css` are the Hallmark scaffold; `lumen-apply.css` maps the design onto the app's own token names and overrides the legacy `polish.css` tells at runtime.
- Legacy `polish.css` features (aurora background, spectrum ring keyframes, glass) still exist because `tests/polish_css.js` pins them, but they are neutralized visually by `lumen-apply.css`.

### Sidebar collapse (desktop)
- The sidebar collapses to a 60px icon rail via the chevron button (`.sidebar-collapse-toggle`, `data-sidebar-collapse`) in the sidebar header.
- Toggle state = `body.sidebar-collapsed` (CSS in `lumen-apply.css`, `@media (min-width: 981px)`). The `.app-main` margin/width reflow accordingly; labels hide and become hover tooltips.
- Logic in `assets/app.js` (`setSidebarCollapsed`), bound directly on the button, persisted to `localStorage['arena-sidebar-collapsed']`.
- Mobile (<981px) drawer behavior is separate and unaffected.

### Theme toggle
- Light/dark chosen from `localStorage['arena-theme']` (default `system`); applied via `data-theme` on `<html>` by inline ` in `includes/shell.php`. Toggle buttons use `data-theme-toggle`.

---

## Development rules (always follow)

1. **Zero build steps.** Pure PHP + Vanilla JS + CSS. No npm/Composer/webpack/React/Vue.
2. **PHP 8+.** Strict typing where appropriate; use `json_response()` / `json_error()`; declare helper functions **before** the first response call (response helpers call `exit`; PHP does not hoist conditionally declared functions).
3. **Environment:** secrets in `.env` (copy `.env.example`). Never commit API keys.
4. **Routing/protection:** `.htaccess` / `router.php` must block `includes/`, `migrations/`, `tests/`, `tools/`, `uploads/`, `database.db`, `.env`.
5. **Admin:** `api/admin.php` requires `CHATAIOPS_ADMIN_PASSWORD` / session verification.
6. **DB:** use `includes/db.php` helpers (`db_exec`, `db_row`, `db_all`) so both `pdo_sqlite` and `CliSqlite` work. Schema changes = new migration file, applied via `migrate.php`.
7. **Tests:** run `php tests/run.php` and `node tests/polish_css.js` after changes; pages return 200, APIs return JSON; both mock (`local://mock`) and live modes work.
8. **Don't break the pinned tests.** `tests/polish_css.js` asserts the CSS layers' structure; do not edit tests to make work pass — work with the layers instead.

---

## Quick commands

- **Start server:** `php -S localhost:8000 router.php`
- **Init/migrate DB:** `sqlite3 database.db < schema.sql && php migrate.php`
- **Run PHP tests:** `php tests/run.php`
- **Run CSS/design checks:** `node tests/polish_css.js`
- **Hallmark lint (design layer):** `node <hallmark>/scripts/sloplint.mjs assets/lumen-apply.css --genre modern-minimal --scope app`

---

## About this session's work (history)

- Redesigned the app to a Hallmark theme (initially Lumen, then pivoted at the user's request to a **Next.js/Vercel-style modern-minimal look**).
- Added **animation/hue effects** (earlier), then a full **design-system redesign**, a **collapsible sidebar**, and **Merriweather → Geist** font change (Merriweather was later removed in favor of Geist for the Next.js look).
- All current design decisions live in `assets/lumen-apply.css` + `tokens.css` + `base.css`; wiring is in `includes/shell.php` and `assets/app.js`.

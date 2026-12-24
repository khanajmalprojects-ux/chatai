# chataiopensource

A minimal, self-hosted LMArena-style comparison app with 12 arenas: Text, Code, WebDev, Copilot, Vision, Search, Document, Text-to-Image, Image Edit, Text-to-Video, Agent, and Audio. Submit a prompt, see two randomly selected models answer it blind side-by-side, and vote for the best response (A better, B better, Tie, or Both bad). Models are ranked per arena on Elo (K=32) and Bradley-Terry leaderboards with bootstrap confidence intervals.

## Prerequisites

- **PHP 8+** with the `mbstring` extension.
- **SQLite3 CLI** (`sqlite3`) for database initialization and migrations.
- **cURL** (PHP extension) for calling external provider APIs.

> **`pdo_sqlite` is optional.** `includes/db.php` prefers it when present, but this
> app also ships `includes/cli_sqlite.php`, a thin wrapper that shells out to the
> `sqlite3` binary. It exists because plenty of shared hosts ship PHP without the
> extension, and it means the app runs unmodified there. The wrapper is the live
> code path on any host that lacks `pdo_sqlite`, so behaviour is the same either
> way — with one caveat worth knowing: it buffers writes until commit, so
> `rowCount()` and `RETURNING` on writes are unusable inside a transaction. Use
> the `db_exec()` / `db_row()` / `db_all()` helpers rather than reaching for
> `PDO` directly, and the difference stays invisible.

## Quickstart

1. **Clone or download** this repository and enter the directory:
   ```bash
   cd chataiopensource
   ```
2. **Configure environment variables:**
   ```bash
   cp .env.example .env
   ```
   Built-in local demo models work without provider keys. Add keys for the
   providers you want to include in the live model pool.

3. **Initialize the database and apply every migration:**
   ```bash
   sqlite3 database.db < schema.sql
   php migrate.php
   ```
   `schema.sql` alone gives you an empty arena. `php migrate.php` is what adds the
   arenas, style control, vote tokens, codenames and the verified free models, and
   it is not optional. It is idempotent and safe to re-run; `--status` lists what
   has been applied.

4. **Start the local server:**
   ```bash
   php -S localhost:8000 router.php
   ```
   `router.php` is required: the stock `php -S` ignores `.htaccess`, so without
   the router `/.env` (every provider key) and `/database.db` (every prompt)
   are served to anyone who asks. The router enforces the same denials as
   `.htaccess`. Production Apache keeps using `.htaccess`; the router is only
   for `php -S`.

   Under Apache the denials come from a **nested** set of `.htaccess` files rather
   than one at the root: the root file covers `/.env` and `/database.db`, and
   `includes/`, `migrations/`, `tests/`, `tools/` and `uploads/` each carry their
   own. A root-only rule does not reach inside a subdirectory, so a page that
   fetches `/migrations/…` or `/tests/run.php` would be served as source. If you
   add a new directory with anything sensitive in it, give it an `.htaccess` too —
   the pattern is one `Require all denied` per directory.
5. Open `http://localhost:8000` in your browser.

## Repository layout

Public PHP entry pages stay at the repository root because their filenames
define the site's routes. Supporting code is grouped by responsibility:

```text
api/          JSON endpoints called by the browser
assets/       browser JavaScript, stylesheets, and icons
includes/     shared PHP logic and page chrome
migrations/   versioned database changes
scripts/      deployment and scheduled-job scripts
tests/        PHP and JavaScript regression/smoke suites
tools/        CLI maintenance and operator tools
docs/         deployment, operations, and archived project notes
uploads/      runtime user images; never commit or overwrite on deploy
```

`index.php` is the battle page. `.htaccess` protects PHP source directories
and maps clean page URLs to their root PHP files. `router.php` applies the same
protection for local `php -S` runs.

## Arenas

| Arena | Page | Modality | Notes |
|-------|------|----------|-------|
| Text | `index.php` | text | Blind battle, categories overall/coding/math/… |
| Code | `code.php` | text | Forces `coding` category |
| WebDev | `webdev.php` | text | Interface-building prompts |
| Copilot | `copilot.php` | text | Multi-turn pair programming, follow-up driven |
| Vision | `vision.php` | vision | Image upload (`api/upload.php`, 2 MB default), vision payload |
| Search | `search-arena.php` | text | DuckDuckGo free default; Tavily/Serper/Brave via env; citations stored + cited [1], [2] |
| Document | `document.php` | text | Long-document understanding |
| Text-to-Image | `image.php` | image | Local SVG generator today; provider images via OpenAI-shape responses |
| Image Edit | `image-edit` arena | image | Same pipeline, upload-backed |
| Video | `video.php` | video | Local SVG placeholder today; provider video URLs via `battle_media` |

Leaderboards are per arena (`GET api/leaderboard.php?arena=…`) with Elo + Bradley-Terry (`bt_rating`), 95% bootstrap CI, and `license` / `max_price` / `min_context` filters plus an Elo/BT view switch.

## Supported Providers & Models

You need keys for at least two providers to run a battle. A model only enters the
rotation once its key env var is non-empty, so leaving one blank simply removes its
provider from the pool rather than breaking anything.

The models below were each confirmed to return a real chat completion against this
deployment, not merely to appear in a provider's `/models` catalogue. That
distinction is not pedantic: HuggingFace's router advertised 134 models and would
have served most of them a `402`, and OpenRouter's free tier includes a
content-safety classifier and an audio generator that both answer a chat request
without being useful arena participants. `migrations/20260930_verified_free_models.sql`
lists what was excluded and why.

| Provider | Registered models | API Key Env Var | Signup Link |
|----------|-------------------|-----------------|-------------|
| **OpenRouter** | 12 chat + 1 router (the `:free` tier: Nemotron 3 Super/Ultra/Lightning, Nemotron 3 Nano Omni, LFM 2.5, Ling 3.0, Laguna S/XS 2.1, North Mini Code, Dots 3 Note, Space Bunny Alpha) | `CHATAIOPS_OPENROUTER_API_KEY` | [openrouter.ai](https://openrouter.ai) |
| **Groq** | GPT-OSS 120B, GPT-OSS 20B, Qwen 3.8 27B, ALLaM 2 7B | `CHATAIOPS_GROQ_API_KEY` | [console.groq.com](https://console.groq.com) |
| **Cohere** | Command R / R+ / R7B, Command A Vision | `CHATAIOPS_COHERE_API_KEY` | [dashboard.cohere.com](https://dashboard.cohere.com) |
| **Mistral** | Ministral 8B, Mistral Small | `CHATAIOPS_MISTRAL_API_KEY` | [console.mistral.ai](https://console.mistral.ai) |
| **Inception** | Mercury 2, Mercury 2.5 | `CHATAIOPS_INCEPTION_API_KEY` | [inceptionlabs.ai](https://inceptionlabs.ai) |
| **NVIDIA** | Llama 3.2 11B Vision | `CHATAIOPS_NVIDIA_API_KEY` | [build.nvidia.com](https://build.nvidia.com) |
| **Cloudflare** | Llama 3.2 1B, Mistral Small 3.1 | `CHATAIOPS_CLOUDFLARE_API_KEY` + `CHATAIOPS_CLOUDFLARE_ACCOUNT_ID` | [dash.cloudflare.com](https://dash.cloudflare.com) |
| **Local** | 7 built-in demo/image/video generators — no key, no network | — | — |

Env vars for other providers (Gemini, DeepSeek, Together, Fireworks, Cerebras,
AI21, Anyscale, xAI, HuggingFace) are documented in `.env.example`; add a row to
`models` to use them. Keys are optional everywhere — an unset key just means that
provider contributes nothing.

> **On the price columns.** They carry each model's **list price as published by the
> provider**, not what this deployment happens to spend. That distinction is real:
> Groq serves these models on a free rate-limited tier here while still publishing
> a per-token price, and the leaderboard's price filter exists to help someone
> decide where to send their money. Only the OpenRouter `:free` tier is forced to a
> true zero, because that tier genuinely is zero. Writing `0.00` into the Groq rows
> would have made "Free only" return models that stop being free the moment the key
> is a paid one.

### Provider health, cooldowns and fallback

Free tiers fail constantly, so the app treats provider failure as a normal state
rather than an exception. Every call records its outcome in a `provider_health`
table, and that state drives a circuit breaker:

- **Retryable failures** (transport error, 408, 425, 429, 5xx, 520–524, 529, and
  the 200-with-an-error-body that several providers send) put a model into
  **cooldown**. Cooldowns grow with consecutive failures — 30 s for a transport
  error, 60 s for a 429, 900 s for a 401/403, 1800 s for a 402, capped at one
  hour — and a single success closes the circuit immediately.
- **Non-retryable failures** (400, 401, 402, 403) are not retried at all. A 400
  means the prompt is the problem and a 401 means the key is wrong; cycling the
  whole pool five times over either just turns one honest error into five slow
  ones.
- **Blind battles substitute.** If a model fails for a reason another model could
  survive, the battle swaps in a healthy one and tells the client it did
  (`substituted: true`). `direct`, `sidebyside` and `max` never substitute: they
  answer with the model that was chosen or fail honestly.
- **Substitution prefers a different provider.** The same exhausted account fails
  identically, and a router is never substituted in because that would put a
  routing layer on the leaderboard as if it were a model.
- **A half-empty battle is not votable.** When one side never answers, the client
  disables the vote buttons and says why. "A is better" on a turn where B hit a
  rate limit measures nothing, and "both bad" is a lie about a model that merely
  ran out of quota — those votes would otherwise land in the leaderboard as real
  signal.

Provider health and model maintenance are handled by CLI tools in `tools/`.

### Modes

| Mode | Behaviour | Substitutes on failure? |
|------|-----------|--------------------------|
| `battle` | Two models, identities hidden until you vote | Yes |
| `sidebyside` | Two named models, multi-turn | No |
| `direct` | One named model | No |
| `max` | Routes through a **router** model rather than a fixed one | No |

`max` exists because the best available model changes faster than a config file.
It requires a row with `model_type = 'router'`; the picker prefers a router that
is not in cooldown, since Max deliberately refuses to substitute and a rating
cannot express "this account has no credit" the way a circuit breaker can. The
shipped router is `openrouter/free`, which routes over the free tier — the
pre-existing `openrouter/auto` is a paid model and answers `402` on an account
with no credits.

## Elo Rating System

Models are ranked using an Elo rating system with the following rules:
- **Initial Rating:** All models start at `1000`.
- **K-Factor:** A constant `K=32` is used for all matches regardless of match history.
- **Scoring:** Win = 1.0, Loss = 0.0, Tie = 0.5.
- **Confidence intervals:** The leaderboard shows a 95% bootstrap confidence interval
  (200 resamples over each model's decided battles, replayed against opponent ratings)
  rendered as `+X / -Y` under the rating — models with no rated battles show no CI.
- **Categories:** Votes can be tagged with a category (coding, math, reasoning, …).
  Category leaderboards replay that category's rated votes from scratch; the special
  `unranked` category (side-by-side/direct chats) never affects ratings.

## Style Control & Vote Feedback

- **Style Control:** Pick a preset (Concise, ELI5, …) or write your own style prompt in the
  composer; both models receive the same system prompt and the choice is stored on the vote
  row (`style_preset`, `style_prompt`) so future analytics can compare like-for-like.
- **Vote feedback:** After voting you can tag reasons (e.g. "More coherent", "Fewer made-up
  facts"). Reason choices come from the `vote_reasons` table and are stored against the voted battle.

## Frontend assets

Public pages render through PHP. `includes/shell.php` calls `arena_head()` and
loads stylesheets in this order: `assets/style.css`, `assets/polish.css`,
`assets/responsive.css`, `assets/tokens.css`, `assets/base.css`, and
`assets/lumen-apply.css`. The last sheet contains the current visual theme.
Shared browser behavior lives in `assets/app.js`; page-specific scripts also
live in `assets/`.

The CSS suites check stylesheet wiring, reduced-motion behavior, responsive
breakpoints, and dead selectors after class changes.

## Site chrome

- **Head:** every page gets a favicon (`assets/favicon.svg`), light/dark
  `theme-color` metas, and Open Graph + Twitter summary tags built from the
  page's own title and description.
- **Unknown URLs** render a branded `404.html` (with arena links, noindex) on
  both Apache (`ErrorDocument 404`) and the dev server (`router.php`), instead
  of the server default — or, on this PHP build, the homepage with a 200.
  Unknown `/api/*` routes answer JSON, which is the only thing an API client
  can use. `tests/run.php` pins the mapping.
- **`robots.txt` / `sitemap.xml`** are static files covering the 21 public
  pages (share links and admin excluded). The sitemap uses the
  `chataiopensource.com` branding domain — replace it if you deploy elsewhere.
- **Security headers** (`nosniff`, `Referrer-Policy`, `Permissions-Policy`,
  `SAMEORIGIN`) ship from `.htaccess` in production and from `router.php` on
  the dev server, so header behaviour is verifiable before deploy. Public
  assets cache for a week via `mod_expires`; pages, APIs and uploads never do.

## Long context

Prompts are capped per arena by `prompt_limit_for_arena()`: **8,000** characters
everywhere, **60,000** in the Document arena (the long-context arena, whose
models carry 128k–1M context). One function feeds all three enforcements — the
`maxlength` the composers render, the cap `api/chat.php` sanitises with, and
the limits `api/config.php` publishes — so they cannot disagree, and the
character counters read the rendered `maxlength` instead of a hardcoded 4000.

Follow-up turns resend history, which grows without bound, so the payload is
windowed by `battle_history_window()`: the newest turns that fit in ~24k
characters and 20 turns, cut only at turn boundaries, never starting mid-answer,
and never dropping a single over-budget turn (a truncated question is worse than
an expensive one). The database keeps the full conversation; only what is sent
to providers is bounded.

## Support, $1 unlimited gift and AI proxy

`support.php` offers a $1 (₹83) donation through Razorpay. It is a voluntary,
non-refundable thank-you gift, not a paid service or subscription, and gives 30
days of unlimited AI with no auto-renewal (`CHATAIOPS_PASS_DAYS`, default 30).
Razorpay activates access at once and issues an access code that lifts the
free-chat limit and authenticates the OpenAI-compatible proxy:

- `POST /v1/chat/completions` (rewritten to `api/proxy.php`) with
  `Authorization: Bearer <access code>` forwards a chat completion request to a
  ready free text model. Streaming is not supported.
- `GET /api/proxy.php` with the same header returns the expiry and the
  available models.
- Tokens are unlimited while access is active; abusive use is rate limited
  (120 requests/minute per code). Lifetime codes and expired 30-day codes are
  refused.

The lifetime pass (`purpose=unlock`) and one-time donations use the same
Razorpay rail. `api/verify-payment.php` and `api/donation_webhook.php` are
idempotent per order. Configure `CHATAIOPS_MONTHLY_PRICE_PAISE` (default 8300
paise ≈ ₹83), `CHATAIOPS_MONTHLY_LABEL`, `CHATAIOPS_PASS_DAYS`, and
`CHATAIOPS_PROXY_MODEL` in `.env`; see `.env.example`.

## Tests

```bash
tests/all.sh          # everything (PHP + JS)
```

Core suites include:

| Suite | Covers |
|-------|--------|
| `php tests/run.php` | .env parser, sanitisation, Elo maths, style resolution, migrations, data access, router hardening (incl. branded 404s), ad-tag scoping, arena prompt caps, history windowing |
| `php tests/probe_reasoning.php` | response extraction from reasoning models |
| `php tests/fallback.php` | provider failure, cooldowns, circuit breaker, model substitution |
| `tests/style-control.test.js` | the composer module |
| `tests/feedback.test.js` | the post-vote feedback panel |
| `tests/leaderboard_dom.js` | the leaderboard render, against a bundled fixture |
| `tests/direct_dom.js` | the `max` / router path in Direct Chat |
| `tests/vote_gate_dom.js` | whether a half-empty battle turn is allowed to be voted on |
| `tests/polish_css.js` | `assets/polish.css`: wiring, motion gating, accessibility escape hatches, and dead selectors |
| `tests/responsive_css.js` | `assets/responsive.css`: viewport floor, touch targets, hover on touch, short landscape, and the same dead-selector guard |

The focused PHP suites and JS harnesses are separate files for a reason.
`tests/run.php` cannot hold everything: the reasoning and fallback suites need to
build their own throwaway database, and the JS harnesses have to *execute* the real
client module against a DOM stub. `node --check` only parses, so it cannot catch a
guard that reads state the page never set — which is the class of bug that actually
bites in the client.

The JS suites are skipped when `node` is absent, with a printed notice rather
than a silent pass. The PHP provider suites use PDO when available and the
SQLite CLI fallback otherwise.

`tests/run.php` and the other PHP suites use a throwaway database. One caveat worth
knowing: the ad-scoping assertions `include` real page files into an output buffer,
and those pages open the **live** `database.db` rather than the throwaway one. The
assertions are read-only, but it is the reason `database.db` is backed up before
running the suite against a deployment you care about.

### On test quality

Every new harness in this repo has been validated by reintroducing the bug it
targets and confirming the suite goes red. That is the only way to know a test is
not passing for an incidental reason, and it caught three real problems:

- the keyless-model assertion in `tests/fallback.php` passed while testing the wrong
  layer, because the keyless model was also passed in as the model that "just
  failed" and so was excluded twice over;
- the ad-scoping checks originally matched against source formatting, where the page
  key is not the filename — they asserted the right thing about the wrong string.

`tests/polish_css.js` is the clearest example of why this matters. It took four
rounds, and the failures were all in the *test*:

- the reduced-motion helper sliced up to the first `}`, so it read a later rule's
  `animation: none` as proof about the aurora and passed while the aurora drifted;
- five checks searched the whole sheet for a property that appears twice
  (`--sp-red`, `initial-value`, `syntax`), so a deleted declaration was satisfied
  by the other one;
- the "every loop is gated" check walked up the line list for the nearest
  `prefers-reduced-motion`, which found an unrelated media query further up the file
  and excused an un-gated animation;
- a prose comment that wrapped across a line was parsed as an animation named `as`.

Fixing those found two genuine bugs in the stylesheet, not just in the harness: the
three aurora drifts and the spinner were running with no motion guard at all. 45
deliberate mutations were used as negative controls; all are now caught.

If you add a test here, break the code on purpose first and watch it fail.


## Blind battles and the ad tag

A blind battle must not reveal which model produced which column. Not the name,
not the provider, not even the model id — `api/models.php` maps id to name, so
leaking the id is the same leak with one extra step. Demo and local models get no
exemption. Reveal happens only after a vote, and voting authenticates with
`battle_id`, so no client has a legitimate need for the ids beforehand.

This invariant is why the third-party ad tag is **opt-in per page** rather than
site-wide. `arena_head()` takes a `bool $ads = false` seventh argument, and a new
page defaults to no third-party JavaScript. That is a security default, not a style
preference: a script in `<head>` can hook `fetch` and `XMLHttpRequest`, so on a
battle page it could read the response text that a whole hardening pass spent
keeping model-identifying, and rewrite the rendered columns right before somebody
votes. Corrupted vote data is a worse outcome for this app than no revenue at all.

There is one tag now, scoped to the read-only reference pages:

- The **5gvci tag** (zone 11916272) is present only on the read-only reference
  pages — `about`, `blog`, `faq`, `datasets`, `how-it-works`, `leaderboard`,
  `search`, `privacy`, `terms` and `model` — and absent from all 14 pages that
  render a model response or share a conversation.

A second tag that used to load on **every** page was removed. It broke the
invariant the paragraph above exists to protect: a script in `<head>` can hook
`fetch` and `XMLHttpRequest`, so on a battle page it could read the response
text that a whole hardening pass spent keeping model-identifying, and rewrite
the rendered columns right before somebody votes. Corrupted vote data is a
worse outcome for this app than no revenue at all.

`tests/run.php` renders every page into a buffer and asserts on the emitted
HTML, so the tag cannot silently shrink or spread: the assertions check both
its presence on the ten reference pages and its absence from battle pages.

Details of the tag:

- The zone id is **validated, not escaped**. Any character outside `[A-Za-z0-9_-]`
  makes the emitter output nothing at all. Escaping would still emit a live
  script tag pointing at whatever the value encodes, so refusing to emit is the
  only safe answer. `CHATAIOPS_AD_ZONE=0` switches the tag off site-wide.
- The suite pins the **entire** tag, not just the domain. A domain-only assertion
  passes just as happily for a broken loader path, and that is exactly the drift it
  is there to catch — the emitted URL once diverged from the supplied one while the
  domain check stayed green.

## Architecture Assumptions

- **Zero Dependencies:** No frameworks, no Composer, no npm, no build steps.
- **Pure Vanilla Stack:** Uses PHP 8 with SQLite on the backend (via `pdo_sqlite`
  when available, otherwise the bundled `cli_sqlite.php` shim) and vanilla
  HTML/CSS/JS (Fetch API) on the frontend.
- **Security:** API keys remain strictly on the backend (`.env`) and are never
  exposed to the frontend. Database queries use prepared statements. Model and API
  data is rendered with DOM APIs, never `innerHTML`. The one place that does build
  markup from provider text is treated as untrusted input and rendered through
  safe text APIs.
- **Concurrency:** This app uses SQLite. While fine for light usage or a
  self-hosted instance, high concurrency setups might require adjusting SQLite busy
  timeouts or moving to a different database. Note that provider health is
  deliberately a **table** rather than in-memory state: a battle is two HTTP
  requests with up to 30-second round-trips, so in-memory cooldowns would not
  survive the request, and an FPM restart must not reset them.

## Before you deploy this

- **Rotate any provider key that has been pasted into a chat log, issue tracker or
  commit.** They are compromised by having been shared, regardless of how the
  deployment itself is configured.
- **Do not commit `.env`.** It lives in the web root, which is why `.htaccess`
  denies it; the bundled router enforces the same denial for `php -S`.

### Shared hosting (Hostinger, no shell, no KVM)

Nothing in the app needs root, a daemon, Node, Composer or cron, so shared
hosting works. The constraints that matter, checked against this codebase:

- **PHP 8.1–8.3.** Set the highest available in hPanel. The code uses no
  post-8.1 syntax, short tags, or removed interpolations. `php -S` and
  `router.php` are dev-only; production runs on LiteSpeed + `.htaccess`, which
  covers the same denials, the branded 404, the security headers and the asset
  cache policy (guarded by `<IfModule>`, so a missing module degrades to
  working, not to a 500).
- **SQLite backend: `pdo_sqlite` must be enabled.** The app prefers it and
  falls back to the `sqlite3` CLI via `proc_open` — but shared hosting has no
  `sqlite3` binary, so the fallback cannot save you. Confirm in hPanel →
  PHP Configuration → extensions that `pdo_sqlite` (or `sqlite3`) is on before
  uploading. If neither exists, the app answers 500 with an actionable message
  instead of failing halfway.
- **Upload a built database, not migrations.** `migrate.php` is CLI-only (403
  over HTTP) and shared plans may have no SSH, so build
  `database.db` locally with `php migrate.php` and upload the file. Ship it
  with zero battles: truncate `votes`, `battle_turns`, `conversations`,
  `battle_media`, `citations`, `vote_feedback` and `provider_health`, reset
  model ratings, and `VACUUM`. Never upload `-wal`/`-shm` sidecars.
- **Upload the dotfiles.** `.env`, `.htaccess` and `uploads/.htaccess` are
  hidden; FTP clients skip them unless configured to show hidden files. Without
  `.htaccess`, `/.env` and `/database.db` are public.
- **Set `CHATAIOPS_SITE_URL` to the real `https://` domain.** It is sent as the
  OpenRouter referer; the `localhost` default identifies the deployment to no
  one.
- **Timeouts.** Battles call two providers in parallel. `CHATAIOPS_LLM_TIMEOUT`
  defaults to 45s; if the plan caps `max_execution_time` at 30s (raise it in
  hPanel if you can), lower the LLM timeout to ~25s so a slow provider fails
  into the fallback instead of dying with the PHP worker.
- **ModSecurity.** It is on by default and its SQL-injection rules can 403
  `api/chat.php` when a prompt contains SQL — which the Code arena does on
  purpose. If code battles fail while text battles work, exclude the domain in
  hPanel rather than debugging the app.
- **Uploads.** `uploads/` must be writable by PHP (battles with images fail
  otherwise). Uploaded files are content-addressed and immutable, so they cache
  for a year; nothing else server-side caches, and nothing dynamic (pages,
  APIs, leaderboard) may.

### Shared hosting without root (e.g. Hostinger, no KVM)

No root, no compiler and no process manager are required. All of this was
checked against the constraints of a typical shared Apache + PHP setup:

- **PHP 8.1+** with the `pdo_sqlite`, `curl`, `mbstring` and `json` extensions.
  Enable them in the host's PHP configuration panel; the app picks native PDO
  automatically. Without `pdo_sqlite` it falls back to shelling out to a
  `sqlite3` binary, which shared hosts do not install — and `proc_open` is
  commonly on the disabled-functions list — so `pdo_sqlite` is effectively
  mandatory. If the app cannot open the database it fails loudly with an
  actionable message rather than serving half-broken pages.
- **Apache with `AllowOverride`** so the root and nested `.htaccess` files take
  effect (they deny `.env`, `*.db`, `includes/`, `migrations/`, `tools/` and
  `tests/`). No `mod_rewrite` rules are required for the app to function.
- **Upload** the project directory as-is (or its contents into `public_html`),
  copy `.env.example` to `.env`, fill in keys, then run `php migrate.php`
  once over SSH to create `database.db`. The web root directory must be
  writable by PHP so SQLite can create the database and its sidecars.
- **Execution time:** a battle fans out to two providers with a
  `CHATAIOPS_LLM_TIMEOUT`-second cap each (default 30). Raise the host's
  `max_execution_time` to at least 120, or lower the timeout toward 20, so a
  slow provider cannot get a request killed mid-battle. The retry fallback
  swaps a timed-out model for a ready one automatically.
- **SQLite locking:** if the error log shows "database is locked", set
  `CHATAIOPS_DB_JOURNAL=delete` in `.env` (see above).
- **No cron, queue or daemon needed.** Ratings refit inline on every vote;
  nothing runs in the background.

## API Reference

### 1. `POST api/chat.php`
Submits a prompt and returns responses from two randomly selected available models.
- **Request Body (JSON):**
  ```json
  {
    "prompt": "Write a haiku about code.",
    "arena": "text",
    "mode": "battle",
    "style": { "preset": "concise" },
    "media_ids": []
  }
  ```
  Only `prompt` is required. `arena` defaults to `text`, `mode` to `battle`.
- **Response (200 OK):**
  ```json
  {
    "battle_id": 1,
    "prompt": "Write a haiku about code.",
    "turn": { "response_a": "...", "response_b": "...", "ms_a": 812, "ms_b": 934 },
    "substituted": false,
    "failed": false,
    "degraded": false,
    "retry_after": 0
  }
  ```
  In `battle` mode the response text is under `turn.response_a` / `turn.response_b`
  and the top-level `model_a` / `model_b` objects carry **no** identity fields — no
  name, provider, org or id. `model_a_id` / `model_b_id` are added only once the
  battle is revealed. Other modes name their models directly.

  The four status flags are load-bearing and were each wrong at some point during
  development, so they are worth stating precisely:

  | Field | Meaning |
  |-------|---------|
  | `substituted` | A model was swapped for a healthy one after a retryable failure. **Computed after the retry loop**, not before — computing it earlier silently withheld every substitution from the client, which is the exact opposite of what the flag is for. |
  | `failed` | Either side did not produce an answer. This used to test side A only, so a battle where B died and A answered was reported as a clean success with one empty column. |
  | `degraded` | Same condition as `failed`, surfaced separately so the client can disable voting rather than let a visitor rank a half-empty battle. |
  | `retry_after` | Seconds until the failed models are worth retrying, from the provider circuit breaker. `0` means retry now. Lets the client say "try again shortly" instead of showing an unexplained failure. |

- **Status Codes:** `200 OK`, `400 Bad Request` (empty or too long prompt), `405 Method Not Allowed`, `500 Internal Server Error` (not enough active models).

### 2. `POST api/vote.php`
Records a vote for a given battle and updates the Elo ratings.
- **Request Body (JSON):**
  ```json
  {
    "battle_id": 1,
    "vote": "a"  // "a", "b", or "tie"
  }
  ```
- **Response (200 OK):**
  ```json
  {
    "success": true,
    "model_a": {
      "name": "Llama 3 8B Instruct",
      "provider": "Groq",
      "elo_diff": 16.0,
      "new_elo": 1016.0
    },
    "model_b": {
      "name": "Mistral Small",
      "provider": "Mistral",
      "elo_diff": -16.0,
      "new_elo": 984.0
    }
  }
  ```
- **Status Codes:** `200 OK`, `400 Bad Request` (invalid input), `404 Not Found` (battle not found/already voted), `405 Method Not Allowed`, `500 Internal Server Error`.

### 3. `GET api/leaderboard.php`
Fetches the current Elo leaderboard. Optional `?category=` filters to one category
(default `overall`); `?q=` filters by name/organisation.
- **Response (200 OK):**
  ```json
  {
    "leaderboard": [
      {
        "name": "Llama 3 8B Instruct",
        "provider": "Groq",
        "elo_rating": 1016.0,
        "rating_ci_low": 980.1,
        "rating_ci_high": 1048.9,
        "votes": 12,
        "wins": 1,
        "losses": 0,
        "ties": 0,
        "total": 1,
        "win_rate": "100%",
        "active": 1
      }
    ]
  }
  ```
  `rating_ci_low` / `rating_ci_high` are the 95% bootstrap interval (null when the model
  has no rated battles). `votes` counts rated battles the model took part in.
  The response also carries `models` (the same rows with `rating` instead of `elo_rating`),
  `stats`, `categories`, and `total_votes`.

### 4. `POST api/reveal.php`
Reveals the identities of the models that participated in a battle (only works after a vote has been cast).
- **Request Body (JSON):**
  ```json
  {
    "battle_id": 1
  }
  ```
- **Response (200 OK):**
  ```json
  {
    "model_a": {
      "name": "Llama 3 8B Instruct",
      "provider": "Groq"
    },
    "model_b": {
      "name": "Mistral Small",
      "provider": "Mistral"
    }
  }
  ```
- **Status Codes:** `200 OK`, `400 Bad Request`, `403 Forbidden` (vote not cast yet), `404 Not Found`, `405 Method Not Allowed`.

### 5. `POST api/feedback.php`
Tags a decided battle with feedback reasons (idempotent per battle + reason).
- **Request Body (JSON):**
  ```json
  {
    "battle_id": 1,
    "reasons": ["more_coherent", "less_hallucinated"]
  }
  ```
- **Status Codes:** `200 OK`, `400 Bad Request`, `404 Not Found`, `409 Conflict` (battle not voted yet), `429 Too Many Requests`.

### 6. `GET api/config.php`
Public client configuration: style presets, feedback reasons, and model categories.

### 7. `POST api/upload.php` (multipart)
Accepts one image field (`image`, JPEG/PNG/WebP/GIF, size-capped) for Vision /
Image-Edit battles. Returns `{ok, media:{id,url,mime}}`; the id is claimed by
the next `api/chat.php` call via `media_ids`.

### 8. `GET api/models.php` filters
Beyond `q` and `id`: `provider`, `license` (substring), `model_type`
(chat/router/image/video), `max_price` (input $/1M), `min_context`, `ready`
(1/0), `arena` (capability pre-filter). Codename models report their codename
as `name` with `is_codename: true` — the real name never leaves the server.

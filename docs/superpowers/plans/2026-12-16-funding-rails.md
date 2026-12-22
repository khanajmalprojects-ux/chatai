# Funding rails Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Turn the static `support.php` "donate if you like" page into a working funding rail: a public supporters hall-of-fame, a live fund bar showing real costs, a donation webhook that records gifts server-side, a Razorpay amount-driven button (₹100 removed), an email-capture consent gate, and a gentle post-vote support prompt. Remove the paid door — support becomes voluntary, and the access code becomes a thank-you rather than a product.

**Architecture:** Reuse every existing rail (Stripe Payment Links, UPI, Ko-fi/GitHub Sponsors, Razorpay, SMTP mail, cost guard, free-chat gate). Add one new table `supporters` and one new API module `includes/funding.php`. New files: `api/donation_webhook.php`, `api/funding_stats.php`, `api/supporter_delete.php`, `assets/funding.js`. No new dependencies, no build step, zero PHP changes elsewhere.

**Tech Stack:** PHP 8+, PDO/SQLite (`database.db`), CLI fallback `includes/cli_sqlite.php`, Vanilla HTML5/CSS/JS (no frameworks), integer paise for money, `json_response()`/`json_error()`, declared helpers before first response call, UTF-8/LF, prepared statements everywhere, CSP nonces via `csp_nonce()`.

## Spec

Path: `docs/superpowers/specs/2026-12-16-funding-rails-design.md`

## Global Constraints (copied verbatim from the design)

- Zero build steps. Pure PHP + Vanilla JS + CSS. No npm/Composer/webpack/React/Vue.
- PHP 8+. Strict typing; declare helper functions before first `json_response()`/`json_error()` call (those call `exit`).
- Secrets in `.env` only (copy `.env.example`). Never commit API keys.
- Routing/protection: `.htaccess` / `router.php` block `includes/`, `migrations/`, `tests/`, `tools/`, `uploads/`, `database.db`, `.env`.
- Admin: `api/admin.php` requires `CHATAIOPS_ADMIN_PASSWORD` / session verification.
- DB: use `includes/db.php` helpers (`db_exec`, `db_row`, `db_all`); both `pdo_sqlite` and `CliSqlite` work.
- Tests: run `php tests/run.php` and `node tests/polish_css.js` after changes; pages return 200, APIs return JSON; mock (`local://mock`) and live modes work.
- Don't break pinned tests. `tests/polish_css.js` asserts CSS layer structure; do not edit tests to make work pass.
- 4-space PHP / 2-space JS-CSS-HTML; UTF-8, LF; prepared statements everywhere; sanitize input, escape output; in JS use `textContent`/templates, never inject raw model names.
- Env vars prefixed `CHATAIOPS_`; link contracts `model.php?id=N`, `direct.php?model=N`, `compare.php?a=A&b=B`.

## Review Focus (5 input classes/failure modes most likely to bite a user using this software)

1. **Webhook signature over raw bytes.** Razorpay signs `payment.captured` with HMAC-SHA256 of `order_id|payment_id` using `RAZORPAY_WEBHOOK_SECRET` (distinct from `KEY_SECRET`). Test verifies `hash_hmac('sha256', $orderId' | 'paymentId', $secret)` matches the raw request body — currently `request_json()` parses JSON first, so a malformed body breaks verification. Must read `php://input` raw.
2. **Duplicate payment delivery idempotency.** `access_code_for_payment($orderId, $email)` inserts a row keyed by `order_id` (UNIQUE). A second client delivery for the same `order_id` must be a no-op (idempotent). Helper returns `[code, created]`.
3. **Live fund bar reflects real spend vs cap.** `cost_guard_spend_today()` sums today's estimated spend from `cost_guard_today()`; `cap_usd` comes from `cost_guard_cap()` (global budget from `CHATAIOPS_DAILY_BUDGET_USD`). Test writes must actually hit `create-order.php` → `verify-payment.php` → `access_code_for_payment()` and confirm rows appear in `cost_guard_daily` and `cost_guard_alerts`.
4. **Post-vote support prompt fires only when a donate rail exists.** `api/vote.php` success payload gains `{ show: bool, url: 'support.php', message }`; `show=true` only when `monetize_has_offer()` or Razorpay keys present. `assets/script.js` `castVote()` renders a dismissible one-line prompt under the vote result when `result.support.show` is true; dismissed in localStorage for 7 days. Must NOT spam when no money is configured.
5. **Deletion token: hash-only, never plaintext.** `funding_delete_by_token(string $token)` hashes the token (SHA-256) and deletes the matching `supporters` row. Plaintext only ever sent inside emails. Test verifies the row is gone and no plaintext token remains in DB.

## Env additions (`.env.example` only — no values)

- `RAZORPAY_WEBHOOK_SECRET=` — webhook signing secret.
- `CHATAIOPS_FUNDING_GOAL_PAISE=` — optional fund-bar goal (paise); empty = totals only.
- Keep all other keys as-is.

## Tasks

### T14.1: Add `supporters` table + migration
- **Files:** `schema.sql` (already has the table — no change), new `migrations/20261216_funding.sql` (CREATE TABLE IF NOT EXISTS supporters ... + idx), new `migrations/20261216_funding.php` (returns `[]`).
- **Interfaces:** reads/writes `supporters` table; `funding_delete_by_token` uses it.
- **Tests:** `tests/run.php` funding group; `migrate_run` covers new table creation.

### T14.2: Implement `includes/funding.php`
- Functions: `funding_tiers(): array`, `funding_record_supporter(array $data): int`, `funding_supporters_public(int $limit = 100): array`, `funding_delete_by_token(string $token): bool`, `funding_stats(): array`.
- Uses `db_row`, `db_exec`, `chataiopens_db_file`, `get_db`. Money in integer paise.

### T14.3: Create `supporters.php` page
- Page key `supporters`; uses `arena_head/sidebar/foot`; sections: sign-in, redeem form, unlock unlimited chats, upi, razorpay (amount-driven, no fixed ₹100), managed install offer, alt URLs, how-it-works/privacy/terms links, footer.
- Adds hall-of-fame teaser "Recent supporters" linking to `supporters.php`.

### T14.4: Create `api/donation_webhook.php`
- POST handler; reads `php://input` raw; verifies `X-Razorpay-Signature` via `hash_hmac('sha256', $orderId' | 'paymentId', RAZORPAY_WEBHOOK_SECRET) === $signature` (hash_equals); secret unset → 503; missing fields → 400; duplicate payment_id → no-op.
- On `payment.captured`: record supporter (amount from payload, email from `payment.email`/`notes`), issue access code via `access_code_for_payment()`, email code + deletion link.
- Idempotent per order (unique `payment_id`).

### T14.5: Create `api/funding_stats.php`
- GET-only JSON: `funding_stats()` wrapped in `json_ok()`. Rate-limited like other endpoints. Returns `{ raised_paise, spend_today_usd, cap_usd, calls_today, supporters_count }`.

### T14.6: Update `support.php`
- Remove fixed "₹100" Razorpay button; replace with amount-driven tier buttons (₹50/₹100/₹250/₹500/custom). Custom amount input overrides.
- Fund bar section (new) populated by `assets/funding.js` → `api/funding_stats.php`. Server-renders same numbers as no-JS fallback.
- Supporters hall-of-fame section (new) listing `public_ok=1` supporters newest-first, display name or "Anonymous supporter", amount, date.
- Email capture consent checkbox ("Email me my access code and a receipt"); unchecked → no email, no supporter row recorded with email.
- Hall-of-fame teaser "Recent supporters" link.
- Managed install offer stays.

### T14.7: Create `assets/funding.js`
- Fund bar: fetch `funding_stats()`, render raised, today's spend vs cap, calls, supporters count.
- Tier buttons from `funding_tiers()`, amount inputs, custom amount field.
- Email capture form (consent checkbox + email input).
- Delete link generation from `funding_delete_by_token(token)`.

### T14.8: Create `api/supporter_delete.php`
- GET `?token=…` → `funding_delete_by_token()`. Hash token, delete row, render small confirmation page (or JSON for API callers).

### T14.9: Extend `assets/script.js` `castVote()`
- When `result.support.show` true, render a dismissible one-line prompt under vote result: "Support? Reply here to opt in." Dismissal remembered in localStorage for 7 days.

### T14.10: Add `api/vote.php` support field
- Success payload gains `{ show: bool, url: 'support.php', message }`; `show=true` only when `monetize_has_offer()` or Razorpay keys present. Runs after claim commit.

### T14.11: Add tests
- `tests/run.php`: new `funding:` group — tier list shape, record+list+delete round-trip, stats shape, token hashing (plaintext never stored), duplicate-payment idempotency, fresh-throwaway DB.
- `tests/monetize_smoke.js`: extend with funding wiring checks (webhook endpoint exists & verifies HMAC, supporters page exists, fund bar fetches stats, vote payload carries `support`, no fixed ₹100 button, Razorpay key absent degrades gracefully).
- `polish_css.js`, `node tests/polish_css.js` unchanged.

## Sub-agent-driven development (recommended)

Use subagent `ab280b0ec4c95ea6a` with `superpowers:subagent-driven-development` to implement tasks 14.2–14.11 in order, checking tests between steps. Start with T14.2 (includes/funding.php) and T14.3 (supporters.php) — they're foundational.

## Checklist (before starting)

- [ ] Confirm `migrate.php` handles a brand-new migration file (creates tables) — re-read briefly.
- [ ] Verify `tests/run.php`'s `migrate_run()` discovery picks up new migration files (it globs `migrations/` via `migrate_discover()` — yes, see run.php lines ~746).
- [ ] Note: `RAZORPAY_KEY_ID`/`SECRET` absent from `.env` today — Razorpay UI hidden until configured; page degrades to Stripe/UPI/Ko-fi exactly as now.

## Commands to run after each task
- `php tests/run.php` (all groups)
- `node tests/polish_css.js`
- `php -S localhost:8000 router.php` (start dev server)
- `git status` / `git diff` review

---
*Plan saved: docs/superpowers/plans/2026-12-16-funding-rails.md*
*Design doc: docs/superpowers/specs/2026-12-16-funding-rails-design.md*

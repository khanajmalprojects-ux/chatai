# Funding rails — design

Date: 2026-12-16
Task: #14 Phase 1 — Funding rails (supporters page, webhook, fund bar)

## Intent

Turn the existing `support.php` page from a static "donate if you like" page
into a working funding rail: a public supporters hall-of-fame, a live fund bar
showing real costs, a donation webhook that records gifts server-side, and a
gentle post-vote prompt. The paid door (₹100 lifetime access code via
Razorpay) is removed — support becomes voluntary, and the access code becomes
a thank-you rather than a product.

## What exists today

- `support.php` — sign-in, redeem form, Stripe donate link, UPI, Razorpay
  ₹100 button (`data-razorpay-btn data-amount="10000"`), managed-install
  offer, Ko-fi/GitHub Sponsors links. All env-gated via
  `includes/monetize.php`.
- `api/create-order.php` + `api/verify-payment.php` + `assets/razorpay.js` —
  Razorpay Standard Checkout; verify issues an access code via
  `access_code_for_payment()` and emails it.
- `includes/usage.php` — free-chat gate (55/device), access codes,
  `paid_orders` ledger.
- `includes/cost_guard.php` — daily spend tracking (`cost_guard_daily`),
  cap from `CHATAIOPS_DAILY_BUDGET_USD`.
- `api/vote.php` — vote flow; `assets/script.js` `castVote()` renders the
  reveal panel.

## Approaches considered

1. **Extend in place (chosen).** Add a `supporters` table + `includes/funding.php`
   helpers, a `supporters.php` hall-of-fame page, `api/donation_webhook.php`,
   `api/funding_stats.php`, a fund bar on `support.php`, and a post-vote prompt
   in `api/vote.php` + `assets/script.js`. Reuses every existing rail
   (Stripe links, UPI, Razorpay, Ko-fi, GitHub Sponsors) and the existing
   env-gating honesty rule. No new dependencies, no build step.
2. **New payment provider (Stripe Checkout API).** Rejected: needs API keys,
   a new integration, and duplicates what the Payment Links already do. The
   webhook would still be needed for hall-of-fame entries.
3. **Static supporters list (hand-edited).** Rejected: drifts from reality,
   needs a manual edit per gift, and cannot show live costs.

## Design

### Data model — `supporters` table

Migration `20261216_funding.sql` (+ `.php` half returning `[]`, matching the
established pattern) and the same table in `schema.sql`:

```sql
CREATE TABLE IF NOT EXISTS supporters (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    display_name TEXT NOT NULL DEFAULT '',
    email TEXT,
    amount_paise INTEGER NOT NULL DEFAULT 0,   -- INR paise; 0 = non-monetary
    currency TEXT NOT NULL DEFAULT 'INR',
    source TEXT NOT NULL DEFAULT 'manual',     -- razorpay|stripe|upi|kofi|github|manual
    public_ok INTEGER NOT NULL DEFAULT 0,      -- 1 = may appear on hall of fame
    consent_at DATETIME,
    delete_token TEXT,                          -- hashed; emailed deletion link
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_supporters_public ON supporters(public_ok, created_at);
```

`amount_paise` is integer paise (Razorpay's unit) so no float rounding ever
touches money. `delete_token` stores a SHA-256 hash of a random token; the
plaintext is emailed once and never stored.

### `includes/funding.php`

- `funding_tiers(): array` — the voluntary tiers shown on the page:
  ₹50 / ₹100 / ₹250 / ₹500 / custom. Each tier is a label + paise amount.
  Tiers are *suggestions*, not prices — the Razorpay button takes any amount
  ≥ ₹1 (100 paise, the existing `create-order.php` floor).
- `funding_record_supporter(array $data): int` — insert a supporter row.
  Validates email, clamps amount, generates a delete token (stores hash,
  returns plaintext for the email).
- `funding_supporters_public(int $limit = 100): array` — hall-of-fame rows
  (`public_ok = 1`), newest first. Display name falls back to "Anonymous
  supporter" when blank.
- `funding_delete_by_token(string $token): bool` — hash the token, delete the
  matching row. Used by the deletion endpoint.
- `funding_stats(): array` — live fund bar data:
  `raised_paise` (sum of recorded gifts), `spend_today_usd` (from
  `cost_guard_spend_today()`), `cap_usd` (from `cost_guard_cap()`),
  `calls_today`, `supporters_count`. All reads are best-effort: a missing
  table yields zeros, never a fatal.

### `api/donation_webhook.php`

Razorpay webhook receiver. Razorpay signs webhooks with HMAC-SHA256 of the
raw body using a *webhook secret* (`RAZORPAY_WEBHOOK_SECRET`, distinct from
`KEY_SECRET`). The endpoint:

1. Reads `php://input` raw (never `request_json()` — the signature is over
   the raw bytes).
2. Verifies `X-Razorpay-Signature` with `hash_hmac` + `hash_equals`. Mismatch
   → 400. Secret unset → 503 (same honesty rule as the other Razorpay
   endpoints).
3. On `payment.captured`: records a supporter (amount from the payload,
   email from `payment.email`/`notes`), issues an access code via
   `access_code_for_payment()` keyed by payment id, emails the code + a
   deletion link.
4. Idempotent: a duplicate delivery for the same payment id is a no-op
   (unique `payment_id` check before insert).

Stripe webhooks are intentionally out of scope for this task: Stripe Payment
Links have no server-side confirmation without a webhook secret + endpoint,
and the donate link is already env-gated. The `source` column leaves room
for a `stripe` source later. (Phase 4 will revisit.)

### `api/funding_stats.php`

GET-only JSON: `funding_stats()` wrapped in `json_ok()`. Rate-limited like
the other public endpoints. This is what the fund bar fetches.

### `support.php` changes

- **Remove the paid door.** The Razorpay section loses "Donate ₹100" fixed
  framing: the button becomes amount-driven (tier buttons set the amount;
  a custom amount input overrides). Copy changes from "unlimited access
  code" product language to voluntary-support language. The access code is
  still issued on verified payment — as a thank-you, not a purchase.
- **Fund bar.** A section showing raised-to-date, today's spend vs cap, and
  supporter count, populated by `assets/funding.js` fetching
  `api/funding_stats.php`. Server-renders the same numbers as a no-JS
  fallback (progressive enhancement, matching the page's existing pattern).
- **Supporter tiers.** Rendered from `funding_tiers()`; clicking a tier sets
  the Razorpay amount (and highlights the tier). Custom amount input for
  anything else.
- **Email capture with consent.** The Razorpay form already collects an
  email for code delivery. Add an explicit consent checkbox ("Email me my
  access code and a receipt") — unchecked means no email is sent and no
  supporter row is recorded with an email. The deletion link is included in
  every supporter email.
- **Hall-of-fame teaser.** A short "Recent supporters" list linking to
  `supporters.php`.

### `supporters.php` (new page)

Public hall-of-fame: every `public_ok = 1` supporter, newest first, with
display name (or "Anonymous supporter"), amount, and date. Uses the shared
shell (`arena_head`/`arena_sidebar`/`arena_foot`) with page key `supporters`.
Empty state is honest: "No public supporters yet — be the first."

### Deletion endpoint — `api/supporter_delete.php`

GET `?token=…` → `funding_delete_by_token()`. On success, renders a small
confirmation page (or JSON for API callers). The token is the only credential;
it is hashed at rest and single-purpose.

### Post-vote prompt

`api/vote.php` adds a `support` field to its success payload:
`{ show: bool, url: 'support.php', message: '…' }`. `show` is true only when
a donate rail is actually configured (`monetize_has_offer()` or Razorpay
keys present) — never prompt for money when there is nowhere to give it.
`assets/script.js` `castVote()` renders a dismissible one-line prompt under
the vote result when `result.support.show` is true. Dismissal is remembered
in `localStorage` for 7 days so it never nags.

### Env additions (`.env.example` only — no values)

- `RAZORPAY_WEBHOOK_SECRET=` — webhook signing secret.
- `CHATAIOPS_FUNDING_GOAL_PAISE=` — optional fund-bar goal (paise). Empty =
  no goal shown, just totals.

### Tests

- `tests/run.php`: new `funding:` group — tier list shape, record + list +
  delete round-trip, stats shape, token hashing (plaintext never stored),
  duplicate-payment idempotency at the helper level.
- `tests/monetize_smoke.js`: extend with funding wiring checks (webhook
  endpoint exists and verifies HMAC, supporters page exists, fund bar
  fetches stats, vote payload carries `support`, no fixed ₹100 button).
- Existing suites must stay green: `php tests/run.php`,
  `node tests/polish_css.js`, `node tests/monetize_smoke.js`.

## Constraints honoured

- Zero build steps; PHP 8+; helpers declared before first response call.
- All DB access via `includes/db.php` helpers (PDO + CliSqlite both work).
- Money is integer paise everywhere; USD only for cost-guard display.
- No email is stored without consent; deletion is one click from the email.
- No new third-party scripts on battle pages (the post-vote prompt is
  first-party JS already loaded there).
- `RAZORPAY_KEY_ID`/`SECRET` are absent from `.env` today, so the Razorpay
  UI stays hidden until configured — the page degrades to Stripe/UPI/Ko-fi
  exactly as it does now.

## Out of scope

- Stripe webhooks (Phase 4).
- Sponsor tiers / monthly reports (Phase 4, task #20).
- Recurring subscriptions.

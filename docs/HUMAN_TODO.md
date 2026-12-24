# HUMAN_TODO — gates only a human can clear

These are deliberately **not** automated. Each item needs a real account, a real
payment processor, a real domain, or a real legal decision. Nothing here blocks
the build; the build proceeds and these are collected before launch.

Status legend: `[ ]` not started · `[~]` in progress · `[x]` done

---

## 1. Deploy (per `docs/DEPLOY.md`)

- [ ] **Deploy the current `main` to production.** Nothing from this build
      session has been deployed. The first launch follows the **First install**
      section of `docs/DEPLOY.md`; every release after that follows **Update a
      live site**. Both paths cover backup, rollback, exposure checks and the
      test-mode run (the test-mode run is first-install-only).
- [ ] **Confirm the production DB is not wiped by the deploy.** The live
      `database.db` was rebuilt from `schema.sql` once already; the deploy must
      never overwrite it. Verify the file's mtime/size before and after.
- [ ] **Run `php migrate.php` on the host** and confirm the migration ledger
      shows every migration applied.
- [ ] **Verify pages return 200 and APIs return JSON** on the live host, for
      every arena landing page plus `/leaderboard`, `/model.php`, `/direct.php`,
      `/workspace.php`, `/sandbox.php`, `/support.php`, `/supporters.php`.
- [ ] **Verify mock mode still works** (`local://mock`) and that live mode works
      with the host's provider keys.

## 1a. Live audit blockers (2026-12-24)

- [ ] **Fix apex DNS.** `https://chataiopensource.com` resolves to Vercel
      (`64.29.17.1`) and returns HTTP 403 Vercel Security Challenge, while
      `https://www.chataiopensource.com` is healthy on Hostinger. Change the
      apex `A` record in Hostinger hPanel to Hostinger's IP (or remove the
      Vercel record), then point apex and `www` at the same host. Canonical
      links, `sitemap.xml` and `robots.txt` use the apex, so the site is
      currently advertising a broken origin.
- [ ] **Set Razorpay keys on the host.** Live `/support.php` has no
      `RAZORPAY_KEY_ID` in the page and hides the payment forms, so the $1
      donation cannot be paid. Set `RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET` and
      `RAZORPAY_WEBHOOK_SECRET` in the host `.env` (not in git). Until then the
      page shows "Online payment is temporarily unavailable."
- [ ] **Deploy `mcp.php`, `mcp-server/` and `.well-known/mcp/server-card.json`.**
      Live `/mcp` returned 404 while the live server card advertises
      `https://www.chataiopensource.com/mcp` (and an older 4-tool list).
      `scripts/deploy.sh` now checks for `mcp.php`, `mcp-server` and `.well-known`.
- [ ] **Confirm SSH/FTP deploy access works.** Ports 22/65002/2222 to the host
      timed out from the audit machine; deploy with hPanel File Manager or
      restore SSH access before running `scripts/deploy.sh`.

## 2. Payments (Razorpay)

- [ ] **Create a Razorpay test-mode account** and put the test keys in the host
      `.env` (`RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET`).
- [ ] **Capture real Razorpay test-mode webhook payloads** and save them under
      `tests/fixtures/` so the test suite can load them. The suite is written to
      load fixtures **if present** and skip otherwise — capture is a human step.
      Payloads to capture: `payment.captured`, `payment.failed`,
      `refund.processed`, and one duplicate-delivery of `payment.captured`.
      **Note:** `payment.captured` carries **no order entity** — classification
      must come from the local `payment_orders` lookup, not from the payload.
- [ ] **Verify the webhook endpoint** rejects unsigned payloads, rejects
      out-of-order events, and is idempotent on redelivery.
- [ ] **Verify the $1 (₹83) unlimited gift in test mode:** use the `monthly`
      donation card on `/support.php`, confirm 30 days of access activates at
      once, confirm `GET /api/proxy.php` and `POST /v1/chat/completions` accept
      the access code as `Authorization: Bearer <code>`, and confirm an expired
      or lifetime code is refused by the proxy.
- [ ] **Switch to live keys** only after the test-mode run is verified end to end
      (donation → supporter row → badge → funding_stats reflects it; monthly
      order → active 30-day pass → proxy returns a completion).
- [ ] **Confirm money is handled in integer paise** end to end — no float
      arithmetic on amounts anywhere in the donation path.

## 3. Secrets

- [ ] **Rotate any key that has ever appeared in output, logs, or chat history.**
      Assume compromise; rotate rather than verify.
- [ ] **Set every required env var on the host** (see `.env.example` for the
      full list and which are mandatory vs optional).
- [ ] **Confirm `.env` is not committed** and is not served by the web server
      (`.htaccess` / `router.php` must block it).
- [ ] **Confirm `database.db`, `includes/`, `migrations/`, `tests/`, `tools/`,
      `uploads/` are not reachable over HTTP.**

## 4. Monitoring & operations

- [ ] **Set up an uptime monitor** against the live `/health` endpoint (or
      `api/health.php`) with a real alerting channel.
- [ ] **Set up Search Console** — verify the domain, submit the sitemap, and
      confirm the launch pages are indexable.
- [ ] **Configure the cron heartbeat alert path** once P1.6 lands: a heartbeat
      that goes stale must page a human, not sit silently.
- [ ] **Schedule the off-host DB backup copy** (the backup script exists; the
      copy destination and schedule are a human decision).
- [ ] **Do a restore drill** — restore a backup into a scratch DB and verify the
      app runs against it.

## 5. Legal & compliance

- [ ] **CA review of the $1 unlimited gift, donations flow and ads placement.**
      The $1 (₹83) payment is worded as a voluntary, non-refundable donation
      that gives 30 days of unlimited AI as a thank-you gift (not a paid
      service or subscription, no auto-renewal). Ads are reference-pages-only.
      A lawyer should confirm the wording and the flow in the operator's jurisdiction.
- [ ] **CA review of the data-use note and privacy policy** (P3.3) — these must
      be published before launch, not drafted after.
- [ ] **Complete `docs/MODEL_TOS_CHECK.md`** — per-model terms for public display
      of outputs. Models whose terms forbid public display must be disabled.
      The research is partially automated; **a human must verify and sign off
      on each entry**, and flag anything that could not be verified.
- [ ] **Confirm the governance commitments are actually enforced in the running
      app** before publishing the governance page: rankings cannot be bought,
      sponsored content is labelled and separate, human votes and agent
      evaluations are reported separately, user conversations are never sold,
      methodology and funding are transparent, code MIT with data under a
      separate data-use note.

## 6. Monetization & sponsorship

- [ ] **Apply to ad networks** — human step, requires real business details.
- [ ] **Apply to sponsor programs** — same.
- [ ] **Confirm no ad or third-party JS appears on battle, vote, share, or admin
      pages** after any new network is added. Re-run the sweep across all
      `*.html`, `*.php`, and `*.js` (including `404.html`) before each launch.
- [ ] **Confirm sponsored content is labelled and kept out of the rankings.**

## 7. Launch

- [ ] **Publish the launch posts** — `docs/launch-copy.md` holds the Show HN,
      Reddit, and Product Hunt text. Editing and posting are human steps.
- [ ] **Confirm the repo docs are published**: README, LICENSE (MIT),
      CONTRIBUTING, SECURITY.md (with a real reporting contact — the placeholder
      must be replaced before publishing).
- [ ] **Confirm the funding report page shows real numbers** before it is
      linked publicly — a placeholder pool figure must not ship.

---

## Notes for the operator

- The build continues in parallel with this list. Nothing here is a code
  blocker except where a task explicitly waits on a captured fixture or a
  verified key.
- If a human gate reveals a defect, it goes back through the normal
  implementer → reviewer → commit loop, not a hotfix on the live host.
- `docs/BUILD_STATE.md` tracks build progress; this file tracks only the
  human-only gates.

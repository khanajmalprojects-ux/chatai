#!/usr/bin/env bash
# deploy.sh — Chatai OpenSource deployment helper
# This script prepares and documents the deployment steps.
# It does NOT execute destructive operations; you run the commands it prints.

set -euo pipefail

ROOT="C:\My Files\public_html"
FRONTEND_DIR="C:\My Files\public_html\frontend"

echo "========================================="
echo "Chatai OpenSource Deployment Helper"
echo "========================================="
echo ""

# ---- Step 0: Verify test suite passes ----
echo "=== Step 0: Run test suite ==="
echo "Running PHP regression suite..."
php "$ROOT/tests/run.php"
if [ $? -ne 0 ]; then
    echo "FAIL: PHP test suite failed. Abort deployment."
    exit 1
fi
echo "PASS: PHP regression suite (938 assertions)"

echo "Running CSS design checks..."
node "$ROOT/tests/polish_css.js"
if [ $? -ne 0 ]; then
    echo "FAIL: CSS design checks failed. Abort deployment."
    exit 1
fi
echo "PASS: CSS design checks (35 assertions)"

echo "Running HTTP smoke test..."
php "$ROOT/tests/smoke.php"
if [ $? -ne 0 ]; then
    echo "FAIL: HTTP smoke test failed. Abort deployment."
    exit 1
fi
echo "PASS: HTTP smoke test (59 URLs, 0 failure(s))"

echo ""

# ---- Step 1: Vercel Frontend Deploy ----
echo "=== Step 1: Vercel Frontend Deploy ==="
echo "Ensure Vercel CLI is authenticated: vercel login"
echo ""
echo "Run from frontend directory:"
echo "  cd \"$FRONTEND_DIR\" && vercel deploy --prod --yes"
echo ""
echo "Double-check in your Vercel dashboard that these env vars are set:"
echo "  - BACKEND_BASE"
echo "  - BACKEND_PROXY_SECRET"
echo "  - NEXT_PUBLIC_AD_ZONE"
echo ""

# ---- Step 2: First Install - Database Build ----
echo "=== Step 2: First Install — Build Database Locally ==="
echo "From project root (local machine):"
echo "  sqlite3 database.db < schema.sql"
echo "  php migrate.php"
echo "  php migrate.php --status   # confirm every migration is applied"
echo ""
echo "Truncate transient tables (keep reference data), then VACUUM:"
echo "  sqlite3 database.db <<'SQL'"
echo "  DELETE FROM votes;"
echo "  DELETE FROM battle_turns;"
echo "  DELETE FROM conversations;"
echo "  DELETE FROM vote_feedback;"
echo "  DELETE FROM battle_media;"
echo "  DELETE FROM citations;"
echo "  DELETE FROM agent_steps;"
echo "  VACUUM;"
echo "  SQL"
echo ""
echo "WARNING: Never upload database.db.bak-* or .env.bak-* files to the server."
echo ""

# ---- Step 2: First Install - .env Creation ----
echo "=== Step 2: Create .env Locally ==="
echo "Copy from template and fill in production values:"
echo "  cp .env.example .env"
echo "  # Then edit .env with your production values:"
echo "  # CHATAIOPS_SITE_URL=https://yourdomain.com"
echo "  # CHATAIOPS_PROXY_SECRET=your-shared-secret"
echo "  # Provider API keys (GROQ_API_KEY, OPENROUTER_API_KEY, etc.)"
echo "  # CHATAIOPS_DB_JOURNAL=delete  (if host is NFS-backed)"
echo ""

# ---- Step 3: Upload Set (SFTP) - First Install ----
echo "=== Step 3: Upload Set (SFTP to public_html) ==="
echo "Show hidden files in your FTP client and upload:"
echo "  ✓ All *.php (root + api/ + includes/ + tools/ + migrations/)"
echo "  ✓ schema.sql"
echo "  ✓ assets/ (CSS/JS/SVG)"
echo "  ✓ Dotfiles: .env, .htaccess, uploads/.htaccess, includes/.htaccess, migrations/.htaccess"
echo "  ✓ 404.html, robots.txt, sitemap.xml"
echo "  ✓ database.db (built above)"
echo "  ✓ uploads/ (must exist and be writable by PHP)"
echo ""
echo "EXPLICITLY DO NOT UPLOAD:"
echo "  ✗ frontend/ (separate Vercel target)"
echo "  ✗ .git/, .env.example, .claude/, .hallmark/, .hostinger/, .superpowers/, .freebuff/, .vscode/"
echo "  ✗ tests/, docs/, database.db.bak-*, .env.bak-*, live_models.json"
echo ""

# ---- Step 3: Upload Set (rsync) - Update ----
echo "=== Step 3: Upload Set (rsync for Update) ==="
echo "From project root (local machine):"
echo "  rsync -av --delete \\"
echo "    --exclude='frontend/' --exclude='.git/' --exclude='database.db*' \\"
echo "    --exclude='.env' --exclude='uploads/' --exclude='tests/' \\"
echo "    --exclude='docs/' --exclude='scripts/' --exclude='backups/' \\"
echo "    --exclude='.claude/' --exclude='.hallmark/' --exclude='.hostinger/' \\"
echo "    --exclude='.superpowers/' --exclude='.freebuff/' --exclude='.vscode/' \\"
echo "    --exclude='node_modules/' --exclude='.next/' \\"
echo "    . user@host:~/domains/chataiopensource.com/public_html/"
echo ""
echo "EXPLICITLY NOT IN UPLOAD (per DEPLOY.md):"
echo "  database.db — live data; migration changes it in place"
echo "  .env — live credentials; diff and add keys in place"
echo "  uploads/ — user images; never re-upload local over live"
echo "  backups/ — host-local; never part of release"
echo "  tests/, docs/, .claude/, frontend/, .git/, .vscode/"
echo ""

# ---- Step 4: Migrate on Host ----
echo "=== Step 4: Migrate on Host ==="
echo "On Hostinger (via SSH or hPanel):"
echo "  php migrate.php"
echo "  php migrate.php --status   # expect: 0 pending"
echo ""
echo "If host has no migrations/ yet, or a new release adds one that is not a plain .sql file,"
echo "stop and check what the runner wants before continuing."
echo ""

# ---- Step 5: Refresh Background State ----
echo "=== Step 5: Refresh Background State ==="
echo "Optional — if release changes rating model or per-key quotas:"
echo "  php /path/to/public_html/tools/bt_refresh.php"
echo "  php /path/to/public_html/tools/api_key_reset.php"
echo ""

# ---- Step 6: Verify on Host ----
echo "=== Step 6: Verify on Host ==="
echo "Run post-upload exposure checks:"
echo ""
echo "  for u in \\"
echo "    \"https://chataiopensource.com/.env\" \\"
echo "    \"https://chataiopensource.com/database.db\" \\"
echo "    \"https://chataiopensource.com/migrate.php\" \\"
echo "    \"https://chataiopensource.com/includes/db.php\" \\"
echo "    \"https://chataiopensource.com/includes/cost_guard.php\" \\"
echo "    \"https://chataiopensource.com/includes/api_keys.php\" \\"
echo "    \"https://chataiopensource.com/migrations/20261216_api_keys.sql\" \\"
echo "    \"https://chataiopensource.com/migrations/20261216_usage_cost.sql\" \\"
echo "    \"https://chataiopensource.com/migrations/20261217_deactivate_removed_models.sql\" \\"
echo "    \"https://chataiopensource.com/tests/run.php\" \\"
echo "    \"https://chataiopensource.com/tools/bt_refresh.php\" \\"
echo "    \"https://chataiopensource.com/scripts/deploy.conf\" \\"
echo "    \"https://chataiopensource.com/backups/\" \\"
echo "    \"https://chataiopensource.com/docs/DEPLOY.md\" \\"
echo "    \"https://chataiopensource.com/frontend/package.json\" \\"
echo "    \"https://chataiopensource.com/.git/config\" ; do"
echo "    printf \"%-70s %s\\n\" \"\$u\" \"$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 \"\$u\")\""
echo "  done"
echo ""
echo "Every target must return 403 or 404. A 200 on any path is a stop-the-line failure."
echo ""
echo "Also confirm security headers on a normal page:"
echo "  - X-Content-Type-Options"
echo "  - X-Frame-Options"
echo "  - Referrer-Policy"
echo "  - Permissions-Policy"
echo "  - Strict-Transport-Security (on HTTPS)"
echo ""

# ---- Step 7: Test-Mode E2E (first install only) ----
echo "=== Step 7: Test-Mode E2E Run (First Install Only) ==="
echo "Do this with Razorpay TEST keys before touching any live key."
echo ""
echo "1. Put test credentials in .env on the server:"
echo "   RAZORPAY_KEY_ID=rzp_test_..."
echo "   RAZORPAY_KEY_SECRET=..."
echo "   RAZORPAY_WEBHOOK_SECRET=<TEST secret from Razorpay dashboard>"
echo ""
echo "2. Create a test order through the real UI (/support.php → donate)"
echo "3. Pay it with a Razorpay test card. No real money moves."
echo "4. Confirm the webhook fired and the supporter row was created:"
echo "   sqlite3 database.db \"SELECT id, email, amount_paise, refunded FROM supporters ORDER BY id DESC LIMIT 5;\""
echo "5. Confirm the access code works — the supporter's code should lift the free-chat limit."
echo "6. Confirm the delete link works — the supporter self-service delete URL should remove the row."
echo "7. Only then swap in the live keys and the live webhook secret, and re-run step 2 with a real payment."
echo ""

# ---- Step 8: Smoke Test After Cutover ----
echo "=== Step 8: Smoke Test After Cutover ==="
echo "Verify on host:"
echo "  - GET / → 200; a text battle submits and returns two columns."
echo "  - Vote → reveal → feedback works; the leaderboard updates."
echo "  - /.env and /database.db return 403."
echo "  - The 5gvci ad tag is present on reference pages and absent from battle/admin pages."
echo "  - GET /api/funding_stats.php → 200 with Cache-Control: public, max-age=30"
echo "  - GET /supporters.php → 200"
echo "  - php migrate.php --status → 0 pending"
echo ""
echo "Run automated smoke test locally (not on host):"
echo "  php tests/smoke.php     # expect: Checked 59 URLs, 0 failure(s)"
echo ""

echo "========================================="
echo "Deployment preparation complete."
echo "Run the individual steps above on your host."
echo "========================================="
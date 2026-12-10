// Source-level smoke suite for monetization (donations + paid service offer).
//
// The env-gated URL validation lives in PHP (tests/run.php exercises it); this
// suite pins the wiring: the helper module exists and is https-only, the chrome
// surfaces the Support link and an env-gated Donate CTA, the support page uses
// the shared sidebar, and .env.example documents every key.

const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
let passes = 0;
let failures = 0;
const check = (label, ok, detail) => {
    if (ok) {
        passes++;
        console.log(`  PASS  ${label}`);
    } else {
        failures++;
        console.log(`  FAIL  ${label}${detail !== undefined ? `  -> ${detail}` : ''}`);
    }
};
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');

const mon = read('includes/monetize.php');
const shell = read('includes/shell.php');
const support = read('support.php');
const about = read('about.php');
const envExample = read('.env.example');
const createOrder = read('api/create-order.php');
const verifyPayment = read('api/verify-payment.php');
const rzJs = read('assets/razorpay.js');
const usage = read('includes/usage.php');
const redeem = read('api/redeem.php');
const chat = read('api/chat.php');
const admin = read('api/admin.php');
const schema = read('schema.sql');
const usageMigration = read('migrations/20261218_usage.sql');
const mail = read('includes/mail.php');
const paidMigration = read('migrations/20261219_paid_orders.sql');
const auth = read('includes/auth.php');
const authApi = read('api/auth.php');
const authMigration = read('migrations/20261219_auth.sql');

console.log('\nmonetize: module');
for (const fn of [
    'monetize_stripe_url', 'monetize_donate_url', 'monetize_service_url',
    'monetize_has_offer', 'monetize_alt_urls',
    'monetize_upi_id', 'monetize_upi_payee_name', 'monetize_upi_deep_link'
]) {
    check(`includes/monetize.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(mon));
}
check('module enforces https only', /scheme/.test(mon) && /https/.test(mon));
check('module rejects empty values', /=== ''/.test(mon));
check('module validates UPI id format', /preg_match/.test(mon));
check('module builds UPI deep link', /upi:\/\/pay/.test(mon));

console.log('\nmonetize: chrome');
check('sidebar links to support.php', /href="support\.php"/.test(shell));
check('sidebar Donate CTA is env-gated', /monetize_donate_url\(\)/.test(shell) && /sidebar-donate/.test(shell));
check('support page uses the shared sidebar', /arena_sidebar\('support'\)/.test(support));
check('support page gates on monetize', /monetize_donate_url/.test(support) && /monetize_service_url/.test(support));
check('about links to support.php', /href="support\.php"/.test(about));

console.log('\nmonetize: razororpay');
check('create-order endpoint exists', /api\.razorpay\.com\/v1\/orders/.test(createOrder));
check('create-order validates minimum amount', /100/.test(createOrder) && /paise/.test(createOrder));
check('verify-payment endpoint exists', /hash_hmac/.test(verifyPayment) && /hash_equals/.test(verifyPayment));
check('frontend opens the checkout modal', /checkout\.razorpay\.com\/v1\/checkout\.js/.test(rzJs));
check('frontend calls both endpoints', /api\/create-order\.php/.test(rzJs) && /api\/verify-payment\.php/.test(rzJs));
check('support page renders the Razorpay button', /data-razorpay-btn/.test(support));
check('KEY_SECRET never reaches the frontend', !/KEY_SECRET|RAZORPAY_KEY_SECRET/.test(rzJs) && !/RAZORPAY_KEY_SECRET/.test(support));
const allSource = createOrder + verifyPayment + rzJs + support + mon;
check('no hardcoded Razorpay secret in source', !allSource.includes('TrkfWvC9tU2SIxVzMBcUewrd'));

console.log('\nmonetize: usage gate / access codes');
for (const fn of [
    'usage_free_limit', 'usage_count', 'usage_record', 'usage_is_premium',
    'usage_check', 'access_code_generate', 'access_code_redeem', 'access_codes_list'
]) {
    check(`includes/usage.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(usage));
}
check('schema defines access_codes + chat_usage', /CREATE TABLE IF NOT EXISTS access_codes/.test(schema) && /CREATE TABLE IF NOT EXISTS chat_usage/.test(schema));
check('migration defines access_codes + chat_usage', /CREATE TABLE IF NOT EXISTS access_codes/.test(usageMigration) && /CREATE TABLE IF NOT EXISTS chat_usage/.test(usageMigration));
check('chat endpoint gates on usage', /usage_check/.test(chat) && /429/.test(chat));
check('redeem endpoint exists', /access_code_redeem/.test(redeem));
check('admin can generate/list codes', /generate_codes/.test(admin) && /list_codes/.test(admin));
check('support page offers redeem', /redeem-form/.test(support) && /usage_free_limit/.test(support));
check('.env.example documents free-chat limit', envExample.includes('CHATAIOPS_FREE_CHAT_LIMIT'));

console.log('\nmonetize: paid-order code delivery');
check('usage.php defines access_code_for_payment()', /function access_code_for_payment/.test(usage));
check('schema defines paid_orders', /CREATE TABLE IF NOT EXISTS paid_orders/.test(schema));
check('migration defines paid_orders', /CREATE TABLE IF NOT EXISTS paid_orders/.test(paidMigration));
check('verify-payment issues + returns a code', /access_code_for_payment/.test(verifyPayment) && /'code'/.test(verifyPayment));
check('verify-payment emails the code', /mail_send/.test(verifyPayment));
check('support page has email input + result box', /name="email"/.test(support) && /razorpay-result/.test(support));
check('frontend sends email and renders code', /email: email/.test(rzJs) && /access-code/.test(rzJs));

console.log('\nmonetize: smtp mail helper');
for (const fn of ['mail_smtp_config', 'mail_send']) {
    check(`includes/mail.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(mail));
}
check('mail helper is smtp-based', /smtp/.test(mail) && /AUTH LOGIN/.test(mail));
check('.env.example documents smtp keys', envExample.includes('CHATAIOPS_SMTP_HOST') && envExample.includes('CHATAIOPS_SMTP_PASS'));

console.log('\nmonetize: auth / portable premium');
for (const fn of ['auth_session_start', 'auth_user', 'auth_register', 'auth_login', 'auth_logout', 'auth_user_redeem_code']) {
    check(`includes/auth.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(auth));
}
check('auth uses password_hash/verify', /password_hash/.test(auth) && /password_verify/.test(auth));
check('auth session is httpOnly + SameSite', /httponly/.test(auth) && /samesite/.test(auth));
check('auth API has register/login/logout/me', /'register'/.test(authApi) && /'login'/.test(authApi) && /'logout'/.test(authApi) && /'me'/.test(authApi));
check('migration adds users + user_id', /CREATE TABLE IF NOT EXISTS users/.test(authMigration) && /user_id/.test(authMigration));
check('schema adds users + user_id on access_codes', /CREATE TABLE IF NOT EXISTS users/.test(schema) && /user_id INTEGER/.test(schema));
check('usage premium checks user id', /user_id = \?/.test(usage) && /usage_is_premium\(string \$ip, \?int \$userId/.test(usage));
check('redeem uses auth when signed in', /auth_user_redeem_code/.test(redeem) && /auth_user\(\)/.test(redeem));
check('chat gate passes user id', /auth_user\(\)/.test(chat) && /usage_check\(\$clientIp, \$authUser/.test(chat));
check('support page has sign-in UI', /auth-form/.test(support) && /auth-signout/.test(support));

console.log('\nmonetize: env docs');
for (const key of [
    'CHATAIOPS_STRIPE_DONATE_URL', 'CHATAIOPS_STRIPE_SERVICE_URL',
    'CHATAIOPS_KO_FI_URL', 'CHATAIOPS_GITHUB_SPONSORS_URL',
    'CHATAIOPS_UPI_ID', 'CHATAIOPS_UPI_PAYEE_NAME',
    'CHATAIOPS_REWARD_POOL_USD',
    'RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET'
]) {
    check(`.env.example documents ${key}`, envExample.includes(key));
}

console.log(`\nmonetize: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);

// Source-level smoke suite for Community Rewards (revenue-share program).
//
// The ledger logic lives in PHP (tests/run.php exercises it); this suite pins
// the wiring: the migration + schema mirror, the client module's member id and
// widget, and that the battle flow awards points on a vote.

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

const include = read('includes/rewards.php');
const api = read('api/rewards.php');
const js = read('assets/rewards.js');
const shell = read('includes/shell.php');
const script = read('assets/script.js');
const css = read('assets/polish.css');

console.log('\nrewards: module + migration');
for (const fn of [
    'rewards_kinds', 'rewards_normalize_member', 'rewards_ensure_member',
    'rewards_record', 'rewards_points', 'rewards_total_points',
    'rewards_pool_usd_cents', 'rewards_estimate_report'
]) {
    check(`includes/rewards.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(include));
}
check('migration exists', fs.existsSync(path.join(ROOT, 'migrations', '20261213_rewards.sql')));
check('schema.sql mirrors the rewards ledger', /CREATE TABLE IF NOT EXISTS rewards_ledger/.test(read('schema.sql')));
check('kinds are small goodwill points', /'view' => 1/.test(include) && /'vote' => 5/.test(include));

console.log('\nrewards: API');
check('API has a balance path', /balance=1/.test(api));
check('API has a record action', /case 'record'/.test(api));
check('API validates member ids', /rewards_normalize_member/.test(api));
check('API returns a share estimate', /rewards_estimate_report/.test(api));

console.log('\nrewards: client wiring');
check('client generates a member id', /localStorage\.getItem\(KEY\)/.test(js));
check('client reports activity', /api\/rewards\.php/.test(js));
check('client renders a widget', /rewards-widget/.test(js));
check('widget has a Share & earn action', /rewards-share/.test(js) && /report\('share'\)/.test(js));
check('shell loads the rewards client', /assets\/rewards\.js/.test(shell));
check('rewards is injected unconditionally (survives page script overrides)', /arena_asset\('assets\/rewards\.js'\)/.test(shell) && !/\[ 'assets\/app\.js', 'assets\/rewards\.js'\]/.test(shell));
check('vote flow awards points', /ArenaRewards\.report\('vote'\)/.test(script));
check('polish.css styles the widget', /\.rewards-widget/.test(css));

console.log(`\nrewards: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);

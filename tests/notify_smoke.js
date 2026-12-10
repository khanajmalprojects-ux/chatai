// Source-level smoke suite for push notifications (ad-blocker resistant).
//
// The whole point: notifications must work even when an ad blocker is active.
// Ad blockers strip injected third-party <script>/<iframe> tags; they cannot
// touch the browser's native Notification API or the push service. This suite
// pins that we use only native plumbing - a service worker + Notification API +
// the push manager - and never a third-party script for delivery.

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

const sw = read('sw.js');
const js = read('assets/notify.js');
const shell = read('includes/shell.php');
const css = read('assets/polish.css');

console.log('\nnotify: service worker');
check('sw registers a push handler', /addEventListener\('push'/.test(sw));
check('sw shows a native notification', /showNotification/.test(sw));
check('sw handles notification clicks', /addEventListener\('notificationclick'/.test(sw));
check('sw opens the app on click', /clients\.openWindow/.test(sw));
check('sw uses the favicon as the icon', /icon: 'assets\/favicon\.svg'/.test(sw));

console.log('\nnotify: native-only delivery');
check('module uses the Notification API', /'Notification' in window/.test(js));
check('module requests permission via a API', /Notification\.requestPermission/.test(js));
check('module wraps Web Push subscription', /pushManager\.subscribe/.test(js));
check('subscription is gated on VAPID,', /VAPID_PUBLIC/.test(js));
check('no third-party script is injected for delivery', !/<script\s+src=["']https?:/.test(js));

console.log('\nnotify: wiring');
check('shell loads the notify module', /assets\/notify\.js/.test(shell));
check('notify is injected unconditionally (survives page script overrides)', /<script src="assets\/notify\.js"/.test(shell) && /src="assets\/notify\.js"/.test(shell) && !/\[ 'assets\/app\.js', 'assets\/notify\.js'\]/.test(shell));
check('shell renders a notify toggle', /id="notify-toggle"/.test(shell));
check('toggle has a label', /notify-label/.test(shell));
check('toggle has a status dot', /notify-dot/.test(shell));
check('client binds the toggle', /getElementById\('notify-toggle'\)/.test(js));
check('polish.css styles the toggle', /\.notify-toggle/.test(css));

console.log(`\nnotify: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);

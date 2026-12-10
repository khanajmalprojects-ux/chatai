// Source-level smoke suite for the reveal-facts strip (Round 3 arena polish).
//
// After a vote the app now shows, next to the identity reveal, a small fact
// strip per side: the rating move and the measured latency. This is pure
// client-side work on script.js + polish.css, so a static suite fully covers
// the wiring - no PHP involved.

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

const script = read('assets/script.js');
const css = read('assets/polish.css');

console.log('\nreveal-facts: state + latency capture');
check('state tracks per-side latency', /latencyA: 0[\s\S]*?latencyB: 0/.test(script));
check('latency is captured after fill', /state\.latencyA = Number\(turnPayload\.ms_a\)/.test(script));
check('latency B is captured', /state\.latencyB = Number\(turnPayload\.ms_b\)/.test(script));

console.log('\nreveal-facts: renderer + wiring');
check('renderRevealFacts is defined', /const renderRevealFacts =/.test(script));
check('it is called after the vote', /renderRevealFacts\(result\)/.test(script));
check('it reads the result ratings', /result\[key\]/.test(script));
check('it formats Elo delta', /delta > 0 \? '\+'/.test(script) || /delta \> 0 \? '\+'/.test(script));
check('it reuses formatDuration for latency', /formatDuration\(ms\)/.test(script));
check('it injects a .reveal-facts container', /reveal-facts/.test(script));

console.log('\nreveal-facts: CSS');
check('polish.css styles the facts strip', /\.reveal-facts/.test(css));
check('polish.css styles a fact chip', /\.reveal-facts \.fact/.test(css));

console.log(`\nreveal-facts: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);

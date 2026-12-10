// Headless harness for the vote-gating decision in assets/app.js.
//
// Why this exists: a battle turn with one failed side used to be votable, because
// the only guard checked for BOTH sides failing. "A is better" on a turn where B
// returned a 429 measures nothing, and "both bad" is a lie about a model that
// merely ran out of quota - so those votes were landing in the leaderboard as if
// they were real signal. `node --check` cannot catch a logic mistake like that,
// and the two existing harnesses cover different modules, so this loads the real
// app.js against a DOM stub and asserts the decision on real payload shapes.

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'assets', 'app.js');

let passes = 0;
let failures = 0;
const failed = [];
const check = (label, ok, detail) => {
    if (ok) {
        passes++;
        console.log(`  PASS  ${label}`);
    } else {
        failures++;
        failed.push(label);
        console.log(`  FAIL  ${label}${detail !== undefined ? `  -> ${detail}` : ''}`);
    }
};

// Just enough DOM for app.js to finish booting. It is a shell module: theme,
// sidebar, history, command search, toast. None of that is under test here, but
// it all runs at load time and will throw on a missing global.
const documentStub = {
    body: { dataset: { page: 'battle' } },
    documentElement: { dataset: {} },
    querySelector: () => null,
    querySelectorAll: () => [],
    getElementById: () => null,
    createElement: () => ({ style: {}, classList: { add() {}, remove() {} }, appendChild() {}, setAttribute() {} }),
    addEventListener: () => {},
};

const context = {
    window: {
        location: { search: '', pathname: '/', hash: '', href: '' },
        setTimeout: () => 0,
        clearTimeout: () => {},
        addEventListener: () => {},
        matchMedia: () => ({ matches: false, addEventListener: () => {} }),
        localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
        history: { replaceState: () => {} },
    },
    document: documentStub,
    localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    matchMedia: () => ({ matches: false, addEventListener: () => {} }),
    history: { replaceState: () => {} },
    console,
    URLSearchParams,
    setTimeout: () => 0,
    clearTimeout: () => {},
    addEventListener: () => {},
};
context.globalThis = context;

vm.createContext(context);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), context, { filename: SCRIPT });

const shell = context.window.ArenaShell;
check('ArenaShell is exported', !!shell);
if (!shell || typeof shell.isTurnDegraded !== 'function') {
    console.log('\nisTurnDegraded is missing - the vote gate cannot be tested.');
    process.exit(1);
}

const turn = (a, b, extra = {}) => ({ turn: { response_a: a, response_b: b }, ...extra });

// ----------------------------------------------------------------- the gate
check('a complete turn is votable', shell.isTurnDegraded(turn('answer A', 'answer B')) === false);

// The regression: exactly one side empty used to pass the gate.
check('A answered and B empty is NOT votable', shell.isTurnDegraded(turn('answer A', '')) === true);
check('A empty and B answered is NOT votable', shell.isTurnDegraded(turn('', 'answer B')) === true);
check('both empty is NOT votable', shell.isTurnDegraded(turn('', '')) === true);

// Whitespace is still empty as far as a rendered column is concerned.
check('whitespace-only B is NOT votable', shell.isTurnDegraded(turn('answer A', '   ')) === true);

// The server flag is honoured even when both columns somehow have text, so a
// provider-side "degraded" verdict is never overridden by the client's own guess.
check('the server degraded flag is honoured', shell.isTurnDegraded(turn('a', 'b', { degraded: true })) === true);
check('degraded:false does not block a good turn', shell.isTurnDegraded(turn('a', 'b', { degraded: false })) === false);

// Missing or malformed payloads must fail closed, not open. A payload the client
// cannot read is not a payload it should trust for voting.
check('an empty payload is NOT votable', shell.isTurnDegraded({}) === true);
check('a null payload is NOT votable', shell.isTurnDegraded(null) === true);
check('a payload with no turn is NOT votable', shell.isTurnDegraded({ degraded: false }) === true);
check('an undefined payload is NOT votable', shell.isTurnDegraded(undefined) === true);

// ---------------------------------------------------------------- the notice
const bothMsg = shell.degradedNotice(turn('', ''));
check('both-failed notice names both', /both models/i.test(bothMsg), bothMsg);
check('both-failed notice mentions the disabled vote', /voting is off/i.test(bothMsg), bothMsg);

const oneMsg = shell.degradedNotice(turn('answer A', ''));
check('one-sided notice names the side that failed', /second model/i.test(oneMsg), oneMsg);
check('one-sided notice does not claim both failed', !/both models/i.test(oneMsg), oneMsg);

const otherMsg = shell.degradedNotice(turn('', 'answer B'));
check('the other side is named too', /first model/i.test(otherMsg), otherMsg);

// retry_after comes from the provider circuit breaker, so a present value is a
// real estimate and must be turned into minutes rather than shown as seconds.
const waited = shell.degradedNotice(turn('a', '', { retry_after: 125 }));
check('retry_after is rendered as whole minutes', /about 3 minutes/.test(waited), waited);

const oneMin = shell.degradedNotice(turn('a', '', { retry_after: 30 }));
check('a sub-minute wait still says at least 1 minute', /about 1 minute\./.test(oneMin), oneMin);

const none = shell.degradedNotice(turn('a', ''));
check('no retry_after gives a generic nudge', /try again in a moment/i.test(none), none);

const total = passes + failures;
console.log('\n' + '-'.repeat(62));
if (failures === 0) {
    console.log(`\x1b[32m\x1b[1mAll ${total} assertions passed.\x1b[0m`);
    process.exit(0);
}
console.log(`\x1b[31m\x1b[1m${failures} of ${total} assertions failed:\x1b[0m`);
failed.forEach((f) => console.log(`  - ${f}`));
process.exit(1);

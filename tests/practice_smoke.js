// Source-level smoke suite for the offline practice mode and the model-page
// value wiring.
//
// Neither behavior has a full DOM harness: script.js depends on a heavy battle
// DOM and model.js on a model fixtures API, so building a harness that boots
// them would duplicate most of the page. What can regress silently is the
// *wiring* — a renamed element id, a dropped branch, a misuse that leaves the
// toggle inert. This suite pins those contracts against the real sources, and
// is cheap to run alongside the other static suites.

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
const model = read('assets/model.js');
const modelPage = read('model.php');
const battlePage = read('includes/battle-page.php');

// --- Offline practice mode (assets/script.js) ---------------------------
console.log('\npractice: script.js wiring');

check('state carries a mockMode flag', /mockMode:\s*false/.test(script));
check('mock voices are defined', /MOCK_VOICES\s*=/.test(script));
check('a deterministic mock reply generator exists', /const mockReply\s*=/.test(script));
check('setPracticeMode drives the toggle + badge', /const setPracticeMode\s*=/.test(script));
check('runTurn branches on mockMode before requestChat', /if \(state\.mockMode\)[\s\S]*?mockReply\(/.test(script));
check('practice payloads carry practice: true', /practice:\s*true/.test(script));
check('the practice branch hides the vote panel', /if \(data\.practice\)[\s\S]*?els\.votePanel\.hidden\s*=\s*true/.test(script));
check('the practice branch never sets a battle id', /if \(data\.practice\)[\s\S]*?state\.battleId\s*=\s*null/.test(script));
check('the toggle is bound in init', /els\.practiceToggle\.addEventListener\('click', \(\) => setPracticeMode/.test(script));

// --- Model page value wiring (model.php + assets/model.js) ---------------
console.log('\npractice: model page value wiring');

for (const id of ['model-value', 'model-price-in', 'model-price-out', 'model-cost-blended', 'model-value-score']) {
    check(`model.php renders #${id}`, new RegExp(`id="${id}"`).test(modelPage));
}
check('model.php explains the value metric', /Value = Elo rating ÷ blended cost/.test(modelPage));

check('model.js caches the value elements', /'model-value'/.test(model) && /'model-price-in'/.test(model) && /'model-value-score'/.test(model));
check('model.js computes blended cost', /const blendedCost\s*=/.test(model));
check('model.js computes a value score', /const valueScore\s*=/.test(model));
check('model.js renders the value quick-stat', /els\.modelValue\.textContent/.test(model));
check('model.js updates the pricing card', /const updatePricingDetails\s*=/.test(model));
check('loadModel calls updatePricingDetails', /updatePricingDetails\(model\)/.test(model));

console.log(`\n${failures === 0 ? 'ALL PASS' : 'FAILURES'}  ${passes} passed, ${failures} failed\n`);
process.exit(failures === 0 ? 0 : 1);

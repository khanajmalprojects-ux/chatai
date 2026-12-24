// Source-level smoke suite for the chatfx layer (modern chat micro-UI).
//
// chatfx.css is the last-loaded stylesheet; chatfx.js is a DOM enhancer wired
// onto the battle, direct, compare and workspace pages. Static checks cover:
// the stylesheet hooks the JS emits, the JS guards its progressive enhancement,
// and every page that renders chat loads the module.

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

const css = read('assets/chatfx.css');
const js = read('assets/chatfx.js');
const shell = read('includes/shell.php');
const battlePage = read('includes/battle-page.php');
const script = read('assets/script.js');
const workspace = read('assets/workspace.js');

console.log('\nchatfx: stylesheet');
check('chatfx.css styles the streaming caret', /\.response-stream-text\.is-streaming::after/.test(css)
    && /\.ws-stream-text\.is-streaming::after/.test(css));
check('chatfx.css styles the scroll pill', /\.scroll-bottom-pill\s*\{/.test(css));
check('chatfx.css styles the source rail', /\.source-rail\s*\{/.test(css) && /\.source-pop\s*\{/.test(css));
check('chatfx.css styles follow-up chips', /\.followup-chip\s*\{/.test(css));
check('chatfx.css styles the code preview button and frame', /\.code-preview-btn\s*\{/.test(css)
    && /\.code-preview-frame\s*\{/.test(css));
check('chatfx.css styles the workspace action row', /\.fx-msg-actions\s*\{/.test(css)
    && /\.fx-action\s*\{/.test(css));
check('chatfx.css has a composer focus ring', /\.prompt-composer:focus-within/.test(css)
    && /\.followup-composer:focus-within/.test(css)
    && /\.ws-composer:focus-within/.test(css));
check('chatfx.css respects reduced motion', /prefers-reduced-motion:\s*reduce/.test(css));

console.log('\nchatfx: module');
check('chatfx.js is an IIFE module', /\(\(\) => \{/.test(js) && /window\.ArenaChatFX/.test(js));
check('scroll pill anchors on the chat turn containers', /battle-turns/.test(js)
    && /direct-turns/.test(js) && /compare-turns/.test(js));
check('code preview uses a sandboxed iframe', /setAttribute\('sandbox', ''\)/.test(js)
    && /srcdoc/.test(js));
check('code preview is skipped when a live web preview exists', /web-preview/.test(js));
check('battle panels get a speak button injection', /speak-button/.test(js) && /SpeechSynthesisUtterance/.test(js));
check('battle copy button morphs to a check', /is-copied/.test(js));
check('enhancement is mutation-observer driven', /MutationObserver/.test(js));
check('workspace bubbles get copy/speak actions', /ws-assistant/.test(js) && /ws-msg-head/.test(js));

console.log('\nchatfx: wiring');
check('shell.php loads chatfx.css last', /lumen-apply\.css'\)\) \?>">\s*\n\s*<link rel="stylesheet" href="<\?= arena_escape\(arena_asset\('assets\/chatfx\.css'\)\)/.test(shell)
    || (shell.indexOf('chatfx.css') > shell.indexOf('lumen-apply.css')));
check('ASSET_VERSION was bumped for the new assets', /ASSET_VERSION', '7'/.test(shell));
for (const [name, src] of [
    ['battle pages', battlePage],
    ['direct.php', read('direct.php')],
    ['compare.php', read('compare.php')],
    ['workspace.php', read('workspace.php')]
]) {
    check(`${name} loads chatfx.js`, src.includes('assets/chatfx.js'));
}

console.log('\nchatfx: renderer cooperation');
check('battle citations render the source rail', /className = 'source-rail'/.test(script)
    && /className = 'source-pill'/.test(script));
check('battle stream node carries is-streaming', /response-stream-text is-streaming/.test(script));
check('workspace clears is-streaming after the stream', /classList\.remove\('is-streaming'\)/.test(workspace));

console.log(`\nchatfx: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);

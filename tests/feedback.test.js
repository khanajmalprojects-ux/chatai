/**
 * Headless check for assets/feedback.js.
 *
 * No browser is attached to this session, so the module is loaded against a
 * minimal DOM stub and a fake fetch, and its behaviour is asserted directly:
 * which reason set it renders, how selection and the save button interact, and
 * that it recovers cleanly from a failed request.
 *
 * Run: node tests/feedback.test.js
 */
const fs = require('fs');
const path = require('path');
const assert = require('assert');

class FakeElement {
    constructor(id) {
        this.id = id;
        this.value = '';
        this.hidden = id === 'feedback-panel';
        this.textContent = '';
        this.disabled = false;
        this.children = [];
        this.listeners = {};
        this.attributes = {};
        this.className = '';
    }
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
    removeEventListener() {}
    setAttribute(k, v) { this.attributes[k] = v; }
    getAttribute(k) { return this.attributes[k]; }
    querySelectorAll() { return this.inputs || []; }
    replaceChildren() { this.children = []; }
    appendChild(node) { this.children.push(node); return node; }
    dispatch(type) { (this.listeners[type] || []).forEach((fn) => fn({ target: this })); }
}

const elements = {};
const byId = (id) => (elements[id] ||= new FakeElement(id));

global.document = {
    readyState: 'complete',
    getElementById: byId,
    createElement: (tag) => {
        const el = new FakeElement(tag);
        if (tag === 'input') {
            el.checked = false;
            el.type = 'checkbox';
        }
        return el;
    },
    addEventListener: () => {},
};
global.window = {};

/* Every checkbox the module created, flattened, for querySelectorAll('input'). */
const allCheckboxes = (root) => root.children.flatMap((c) => (c.children || []));
const wireInputs = (root) => {
    const inputs = allCheckboxes(root);
    root.inputs = inputs;
    return inputs;
};

/* Queue-driven fake fetch, so each test can script the next response. */
let responses = [];
let fetchCalls = [];
global.fetch = async (url, options) => {
    fetchCalls.push({ url: String(url), options: options || {} });
    const next = responses.shift();
    if (!next) throw new Error('unexpected fetch');
    if (next.networkError) throw new Error('network down');
    return {
        ok: next.ok !== false,
        json: async () => next.body || {},
    };
};

const src = fs.readFileSync(path.join(__dirname, '..', 'assets', 'feedback.js'), 'utf8');
new Function(src)();

const feedback = global.window.arenaFeedback;
assert.ok(feedback, 'the module must publish window.arenaFeedback');

let passed = 0;
const failures = [];
const check = (label, fn) => {
    try {
        fn();
        passed++;
        console.log(`  \x1b[32mPASS\x1b[0m  ${label}`);
    } catch (err) {
        failures.push(`${label} -> ${err.message}`);
        console.log(`  \x1b[31mFAIL\x1b[0m  ${label}  -> ${err.message}`);
    }
};

const reasonSet = (outcome) => ({
    ok: true,
    battle_id: 7,
    context: 'winner_a',
    outcome,
    reasons:
        outcome === 'both_bad'
            ? [{ slug: 'refused', label: 'Refused or deflected', applies_to: 'both' }]
            : [
                  { slug: 'more_coherent', label: 'More coherent', applies_to: 'winner' },
                  { slug: 'more_helpful', label: 'More helpful', applies_to: 'winner' },
              ],
    selected: [],
});

const run = async () => {
    /* ---------------------------------------------------------------- */
    console.log('\n\x1b[1mfeedback: loading the reason set\x1b[0m');

    responses = [{ body: reasonSet('winner') }];
    await feedback.openFor(7);
    const root = byId('feedback');
    const options = byId('feedback-options');
    wireInputs(options);

    check('the panel is revealed after a vote', () => assert.strictEqual(root.hidden, false));
    check('one chip is rendered per reason', () => assert.strictEqual(options.children.length, 2));
    check('the chip labels come from the server', () =>
        assert.strictEqual(options.children[0].children[1].textContent, 'More coherent'));
    check('the question is the default for a normal win', () =>
        assert.strictEqual(byId('feedback-question').textContent, 'Why did you pick that one?'));
    check('the panel starts closed', () => assert.strictEqual(byId('feedback-panel').hidden, true));
    check('save is disabled with nothing selected', () =>
        assert.strictEqual(byId('feedback-save').disabled, true));

    console.log('\n\x1b[1mfeedback: selection\x1b[0m');
    const [first, second] = options.children.map((c) => c.children[0]);
    first.checked = true;
    first.dispatch('change');
    check('ticking a box enables save', () => assert.strictEqual(byId('feedback-save').disabled, false));
    check('the status counts the selection', () =>
        assert.strictEqual(byId('feedback-status').textContent, '1 reason selected'));
    second.checked = true;
    second.dispatch('change');
    check('the count is pluralised for more than one', () =>
        assert.strictEqual(byId('feedback-status').textContent, '2 reasons selected'));
    first.checked = false;
    first.dispatch('change');
    check('unticking updates the count', () =>
        assert.strictEqual(byId('feedback-status').textContent, '1 reason selected'));
    second.checked = false;
    second.dispatch('change');
    check('clearing the selection disables save again', () =>
        assert.strictEqual(byId('feedback-save').disabled, true));
    check('clearing the selection clears the status', () =>
        assert.strictEqual(byId('feedback-status').textContent, ''));

    console.log('\n\x1b[1mfeedback: the outcome changes the question and the reasons\x1b[0m');
    responses = [{ body: reasonSet('both_bad') }];
    await feedback.openFor(8);
    check('a both-bad vote asks a different question', () =>
        assert.strictEqual(byId('feedback-question').textContent, 'What was wrong with both?'));
    check('a both-bad vote renders only both-bad reasons', () =>
        assert.strictEqual(byId('feedback-options').children.length, 1));
    check('the previous selection is discarded', () =>
        assert.strictEqual(feedback.state.selected.size, 0));

    console.log('\n\x1b[1mfeedback: saving\x1b[0m');
    wireInputs(byId('feedback-options'));
    const only = byId('feedback-options').children[0].children[0];
    only.checked = true;
    only.dispatch('change');
    responses = [{ body: { ok: true, saved: ['refused'], rejected: [] } }];
    await feedback.save();
    check('a successful save confirms in the status', () =>
        assert.strictEqual(byId('feedback-status').textContent, 'Thanks — recorded.'));
    check('save is disabled after a successful save', () =>
        assert.strictEqual(byId('feedback-save').disabled, true));
    check('the boxes are locked so the answers cannot be silently lost', () =>
        assert.strictEqual(only.disabled, true));
    check('the toggle is locked too', () => assert.strictEqual(byId('feedback-toggle').disabled, true));

    console.log('\n\x1b[1mfeedback: a failed save is recoverable\x1b[0m');
    responses = [{ body: reasonSet('winner') }];
    await feedback.openFor(9);
    check('reset re-enables the toggle', () => assert.strictEqual(byId('feedback-toggle').disabled, false));
    wireInputs(byId('feedback-options'));
    const a = byId('feedback-options').children[0].children[0];
    a.checked = true;
    a.dispatch('change');
    responses = [{ ok: false, body: { ok: false, error: 'Nope.' } }];
    await feedback.save();
    check('a rejected save shows the server message', () =>
        assert.strictEqual(byId('feedback-status').textContent, 'Nope.'));
    check('a rejected save leaves the box ticked so it can be retried', () =>
        assert.strictEqual(a.disabled, false));
    check('a rejected save leaves save enabled', () =>
        assert.strictEqual(byId('feedback-save').disabled, false));

    console.log('\n\x1b[1mfeedback: it never breaks the page\x1b[0m');
    responses = [{ networkError: true }];
    await feedback.openFor(10);
    check('a network failure leaves the panel hidden', () =>
        assert.strictEqual(byId('feedback').hidden, true));
    responses = [{ ok: false, body: {} }];
    await feedback.openFor(11);
    check('a 4xx leaves the panel hidden', () => assert.strictEqual(byId('feedback').hidden, true));
    responses = [{ body: { ok: true, outcome: 'winner', reasons: [], selected: [] } }];
    await feedback.openFor(12);
    check('an empty reason set leaves the panel hidden', () =>
        assert.strictEqual(byId('feedback').hidden, true));
    await feedback.openFor(0);
    await feedback.openFor(-1);
    check('a missing battle id is ignored', () => assert.strictEqual(feedback.state.battleId, 0));
    check('a missing battle id leaves the panel hidden', () =>
        assert.strictEqual(byId('feedback').hidden, true));

    // Nothing selected and no battle loaded: save() must not hit the network.
    const before = fetchCalls.length;
    await feedback.save();
    check('save with nothing selected makes no request', () =>
        assert.strictEqual(fetchCalls.length, before));

    // A second save after a successful one must not double-post either.
    responses = [{ body: reasonSet('winner') }];
    await feedback.openFor(20);
    wireInputs(byId('feedback-options'));
    const pick = byId('feedback-options').children[0].children[0];
    pick.checked = true;
    pick.dispatch('change');
    responses = [{ body: { ok: true, saved: ['more_coherent'], rejected: [] } }];
    await feedback.save();
    const afterFirstSave = fetchCalls.length;
    await feedback.save();
    check('a repeated save does not re-post', () => assert.strictEqual(fetchCalls.length, afterFirstSave));

    // The request the module actually builds.
    const post = fetchCalls[fetchCalls.length - 1];
    check('save posts JSON to api/feedback.php', () => {
        assert.strictEqual(post.url, 'api/feedback.php');
        assert.strictEqual(post.options.method, 'POST');
    });
    check('save sends the battle id and the ticked reasons', () => {
        const body = JSON.parse(post.options.body);
        assert.strictEqual(body.battle_id, 20);
        assert.deepStrictEqual(body.reasons, ['more_coherent']);
    });

    console.log('\n' + '-'.repeat(62));
    if (failures.length === 0) {
        console.log(`\x1b[32m\x1b[1mAll ${passed} assertions passed.\x1b[0m\n`);
        process.exit(0);
    }
    console.log(`\x1b[31m\x1b[1m${failures.length} of ${passed + failures.length} assertions failed:\x1b[0m`);
    failures.forEach((f) => console.log(`  - ${f}`));
    process.exit(1);
};

run();

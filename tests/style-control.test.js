/**
 * Headless check for assets/style-control.js.
 *
 * There is no browser attached to this session, so the module is loaded against
 * a minimal DOM stub and its pure logic - the payload it builds, the way it
 * adopts the server's resolution, and the temperature quantisation - is asserted
 * directly.
 *
 * Run: node tests/style-control.test.js
 */
const fs = require('fs');
const path = require('path');
const assert = require('assert');

/* ------------------------------------------------------------------ *
 * Minimal DOM stub - just enough for the module to initialise.
 * ------------------------------------------------------------------ */

class FakeElement {
    constructor(id) {
        this.id = id;
        this.value = '';
        this.hidden = id === 'style-panel';
        this.textContent = '';
        this.maxLength = 0;
        this.children = [];
        this.listeners = {};
        this.title = '';
        this.attributes = {};
        this.focused = false;
    }
    addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
    setAttribute(k, v) { this.attributes[k] = v; }
    getAttribute(k) { return this.attributes[k]; }
    focus() { this.focused = true; }
    replaceChildren() { this.children = []; }
    appendChild(node) { this.children.push(node); return node; }
    dispatch(type) { (this.listeners[type] || []).forEach((fn) => fn({ target: this })); }
}

const elements = {};
const byId = (id) => (elements[id] ||= new FakeElement(id));

global.document = {
    readyState: 'complete',
    getElementById: byId,
    createElement: () => new FakeElement('option'),
    addEventListener: () => {},
};
global.window = {};
global.fetch = async () => ({
    ok: true,
    json: async () => ({
        ok: true,
        limits: {
            prompt_max: 600,
            temperature_min: 0,
            temperature_max: 2,
            temperature_step: 0.1,
            default_temperature: 0.7,
        },
        presets: [
            { slug: 'default', label: 'Default', prompt: '' },
            { slug: 'concise', label: 'Concise', prompt: 'Answer as briefly as possible.' },
            { slug: 'eli5', label: 'ELI5', prompt: 'Explain to a curious twelve-year-old.' },
        ],
    }),
});

const src = fs.readFileSync(path.join(__dirname, '..', 'assets', 'style-control.js'), 'utf8');
// eslint-disable-next-line no-new-func
new Function(src)();

const arenaStyle = global.window.arenaStyle;
assert.ok(arenaStyle, 'the module must publish window.arenaStyle');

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

const run = async () => {
    await arenaStyle.load();

    console.log('\n\x1b[1mstyle-control: config load\x1b[0m');
    check('the toggle is revealed once presets arrive', () => assert.strictEqual(byId('style-toggle').hidden, false));
    check('every preset becomes an option', () => assert.strictEqual(byId('style-preset').children.length, 3));
    check('the option labels come from the server', () =>
        assert.strictEqual(byId('style-preset').children[1].textContent, 'Concise'));
    check('the default preset is selected', () => assert.strictEqual(byId('style-preset').value, 'default'));
    check('the slider is seeded with the server default', () =>
        assert.strictEqual(byId('style-temperature').value, '0.7'));
    check('the slider bounds come from the server', () => {
        assert.strictEqual(byId('style-temperature').min, '0');
        assert.strictEqual(byId('style-temperature').max, '2');
    });
    check('the prompt maxlength comes from the server', () =>
        assert.strictEqual(byId('style-prompt').maxLength, 600));
    check('the readout shows the default temperature', () =>
        assert.strictEqual(byId('style-temperature-value').textContent, '0.7'));

    console.log('\n\x1b[1mstyle-control: payload\x1b[0m');
    check('an untouched composer sends only the temperature', () =>
        assert.deepStrictEqual(arenaStyle.payload(), { temperature: 0.7 }));
    check('the default preset is not sent', () => assert.ok(!('style_preset' in arenaStyle.payload())));

    byId('style-preset').value = 'concise';
    check('a chosen preset is sent', () => assert.strictEqual(arenaStyle.payload().style_preset, 'concise'));

    byId('style-prompt').value = '  Answer in French.  ';
    check('a trimmed custom prompt is sent', () =>
        assert.strictEqual(arenaStyle.payload().style_prompt, 'Answer in French.'));

    byId('style-prompt').value = '   ';
    check('a whitespace-only prompt is not sent', () => assert.ok(!('style_prompt' in arenaStyle.payload())));

    console.log('\n\x1b[1mstyle-control: temperature\x1b[0m');
    byId('style-temperature').value = '1.25';
    byId('style-temperature').dispatch('input');
    check('the readout follows the slider', () =>
        assert.strictEqual(byId('style-temperature-value').textContent, '1.3'));
    check('the payload is quantised to the step', () =>
        assert.strictEqual(arenaStyle.payload().temperature, 1.3));

    byId('style-temperature').value = '2';
    assert.strictEqual(arenaStyle.payload().temperature, 2);
    byId('style-temperature').value = '0';
    check('the ends of the range are allowed', () => assert.strictEqual(arenaStyle.payload().temperature, 0));

    console.log('\n\x1b[1mstyle-control: adopt()\x1b[0m');
    byId('style-preset').value = 'concise';
    byId('style-temperature').value = '2';
    arenaStyle.adopt({ temperature: 0.4, preset: 'eli5' });
    check('adopt applies the server temperature', () =>
        assert.strictEqual(byId('style-temperature').value, '0.4'));
    check('adopt applies the server preset', () =>
        assert.strictEqual(byId('style-preset').value, 'eli5'));

    arenaStyle.adopt({ temperature: 0.4, preset: 'removed-in-v2' });
    check('adopt ignores a preset the server no longer offers', () =>
        assert.strictEqual(byId('style-preset').value, 'eli5'));
    arenaStyle.adopt(null);
    arenaStyle.adopt('nonsense');
    check('adopt tolerates junk without throwing', () =>
        assert.strictEqual(byId('style-preset').value, 'eli5'));

    console.log('\n\x1b[1mstyle-control: toggle label\x1b[0m');
    byId('style-preset').value = 'concise';
    byId('style-prompt').value = 'Answer in French.';
    byId('style-temperature').value = '1.2';
    byId('style-temperature').dispatch('input');
    check('the collapsed label summarises the active settings', () =>
        assert.strictEqual(byId('style-toggle-label').textContent, 'Style · Concise · custom · temp 1.2'));

    byId('style-preset').value = 'default';
    byId('style-prompt').value = '';
    byId('style-temperature').value = '0.7';
    byId('style-temperature').dispatch('input');
    check('the label falls back to plain "Style" when nothing is set', () =>
        assert.strictEqual(byId('style-toggle-label').textContent, 'Style'));

    console.log('\n\x1b[1mstyle-control: panel\x1b[0m');
    byId('style-toggle').dispatch('click');
    check('the toggle opens the panel', () => assert.strictEqual(byId('style-panel').hidden, false));
    check('aria-expanded is kept in step', () =>
        assert.strictEqual(byId('style-toggle').getAttribute('aria-expanded'), 'true'));
    byId('style-toggle').dispatch('click');
    check('the toggle closes the panel', () => assert.strictEqual(byId('style-panel').hidden, true));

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

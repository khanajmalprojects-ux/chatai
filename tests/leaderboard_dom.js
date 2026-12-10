// Headless harness for assets/leaderboard.js.
//
// The point is to catch ReferenceErrors and unhandled rejections, which is the
// bug class that bit updateMeta: it read a `models` variable that only existed
// inside render(), so every render threw and the count line silently never
// appeared. `node --check` cannot see that - it only parses.
//
// A permissive DOM stub stands in for the browser: any element id resolves to a
// recording element, so the script can run to completion and we can assert on
// what it wrote. A real fetch is served by a fixture we control.

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'assets', 'leaderboard.js');
const FIXTURE = process.argv[3] || path.join(__dirname, 'leaderboard-fixture.json');

let failures = 0;
let passes = 0;
const check = (label, ok, detail) => {
    if (ok) {
        passes++;
        console.log(`  PASS  ${label}`);
    } else {
        failures++;
        console.log(`  FAIL  ${label}${detail ? `  -> ${detail}` : ''}`);
    }
};

const makeElement = (tag = 'div') => {
    const classes = new Set();
    const el = {
        tagName: String(tag).toUpperCase(),
        children: [],
        attributes: {},
        listeners: {},
        dataset: {},
        style: {},
        _text: '',
        className: '',
        // The real DOMTokenList: add/remove/toggle/contains. `toggle(x, force)`
        // adds when force is true and removes when false, and both `toggle(x)`
        // and `toggle(x, cond)` are used in the wild.
        classList: {
            add: (...names) => names.forEach((n) => classes.add(n)),
            remove: (...names) => names.forEach((n) => classes.delete(n)),
            contains: (name) => classes.has(name),
            toggle: (name, force) => {
                const on = force === undefined ? !classes.has(name) : Boolean(force);
                if (on) classes.add(name);
                else classes.delete(name);
                return on;
            },
            get length() { return classes.size; },
        },
        get textContent() {
            // The real DOM turns `el.textContent = x` into a text node, so any
            // element appended afterwards sits after it. Model that with a
            // persistent _text rather than swapping _text for children, or an
            // element that gets text and then a child loses its text here.
            return this._text + this.children.map((c) => c.textContent ?? '').join('');
        },
        set textContent(v) {
            this._text = String(v);
            this.children = [];
        },
        setAttribute(name, value) { this.attributes[name] = value; },
        getAttribute(name) { return this.attributes[name] ?? null; },
        hasAttribute(name) { return Object.hasOwn(this.attributes, name); },
        appendChild(child) { this.children.push(child); return child; },
        append(...kids) { kids.forEach((k) => this.children.push(k)); },
        replaceChildren(...kids) { this.children = kids; this._text = ''; },
        addEventListener(name, fn) { (this.listeners[name] ||= []).push(fn); },
        removeEventListener() {},
        remove() {},
        contains() { return false; },
        closest() { return null; },
        querySelectorAll() { return []; },
        querySelector() { return null; },
        focus() {},
        click() { (this.listeners.click || []).forEach((fn) => fn({ target: this })); },
        set disabled(v) { this.attributes.disabled = v; },
        get disabled() { return this.attributes.disabled === true; },
        set value(v) { this._value = v; },
        get value() { return this._value ?? ''; },
        set checked(v) { this.attributes.checked = v; },
        get checked() { return this.attributes.checked === true; },
    };
    return el;
};

const byId = new Map();
const document = {
    getElementById(id) {
        if (!byId.has(id)) byId.set(id, makeElement());
        return byId.get(id);
    },
    createElement: (tag) => makeElement(tag),
    createElementNS: (_ns, tag) => makeElement(tag),
    createTextNode: (t) => ({ textContent: String(t), children: [] }),
    querySelectorAll: (sel) => {
        if (sel.includes('[data-arena]')) return arenaTabs;
        if (sel.includes('[data-category]')) return categoryTabs;
        if (sel.includes('[data-rating]')) return ratingTabs;
        if (sel.includes('.sr-only')) return [makeElement('input')];
        return [];
    },
    querySelector: () => null,
    addEventListener() {},
    body: makeElement('body'),
    documentElement: makeElement('html'),
};

// The script binds filter controls by id and wires tab buttons; stub both with
// known ids so the bindings have something to attach to.
['filter-license', 'filter-price', 'filter-context'].forEach((id) => document.getElementById(id));

const makeTab = (attrs) => Object.assign(makeElement('button'), { dataset: attrs });
const arenaTabs = [
    makeTab({ arena: 'text' }),
    makeTab({ arena: 'code' }),
    makeTab({ arena: 'vision' }),
];
const categoryTabs = [makeTab({ category: 'overall' }), makeTab({ category: 'coding' })];
const ratingTabs = [makeTab({ rating: 'elo' }), makeTab({ rating: 'bt' })];

const fixture = JSON.parse(fs.readFileSync(FIXTURE, 'utf8'));

const requestedUrls = [];
const fetchImpl = async (url) => {
    requestedUrls.push(String(url));
    const body = typeof fixture === 'function' ? fixture(String(url)) : fixture;
    return {
        ok: true,
        status: 200,
        text: async () => JSON.stringify(body),
    };
};

const unhandled = [];
const sandbox = {
    document,
    window: { location: { href: '' } },
    console,
    fetch: fetchImpl,
    URLSearchParams,
    Set,
    Number,
    Date,
    Array,
    Object,
    String,
    Boolean,
    Math,
    JSON,
    Promise,
    setTimeout,
    clearTimeout,
    addEventListener() {},
};
sandbox.globalThis = sandbox;
sandbox.self = sandbox;
vm.createContext(sandbox);
process.on('unhandledRejection', (reason) => unhandled.push(String(reason)));

const src = fs.readFileSync(SCRIPT, 'utf8');
vm.runInContext(src, sandbox, { filename: SCRIPT });

// Let the initial load() promise settle.
const settle = () => new Promise((r) => setTimeout(r, 60));

(async () => {
    await settle();
    await settle();

    console.log(`\nleaderboard.js (${path.basename(SCRIPT)})`);
    check('no ReferenceError during boot', unhandled.length === 0, unhandled.join(' | '));
    check('an API request was made', requestedUrls.length > 0, requestedUrls.join(', '));

    const count = document.getElementById('leaderboard-count');
    check(
        'the count line was written',
        count.textContent.length > 0,
        `textContent=${JSON.stringify(count.textContent)}`
    );
    check(
        'the count line shows the number of models',
        /\d+ model/.test(count.textContent),
        JSON.stringify(count.textContent)
    );

    const rows = document.getElementById('leaderboard-rows');
    const rendered = rows.children.filter((c) => c.tagName === 'TR');
    check('rows were rendered', rendered.length > 0, `got ${rendered.length} rows`);

    // If the script hit its own catch block, the reason is in the status row.
    // Surface it verbatim, otherwise a failure only reports "Unavailable".
    if (count.textContent === 'Unavailable') {
        const message = rendered
            .flatMap((row) => row.children)
            .map((cell) => cell.textContent)
            .join(' ')
            .trim();
        console.log(`  \n  the script reported: ${message}\n`);
    }

    const statModels = document.getElementById('stat-models');
    check('the stat tiles were filled', statModels.textContent !== '', JSON.stringify(statModels.textContent));

    // Exercise the price-filter disclosure path.
    console.log(`\n  count line reads: ${JSON.stringify(count.textContent)}`);

    // Exercise the price-filter disclosure path. A price ceiling cannot exclude
    // models with no recorded price, so the count line has to say so rather than
    // implying the visible rows are every model inside the budget.
    console.log(`\n  price disclosure`);

    const beforeFilter = document.getElementById('leaderboard-count').textContent;
    check(
        'no disclosure is shown when no price filter is active',
        !/no published price/.test(beforeFilter),
        JSON.stringify(beforeFilter)
    );

    const priceSelect = document.getElementById('filter-price');
    priceSelect.value = '2';
    (priceSelect.listeners.change || []).forEach((fn) => fn({ target: priceSelect }));
    await settle();
    await settle();

    const afterFilter = document.getElementById('leaderboard-count').textContent;
    console.log(`  count line reads: ${JSON.stringify(afterFilter)}`);

    check('the price filter was sent to the API', requestedUrls.some((u) => u.includes('max_price=2')), requestedUrls.join(', '));
    check(
        'the price gap is disclosed',
        /no published price/.test(afterFilter),
        JSON.stringify(afterFilter)
    );
    check(
        'the disclosure still reports the model count',
        /\d+ models/.test(afterFilter),
        JSON.stringify(afterFilter)
    );

    // Clearing the filter must retract the disclosure rather than leave it
    // stale next to a full list.
    priceSelect.value = '';
    (priceSelect.listeners.change || []).forEach((fn) => fn({ target: priceSelect }));
    await settle();
    await settle();

    const afterClear = document.getElementById('leaderboard-count').textContent;
    check(
        'clearing the filter retracts the disclosure',
        !/no published price/.test(afterClear),
        JSON.stringify(afterClear)
    );

    const failed = failures;
    console.log(`\n${'-'.repeat(58)}`);
    if (failed === 0) {
        console.log(`All ${passes} assertions passed.`);
        process.exit(0);
    }
    console.log(`${failed} of ${passes + failed} assertions failed.`);
    process.exit(1);
})();

// Headless harness for assets/direct.js, focused on the "Max" (router) path.
//
// Why this exists: Max adds a mode that is not a model id, so every guard in the
// file that used to read `state.model` has to account for `state.isMax` as well.
// Getting that wrong is silent - the page still renders - and the worst case is
// a router response labelled with an unrelated model's name, which is exactly
// the misattribution Max exists to avoid.
//
// `node --check` cannot detect that class of mistake, so the module is executed
// against a DOM stub and a fixture roster, and the outgoing request bodies are
// asserted.

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'assets', 'direct.js');
const FIXTURE = process.argv[3] || path.join(__dirname, 'direct-fixture.json');

let passes = 0;
let failures = 0;
const failures_ = [];
const check = (label, ok, detail) => {
    if (ok) {
        passes++;
        console.log(`  PASS  ${label}`);
    } else {
        failures++;
        failures_.push(label);
        console.log(`  FAIL  ${label}${detail !== undefined ? `  -> ${detail}` : ''}`);
    }
};

const makeElement = (tag = 'div') => {
    const classes = new Set();
    return {
        tagName: String(tag).toUpperCase(),
        children: [],
        attributes: {},
        listeners: {},
        dataset: {},
        style: {},
        _text: '',
        _value: '',
        hidden: false,
        disabled: false,
        readOnly: false,
        className: '',
        classList: {
            add: (...n) => n.forEach((x) => classes.add(x)),
            remove: (...n) => n.forEach((x) => classes.delete(x)),
            contains: (n) => classes.has(n),
            toggle: (n, force) => {
                const on = force === undefined ? !classes.has(n) : Boolean(force);
                if (on) classes.add(n); else classes.delete(n);
                return on;
            },
        },
        get textContent() {
            return this._text + this.children.map((c) => c.textContent ?? '').join('');
        },
        set textContent(v) { this._text = String(v); this.children = []; },
        get value() { return this._value; },
        set value(v) {
            this._value = String(v);
            // Mirror the real <select>: assigning a value that is not an option
            // leaves the selection empty, which is how a bad deep link surfaces.
            if (this._options) {
                this._selectedValue = this._options.includes(this._value) ? this._value : '';
            }
        },
        _options: null,
        _selectedValue: '',
        setAttribute(n, v) { this.attributes[n] = v; },
        getAttribute(n) { return this.attributes[n] ?? null; },
        removeAttribute(n) { delete this.attributes[n]; },
        hasAttribute(n) { return Object.hasOwn(this.attributes, n); },
        appendChild(c) { this.children.push(c); return c; },
        append(...k) { k.forEach((x) => this.children.push(x)); },
        replaceChildren(...k) { this.children = k; this._text = ''; },
        addEventListener(n, fn) { (this.listeners[n] ||= []).push(fn); },
        removeEventListener() {},
        remove() {},
        contains() { return false; },
        closest() { return null; },
        querySelectorAll() { return []; },
        querySelector() { return null; },
        focus() {},
        scrollIntoView() {},
        scrollTo() {},
        getBoundingClientRect: () => ({ top: 0, left: 0, width: 0, height: 0 }),
        lastElementChild: null,
        firstElementChild: null,
        click() { (this.listeners.click || []).forEach((fn) => fn({ target: this, preventDefault() {} })); },
        // Fire a listener the way a submit button would.
        submit() { (this.listeners.submit || []).forEach((fn) => fn({ preventDefault() {}, target: this })); },
    };
};

const byId = new Map();
const get = (id) => {
    if (!byId.has(id)) byId.set(id, makeElement());
    return byId.get(id);
};

const document = {
    getElementById: get,
    createElement: (tag) => makeElement(tag),
    createElementNS: (_ns, tag) => makeElement(tag),
    createTextNode: (t) => ({ textContent: String(t), children: [] }),
    querySelectorAll: () => [],
    querySelector: () => null,
    addEventListener() {},
    body: makeElement('body'),
    documentElement: makeElement('html'),
};

const fixture = JSON.parse(fs.readFileSync(FIXTURE, 'utf8'));

const requests = [];
const fetchImpl = async (url, options) => {
    // ArenaResponse.apiFetch(url, payload) passes the payload as the second
    // argument, not as a RequestInit, so record it as sent verbatim.
    const method = (options && options.method) || 'POST';
    requests.push({
        url: String(url),
        method,
        body: options && options.body ? JSON.parse(options.body) : (options || null),
    });
    const isModels = String(url).includes('api/models.php');
    const payload = isModels
        ? { ok: true, models: fixture.models }
        : {
            ok: true,
            battle_id: 501,
            mode: 'direct',
            ranked: false,
            category: 'unranked',
            style: { temperature: 0.7, max_tokens: 1024, preset: 'default' },
            model_a: { id: 22, name: 'Routed Answer', response: 'hi', error: null, latency_ms: 5 },
            model_b: { id: 22, name: 'Routed Answer', response: '', error: null },
            turn: { index: 1, prompt: 'hi', response_a: 'hi', response_b: '', ms_a: 5 },
        };
    return { ok: true, status: 200, headers: new Map([['content-type', 'application/json']]), text: async () => JSON.stringify(payload) };
};

const created = [];
const ArenaResponse = {
    autoResize() {},
    ApiError: class ApiError extends Error {},
    async apiFetch(url, options) {
        const response = await fetchImpl(url, options);
        return JSON.parse(await response.text());
    },
    async apiFetchStream(url, payload, onToken) {
        const response = await fetchImpl(url, { method: 'POST', body: JSON.stringify(payload) });
        return JSON.parse(await response.text());
    },
    createResponsePanel({ title, subtitle }) {
        const panel = makeElement('div');
        const heading = makeElement('h3');
        const sub = makeElement('p');
        heading.textContent = title || '';
        sub.textContent = subtitle || '';
        panel.append(heading, sub);
        created.push({ title, subtitle, panel });
        return { panel, heading, setTitle: () => {}, setSubtitle: () => {} };
    },
    fillResponsePanel() {},
};

const unhandled = [];
process.on('unhandledRejection', (reason) => unhandled.push(String(reason)));

const sandbox = {
    document,
    window: { location: { search: '' }, ArenaResponse, addEventListener() {} },
    console,
    fetch: fetchImpl,
    URLSearchParams,
    Set, Map, Number, Date, Array, Object, String, Boolean, Math, JSON, Promise,
    setTimeout, clearTimeout, addEventListener() {},
};
sandbox.globalThis = sandbox;
sandbox.self = sandbox;
sandbox.ArenaResponse = ArenaResponse;
sandbox.ArenaShell = { addHistory() {}, onNewBattle() {} };
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), sandbox, { filename: SCRIPT });

const settle = () => new Promise((r) => setTimeout(r, 60));

/** The <select> stub does not model options, so mirror the list the module built. */
const optionsOf = (select) => select.children
    .filter((c) => c.tagName === 'OPTION')
    .map((c) => ({ value: c.value, label: c.textContent }));

(async () => {
    await settle();
    await settle();

    console.log(`\ndirect.js (${path.basename(SCRIPT)}) — Max / router path`);

    const select = get('direct-model-select');
    const options = optionsOf(select);
    check('the module booted without an unhandled error', unhandled.length === 0, unhandled.join(' | '));
    check('options were rendered', options.length > 0, JSON.stringify(options));

    const max = options.find((o) => o.value === '__max__');
    check('a Max option is offered when a router is ready', Boolean(max), JSON.stringify(options.slice(0, 3)));
    check('Max is the first option', options[0] && options[0].value === '__max__', options[0] && options[0].value);
    check('the Max option names the router', max ? /Max ·/.test(max.label) : false, max && max.label);

    // Select Max and send.
    select.value = '__max__';
    get('direct-input').value = 'route this';
    get('direct-form').submit();
    await settle();
    await settle();

    // Surface what happened on the failure path so a red test explains itself.
    const shownMessage = get('direct-message').textContent;
    if (shownMessage || unhandled.length) {
        console.log(`  \n  the module reported: ${shownMessage || '(no message element text)'}`);
        console.log(`  unhandled rejections: ${unhandled.join(' | ') || '(none)'}`);
        console.log(`  requests seen: ${JSON.stringify(requests.map((r) => r.url))}\n`);
    }

    const chat = requests.filter((r) => String(r.url).includes('api/chat.php'));
    check('a chat request was sent', chat.length === 1, `${chat.length} requests`);
    const body = chat[0] ? chat[0].body : null;
    check('the request uses mode "max"', body && body.mode === 'max', JSON.stringify(body));
    check('the request sends no model_id', body && body.model_id === undefined, JSON.stringify(body));
    check('the prompt is sent', body && body.prompt === 'route this', JSON.stringify(body));

    // The heading must describe the router, never a concrete model.
    const heading = get('direct-heading');
    check('the heading does not claim a named model', !/Ready Model|Llama|Gemini/.test(heading.textContent), JSON.stringify(heading.textContent));
    check('the response panel is labelled as a router', created.length > 0 && /router/i.test(created[0].subtitle || ''), JSON.stringify(created[0]));

    // Switching back to a real model must clear the Max state.
    const real = options.find((o) => o.value !== '__max__' && o.value !== '');
    check('a concrete model is selectable', Boolean(real), JSON.stringify(options.map((o) => o.value)));
    select.value = real.value;
    (select.listeners.change || []).forEach((fn) => fn({ target: select }));
    get('direct-input').value = 'direct this';
    get('direct-form').submit();
    await settle();
    await settle();

    const second = requests.filter((r) => String(r.url).includes('api/chat.php'))[1];
    check('switching back to a model sends mode "direct"', second && second.body.mode === 'direct', JSON.stringify(second && second.body));
    check('direct mode sends a model_id', second && second.body.model_id === Number(real.value), JSON.stringify(second && second.body));

    console.log(`\n${'-'.repeat(58)}`);
    if (failures === 0) {
        console.log(`All ${passes} assertions passed.`);
        process.exit(0);
    }
    console.log(`${failures} of ${passes + failures} assertions failed:\n  - ${failures_.join('\n  - ')}`);
    process.exit(1);
})();

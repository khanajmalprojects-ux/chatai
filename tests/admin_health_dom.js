// Headless harness for the provider-health panel in assets/admin.js.
//
// Why this exists: `last_error` in the provider_health payload is text that came
// back from a third-party API, and the health table renders it. If it is rendered
// as markup rather than as text, a provider that answers an error with
// `<img src=x onerror=...>` gets script execution in the admin panel - the one
// page in the app that can delete models. That is not a hypothetical: the panel
// exists precisely to display whatever an upstream provider said, which is the
// least-trusted string in the whole system.
//
// The stub below implements escaping for real (textContent -> innerHTML really
// does escape &, < and >), because a stub that returned the text unchanged would
// make the escaping assertions pass for the wrong reason - which is how the first
// draft of the keyless-model test in tests/fallback.php passed while testing
// nothing.

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'assets', 'admin.js');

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

// escapeHtml() is `div.textContent = v; return div.innerHTML`. For the test to mean
// anything the stub has to reproduce that, so it does the escaping by hand.
const escapeForReal = (value) => String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');

const makeEl = (id = '') => {
    const el = {
        id,
        hidden: true,
        _text: '',
        _html: '',
        attributes: {},
        listeners: {},
        get textContent() { return this._text; },
        set textContent(v) { this._text = String(v ?? ''); },
        get innerHTML() { return this._html; },
        set innerHTML(v) { this._html = String(v ?? ''); },
        addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); },
        children: [],
        appendChild(node) { this.children.push(node); return node; },
        prepend(node) { this.children.unshift(node); return node; },
        querySelectorAll() { return []; },
        querySelector() { return null; },
        remove() {},
        setAttribute(k, v) { this.attributes[k] = v; },
        getAttribute(k) { return this.attributes[k] ?? null; },
        focus() {},
        reset() {},
        checkValidity() { return true; },
    };
    // The login handler hides the form's wrapper on success, so a stub without a
    // parent made the handler throw and every later assertion fail with an empty
    // table. Built lazily and without a parent of its own: creating it eagerly
    // recursed forever, because the new element looked up its own missing parent.
    Object.defineProperty(el, 'parentElement', {
        get() {
            if (!el._parent) el._parent = makeEl(`${id}-wrapper`);
            return el._parent;
        },
        configurable: true,
    });
    return el;
};

const els = new Map();
const el = (id) => {
    if (!els.has(id)) els.set(id, makeEl(id));
    return els.get(id);
};

const documentStub = {
    body: { dataset: { page: 'admin' } },
    documentElement: { dataset: {} },
    getElementById: (id) => el(id),
    querySelector: () => null,
    querySelectorAll: () => [],
    createElement: (tag) => {
        if (String(tag).toLowerCase() === 'div') {
            const d = makeEl();
            // textContent -> innerHTML has to actually escape, or the escaping
            // assertions below would pass no matter what admin.js did.
            Object.defineProperty(d, 'textContent', {
                get() { return d._text; },
                set(v) { d._text = String(v ?? ''); d._html = escapeForReal(d._text); },
            });
            return d;
        }
        return makeEl();
    },
    createTextNode: (t) => ({ nodeValue: String(t) }),
    addEventListener() {},
};

// ---------------------------------------------------------------- fixtures
const XSS = '<img src=x onerror="alert(1)">';

const openRow = (over = {}) => ({
    model_id: 51,
    model_name: 'Broken Model',
    deleted: false,
    provider: 'OpenRouter',
    status: 429,
    error: 'Rate limit hit. Wait a moment and retry.',
    fail_count: 2,
    ok_count: 7,
    seconds_left: 130,
    checked_at: 1,
    in_rotation: true,
    ...over,
});

const RESPONSES = {
    'action=status': { ok: true, logged_in: false, admin_enabled: true, csrf_token: 'test-token' },
    'action=login': { ok: true, csrf_token: 'test-token' },
    'action=models': { ok: true, models: [] },
    'action=votes': { ok: true, votes: [] },
    'action=feedback_summary': { ok: true, summary: { total: 0, reasons: {} }, reasons: {} },
    'action=provider_health': {
        ok: true,
        pool: 30,
        usable: 29,
        affecting_rotation: 1,
        open: [openRow()],
    },
};

const context = {
    window: {
        location: { search: '', pathname: '/admin.php', hash: '', href: '' },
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
    fetch: async (url) => {
        const action = String(url).match(/action=([^&]+)/)?.[1];
        const body = RESPONSES[`action=${action}`];
        if (!body) {
            return { ok: false, json: async () => ({ ok: false, error: `no fixture for ${action}` }) };
        }
        return { ok: true, json: async () => body };
    },
};
// A GET puts the action in the query string; a POST puts it in the JSON body.
// Only handling the query string meant the login POST found no fixture, came back
// as a failure, and left every assertion below failing for a reason that had
// nothing to do with the health panel.
const actionOf = (url, opts) => {
    const fromQuery = String(url).match(/action=([^&]+)/)?.[1];
    if (fromQuery) return fromQuery;
    try {
        return JSON.parse(opts?.body || '{}').action;
    } catch (_) {
        return undefined;
    }
};

const makeFetch = (overrides = {}) => async (url, opts) => {
    const action = actionOf(url, opts);
    if (Object.prototype.hasOwnProperty.call(overrides, action)) {
        return { ok: false, json: async () => ({ ok: false, error: 'boom' }) };
    }
    const body = RESPONSES[`action=${action}`];
    if (!body) {
        return { ok: false, json: async () => ({ ok: false, error: `no fixture for ${action}` }) };
    }
    return { ok: true, json: async () => body };
};

context.globalThis = context;
context.fetch = context.window.fetch = makeFetch();

vm.createContext(context);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), context, { filename: SCRIPT });

let captured = null;
const doc2 = { ...documentStub, addEventListener: (type, fn) => { if (type === 'DOMContentLoaded') captured = fn; } };
const ctx2 = { ...context, document: doc2, window: { ...context.window }, fetch: makeFetch() };
ctx2.window.fetch = ctx2.fetch;
ctx2.globalThis = ctx2;
vm.createContext(ctx2);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), ctx2, { filename: SCRIPT });
check('a DOMContentLoaded handler is registered', typeof captured === 'function');

const loginForm = doc2.getElementById('login-form-element');
check('the login form element exists', !!loginForm);

// The module binds its submit handler inside the DOMContentLoaded callback, so
// this has to fire before the handler can be looked for. The first draft of this
// harness checked first and reported 13 failures that were really just ordering.
captured();
check('the module bound a login submit handler',
    Array.isArray(loginForm.listeners.submit) && loginForm.listeners.submit.length > 0);

const DEBUG = process.env.DEBUG_HARNESS === '1';
const run = async () => {
    if (DEBUG) console.log('  [debug] calling submit handler');
    const submit = loginForm.listeners.submit[0];
    await submit({ preventDefault() {} });
    // Let the promise chain inside loadAdminView settle.
    for (let i = 0; i < 20; i++) await new Promise((r) => setImmediate(r));
    if (DEBUG) {
        console.log('  [debug] health-tbody innerHTML =', JSON.stringify(el('health-tbody').innerHTML).slice(0,200));
        console.log('  [debug] models-tbody innerHTML =', JSON.stringify(el('models-tbody').innerHTML).slice(0,200));
        console.log('  [debug] health-total =', JSON.stringify(el('health-total').textContent));
        console.log('  [debug] login-error =', JSON.stringify(el('login-error').textContent));
    }
    return el('health-tbody').innerHTML;
};

run().then(async (html) => {
    const total = el('health-total').textContent;
    const card = el('health-card');

    check('the health card is revealed', card.hidden === false);
    check('the table is populated', html.includes('Broken Model'), html.slice(0, 120));
    check('the provider is shown', html.includes('OpenRouter'));
    check('the HTTP status is shown', html.includes('429'));
    // 130s rounds up to 3 min. Asserting "2 min" here tested my own arithmetic
    // rather than the panel; the rounding-up behaviour is what matters.
    check('the cooldown rounds up to whole minutes', html.includes('3 min'), html);
    // A cooldown under a minute must not render as "0 min", which reads as
    // "no cooldown" on a row that is visibly being held back.
    RESPONSES['action=provider_health'] = {
        ok: true, pool: 1, usable: 0, affecting_rotation: 1, open: [openRow({ seconds_left: 5 })],
    };
    check('the fail count is shown', html.includes('>2<'));
    check('the error text is shown', html.includes('Rate limit hit'));
    // The denominator must be the pool, not pool + open: a model in cooldown is
    // still in the pool, so adding them reported more models than exist.
    check('the summary uses the pool as the denominator', /1 of 30 models/.test(total), total);
    check('the summary says how many are in rotation', /29 in rotation/.test(total), total);
    check('the row says whether it is in rotation', html.includes('>Yes<'), html.slice(0, 260));

    const sub = await run();
    check('a sub-minute cooldown still shows at least 1 min', sub.includes('1 min'), sub);
    RESPONSES['action=provider_health'] = {
        ok: true,
        pool: 30,
        usable: 29,
        affecting_rotation: 1,
        open: [openRow()],
    };
    await run();

    // ------------------------------------------------------------- escaping
    // The real assertion: provider-supplied text must never arrive as markup.
    RESPONSES['action=provider_health'] = {
        ok: true,
        pool: 1,
        usable: 0,
        affecting_rotation: 1,
        open: [openRow({ model_name: XSS, provider: XSS, error: XSS })],
    };
    return run().then((xssHtml) => {
        check('a script tag in the model name is escaped', !xssHtml.includes('<img'), xssHtml.slice(0, 200));
        check('the payload is still displayed as text', xssHtml.includes('&lt;img'), xssHtml.slice(0, 200));
        check('an onerror attribute cannot be injected', !/onerror=/.test(xssHtml.replace(/&lt;[^&]*&gt;/g, '')) ||
              !xssHtml.includes('<img'), xssHtml.slice(0, 200));

        // ------------------------------------------------------ empty state
        RESPONSES['action=provider_health'] = { ok: true, pool: 35, usable: 35, affecting_rotation: 0, open: [] };
        return run().then((emptyHtml) => {
            check('an empty panel still renders', emptyHtml.includes('No open circuits'), emptyHtml.slice(0, 140));
            check('the healthy summary reads clearly', /healthy/i.test(el('health-total').textContent), el('health-total').textContent);

            // ------------------------------------------- the endpoint going away
            // A failure here must not blank the models and votes tables, which are
            // the reason an admin came to this page.
            ctx2.fetch = makeFetch({ provider_health: true });
            ctx2.window.fetch = ctx2.fetch;
            return run().then((failedHtml) => {
                check('a health failure does not blank the models table',
                    !el('models-tbody').innerHTML.includes('Unable to fetch'),
                    el('models-tbody').innerHTML.slice(0, 120));
                check('the health panel explains itself', el('health-tbody').innerHTML.includes('Could not load'),
                    el('health-tbody').innerHTML.slice(0, 120));

                // --------------------------------- harmless circuits stay quiet
                // Every circuit open on a deactivated or deleted model costs no
                // battles. Reporting those as "N models held back" trains an admin
                // to ignore the panel, which is fatal for the one panel whose whole
                // job is being believed.
                ctx2.fetch = makeFetch();
                ctx2.window.fetch = ctx2.fetch;
                RESPONSES['action=provider_health'] = {
                    ok: true,
                    pool: 35,
                    usable: 35,
                    affecting_rotation: 0,
                    open: [
                        openRow({ model_id: 51, model_name: '#51 (deleted)', in_rotation: false, status: 402 }),
                        openRow({ model_id: 22, model_name: 'Old Router', in_rotation: false, status: 402 }),
                    ],
                };
                return run().then((harmless) => {
                    const t = el('health-total').textContent;
                    check('harmless circuits are not counted as failures',
                        /All 35 models in rotation are healthy/.test(t), t);
                    check('the harmless state is explained, not just counted', /costs no battles/.test(t), t);
                    check('the row still shows it is out of rotation', harmless.includes('>No<'), harmless.slice(0, 240));
                    check('the row is still listed for diagnosis', harmless.includes('#51 (deleted)'), harmless.slice(0, 240));

                    // -------------------------------------------- weak password
                    // None of the fixtures above set the flag, so no banner
                    // may exist yet. Flagging it on models (an authenticated
                    // endpoint) must surface exactly one banner; the banner
                    // text is static, so there is no escaping surface.
                    const kids = () => el('admin-content').children;
                    check('no password banner without the server flag',
                        !kids().some((k) => k.id === 'admin-weak-password'), String(kids().length));
                    RESPONSES['action=models'] = { ok: true, models: [], weak_password: true };
                    return run().then(() => {
                        const banners = kids().filter((k) => k.id === 'admin-weak-password');
                        check('a weak password surfaces one banner', banners.length === 1, String(banners.length));
                        check('the banner uses the warning style',
                            banners.length === 1 && banners[0].className === 'battle-notice is-warn', banners[0] && banners[0].className);
                        check('the banner names the fix',
                            banners.length === 1 && /CHATAIOPS_ADMIN_PASSWORD/.test(banners[0].children.map((c) => c.textContent).join(' ')),
                            banners.length === 1 ? banners[0].children.map((c) => c.textContent).join(' ') : '(no banner)');
                        check('the banner is a note, not an alert',
                            banners.length === 1 && banners[0].attributes.role === 'note', banners[0] && banners[0].attributes.role);
                        return run().then(() => {
                            check('the banner is not duplicated on reload',
                                kids().filter((k) => k.id === 'admin-weak-password').length === 1,
                                String(kids().filter((k) => k.id === 'admin-weak-password').length));
                            finish();
                        });
                    });
                });
            });
        });
    });
}).catch((e) => {
    console.error('harness error:', e);
    failures++;
    failed.push('harness threw');
    finish();
});

function finish() {
    const total = passes + failures;
    console.log('\n' + '-'.repeat(62));
    if (failures === 0) {
        console.log(`\x1b[32m\x1b[1mAll ${total} assertions passed.\x1b[0m`);
        process.exit(0);
    }
    console.log(`\x1b[31m\x1b[1m${failures} of ${total} assertions failed:\x1b[0m`);
    failed.forEach((f) => console.log(`  - ${f}`));
    process.exit(1);
}

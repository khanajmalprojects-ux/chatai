// Headless DOM test for the SSE streaming client (apiFetchStream in
// assets/response.js). Verifies:
//   - token events are delivered to onToken(side, text) in order
//   - the final "done" event resolves with the full payload
//   - a non-streaming (plain JSON) server response degrades gracefully
//   - a server error surfaces as an ApiError
//   - a truncated stream (no done event) throws
//
// Run: node tests/stream_dom.js

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'assets', 'response.js');

let passes = 0;
let failures = 0;
const check = (label, ok, detail) => {
    if (ok) { passes++; console.log(`  PASS  ${label}`); }
    else { failures++; console.log(`  FAIL  ${label}${detail !== undefined ? `  -> ${detail}` : ''}`); }
};

// ---- minimal DOM stubs ----------------------------------------------------
const makeElement = (tag = 'div') => {
    const classes = new Set();
    return {
        tagName: String(tag).toUpperCase(),
        children: [],
        attributes: {},
        dataset: {},
        style: {},
        _text: '',
        className: '',
        classList: {
            add: (...n) => n.forEach((x) => classes.add(x)),
            remove: (...n) => n.forEach((x) => classes.delete(x)),
            contains: (n) => classes.has(n),
            toggle: (n, f) => { const on = f === undefined ? !classes.has(n) : Boolean(f); if (on) classes.add(n); else classes.delete(n); return on; },
        },
        get textContent() { return this._text + this.children.map((c) => c.textContent ?? '').join(''); },
        set textContent(v) { this._text = String(v); this.children = []; },
        append(...nodes) { this.children.push(...nodes); },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        replaceChildren(...nodes) { this.children = nodes; },
        addEventListener() {},
        setAttribute() {},
        getAttribute() { return null; },
        focus() {},
        click() {},
    };
};

const documentStub = {
    createElement: (t) => makeElement(t),
    createTextNode: (t) => ({ nodeType: 3, textContent: String(t) }),
    createElementNS: (ns, t) => makeElement(t),
};

// ---- streaming response factory ------------------------------------------
const makeStreamResponse = (events) => {
    const body = events.map((e) => `event: ${e.event}\ndata: ${JSON.stringify(e.data)}\n\n`).join('');
    const bytes = new TextEncoder().encode(body);
    let offset = 0;
    const reader = {
        read: async () => {
            if (offset >= bytes.length) return { done: true, value: undefined };
            const chunk = bytes.slice(offset, offset + 40);
            offset += 40;
            return { done: false, value: chunk };
        },
    };
    return { ok: true, status: 200, headers: new Map([['content-type', 'text/event-stream; charset=utf-8']]), body: { getReader: () => reader } };
};

const makeJsonResponse = (payload, status = 200) => ({
    ok: status < 300,
    status,
    headers: new Map([['content-type', 'application/json']]),
    body: null,
    text: async () => JSON.stringify(payload),
});

let fetchReturn = null;
let capturedRequest = null;
const fetchImpl = async (url, options) => {
    capturedRequest = { url: String(url), body: JSON.parse(options.body || '{}') };
    return fetchReturn;
};

const sandbox = {
    document: documentStub,
    window: {},
    console,
    fetch: fetchImpl,
    TextEncoder,
    TextDecoder,
    URLSearchParams,
    Set, Map, Number, Date, Array, Object, String, Boolean, Math, JSON, Promise,
    setTimeout, clearTimeout,
};
sandbox.globalThis = sandbox;
sandbox.self = sandbox;
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(SCRIPT, 'utf8'), sandbox, { filename: SCRIPT });

const AR = sandbox.window.ArenaResponse;

(async () => {
    console.log(`\nstream_dom (${path.basename(SCRIPT)}) — apiFetchStream`);

    // 1. token events in order + done payload
    fetchReturn = makeStreamResponse([
        { event: 'token', data: { side: 'a', text: 'Four' } },
        { event: 'token', data: { side: 'a', text: '.' } },
        { event: 'token', data: { side: 'b', text: '4' } },
        { event: 'done', data: { ok: true, battle_id: 1, fake: 'done' } },
    ]);
    const tokens = [];
    const data = await AR.apiFetchStream('api/chat.php', { prompt: 'hi' }, (side, text) => tokens.push([side, text]));
    check('sends stream:true', capturedRequest.body.stream === true);
    check('token events delivered in order', JSON.stringify(tokens) === JSON.stringify([['a', 'Four'], ['a', '.'], ['b', '4']]));
    check('done payload is resolved', data && data.fake === 'done' && data.battle_id === 1);

    // 2. plain-JSON fallback
    fetchReturn = makeJsonResponse({ ok: true, battle_id: 2, turn: { response_a: 'hi' } });
    const jsonData = await AR.apiFetchStream('api/chat.php', { prompt: 'x' }, () => {});
    check('JSON fallback resolves with payload', jsonData && jsonData.battle_id === 2);

    // 3. server error surfaces as ApiError
    fetchReturn = makeJsonResponse({ error: 'nope' }, 500);
    let threw = null;
    try { await AR.apiFetchStream('api/chat.php', { prompt: 'x' }, () => {}); }
    catch (e) { threw = e; }
    check('HTTP error throws ApiError', threw instanceof AR.ApiError && threw.status === 500);

    // 4. truncated stream (done never arrives) throws
    fetchReturn = makeStreamResponse([
        { event: 'token', data: { side: 'a', text: 'Four' } },
    ]);
    let threw2 = null;
    try { await AR.apiFetchStream('api/chat.php', { prompt: 'x' }, () => {}); }
    catch (e) { threw2 = e; }
    check('missing done event throws', threw2 instanceof AR.ApiError);

    console.log(`\n${failures === 0 ? 'ALL PASS' : 'FAILED'} ${passes} passed, ${failures} failed`);
    process.exit(failures === 0 ? 0 : 1);
})();

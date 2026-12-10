/* Agent terminal — client-side-rendered Claude Code/Codex-style workbench.
 * Streams the autonomous agent from api/agent.php and renders tool-call cards
 * and the final answer in a terminal transcript. Zero build step, vanilla JS. */
(() => {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const transcript = $('agent-transcript');
    const form = $('agent-form');
    const input = $('agent-input');
    const stepsSel = $('agent-steps');
    const toolsToggle = $('agent-tools-toggle');
    const toolsLabel = $('agent-tools-label');
    const clearBtn = $('agent-clear');
    const metaEl = $('agent-sb-meta');
    const clockEl = $('agent-sb-clock');

    const tickClock = () => {
        if (!clockEl) return;
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        clockEl.textContent = `${pad(now.getHours())}:${pad(now.getMinutes())}`;
    };

    const CORE_TOOLS = ['web_search', 'url_fetch', 'calculator', 'current_datetime'];
    const SANDBOX_TOOLS = ['sb_write_file', 'sb_read_file', 'sb_list_dir', 'sb_search', 'sb_validate'];

    const state = {
        busy: false,
        sandbox: false,
        promptHistory: [],
        historyIndex: -1,
    };

    const tools = () => state.sandbox ? CORE_TOOLS.concat(SANDBOX_TOOLS) : CORE_TOOLS.slice();

    /* ---- transcript helpers ------------------------------------------------- */
    const scrollDown = () => { transcript.scrollTop = transcript.scrollHeight; };

    const addMessage = (role) => {
        const wrap = document.createElement('div');
        wrap.className = 'agent-msg agent-msg-' + role;
        const body = document.createElement('div');
        body.className = 'agent-msg-body';
        wrap.appendChild(body);
        transcript.appendChild(wrap);
        scrollDown();
        return body;
    };

    const addUser = (text) => {
        const body = addMessage('user');
        const caret = document.createElement('span');
        caret.className = 'agent-input-caret';
        caret.textContent = '❯';
        const span = document.createElement('span');
        span.textContent = text;
        body.appendChild(caret);
        body.appendChild(span);
    };

    const addNote = (text) => {
        const body = addMessage('note');
        body.textContent = text;
        return body;
    };

    const addStatus = () => {
        const wrap = document.createElement('div');
        wrap.className = 'agent-status';
        for (let i = 0; i < 3; i++) {
            const d = document.createElement('span');
            d.className = 'agent-status-dot';
            wrap.appendChild(d);
        }
        const label = document.createElement('span');
        label.className = 'agent-status-label';
        label.textContent = 'reasoning…';
        wrap.appendChild(label);
        transcript.appendChild(wrap);
        scrollDown();
        return wrap;
    };

    const addError = (msg) => {
        const body = addMessage('error');
        body.textContent = '✕ ' + msg;
    };

    /* ---- plain-text renderer with fenced code blocks ------------------------ */
    const renderBody = (body, text) => {
        const parts = String(text).split(/```/);
        parts.forEach((part, i) => {
            if (i % 2 === 1) {
                const pre = document.createElement('pre');
                pre.className = 'codeblock';
                const code = document.createElement('code');
                code.textContent = part.replace(/^\w+\n/, '').replace(/^\n/, '');
                pre.appendChild(code);
                body.appendChild(pre);
            } else if (part.trim() !== '') {
                const p = document.createElement('div');
                p.className = 'agent-para';
                p.textContent = part.replace(/\n{2,}/g, '\n').trim();
                body.appendChild(p);
            }
        });
    };

    /* ---- tool cards ---------------------------------------------------------- */
    const statusBadge = (ok) => {
        const b = document.createElement('span');
        b.className = 'tool-status ' + (ok ? 'is-ok' : 'is-err');
        b.textContent = ok ? 'ok' : 'err';
        return b;
    };

    const toolCard = (stepNum) => {
        const details = document.createElement('details');
        details.className = 'tool-card';
        details.dataset.step = String(stepNum);
        const summary = document.createElement('summary');
        summary.className = 'tool-card-head';
        const icon = document.createElement('svg');
        icon.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', 'assets/icons.svg#icon-trending');
        icon.appendChild(use);
        const name = document.createElement('span');
        name.className = 'tool-name';
        name.textContent = 'tool ' + stepNum;
        const badge = statusBadge(null);
        badge.classList.add('is-pending');
        badge.textContent = '…';
        summary.appendChild(icon);
        summary.appendChild(name);
        summary.appendChild(badge);
        const body = document.createElement('div');
        body.className = 'tool-detail';
        details.appendChild(summary);
        details.appendChild(body);
        transcript.appendChild(details);
        scrollDown();
        return { details, name, badge, body };
    };

    const fillToolCard = (card, entry) => {
        card.name.textContent = entry.tool || 'tool';
        card.badge.className = 'tool-status ' + (entry.ok ? 'is-ok' : 'is-err');
        card.badge.textContent = entry.ok ? 'ok' : 'err';
        card.body.replaceChildren();
        if (entry.args && entry.args !== '[]' && entry.args !== '{}') {
            const a = document.createElement('pre');
            a.className = 'tool-args';
            a.textContent = entry.args;
            card.body.appendChild(a);
        }
        if (entry.output && entry.output !== '') {
            const o = document.createElement('pre');
            o.className = 'tool-output';
            o.textContent = entry.output;
            card.body.appendChild(o);
        }
    };

    /* ---- slash commands -------------------------------------------------------- */
    const helpText = () => [
        'Commands',
        '  /help         show this help',
        '  /new          start a clean transcript',
        '  /steps N      set max steps (3–12)',
        '  /tools on|off toggle sandbox coding tools (write/read/search/validate files)',
        '',
        'Examples',
        '  "Research <topic> with sources"',
        '  "Solve <math/logic problem> step by step"',
        '  "Compare <options> and recommend one"',
    ].join('\n');

    const runCommand = (cmd) => {
        const [name, arg] = cmd.split(/\s+/);
        switch (name) {
            case '/help': {
                const body = addMessage('assistant');
                renderBody(body, helpText());
                return true;
            }
            case '/new':
            case '/clear':
                transcript.replaceChildren();
                addNote('New session. How can I help?');
                return true;
            case '/steps': {
                const n = parseInt(arg || '', 10);
                if (n >= 3 && n <= 12) {
                    stepsSel.value = String(n);
                    addNote(`Max steps set to ${n}.`);
                } else {
                    addNote('Usage: /steps 3–12');
                }
                return true;
            }
            case '/tools': {
                const on = arg === 'on' || arg === '1' || arg === 'true';
                const off = arg === 'off' || arg === '0' || arg === 'false';
                state.sandbox = on ? true : (off ? false : !state.sandbox);
                syncToolsBtn();
                addNote(`Coding tools ${state.sandbox ? 'on' : 'off'} (${state.sandbox ? 'sandbox file tools enabled' : 'search / fetch / calculator / datetime'}).`);
                return true;
            }
            case '/model':
                addNote('A model is chosen automatically per run (top-rated available chat model).');
                return true;
            default:
                addNote(`Unknown command: ${name} — try /help`);
                return true;
        }
    };

    const syncToolsBtn = () => {
        toolsToggle.setAttribute('aria-pressed', state.sandbox ? 'true' : 'false');
        toolsToggle.classList.toggle('is-on', state.sandbox);
        toolsLabel.textContent = state.sandbox ? 'Coding tools: on' : 'Coding tools: off';
    };

    /* ---- agent run ------------------------------------------------------------- */
    const readSSE = async (response, handlers) => {
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, { stream: true });
            let idx;
            while ((idx = buffer.indexOf('\n\n')) !== -1) {
                const block = buffer.slice(0, idx);
                buffer = buffer.slice(idx + 2);
                let event = 'message';
                let data = '';
                for (const line of block.split('\n')) {
                    if (line.startsWith('event:')) event = line.slice(6).trim();
                    else if (line.startsWith('data:')) data += line.slice(5).trim();
                }
                if (!data) continue;
                let parsed;
                try { parsed = JSON.parse(data); } catch (_) { continue; }
                if (handlers[event]) handlers[event](parsed);
            }
        }
    };

    const run = async (prompt) => {
        if (state.busy) return;
        state.busy = true;

        const status = addStatus();
        const cards = new Map();
        let answerBody = null;

        try {
            const resp = await fetch('api/agent.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'text/event-stream' },
                body: JSON.stringify({
                    prompt,
                    stream: true,
                    tools: tools(),
                    max_steps: parseInt(stepsSel.value || '5', 10),
                }),
            });

            if (!resp.ok) {
                let msg = 'The agent could not start (HTTP ' + resp.status + ').';
                try {
                    const j = await resp.json();
                    if (j.error) msg = j.error;
                } catch (_) { /* ignore */ }
                throw new Error(msg);
            }

            await readSSE(resp, {
                step: (ev) => {
                    const n = ev.step || (cards.size + 1);
                    if (!cards.has(n)) cards.set(n, toolCard(n));
                    const card = cards.get(n);
                    card.name.textContent = ev.tool || 'tool ' + n;
                    if (ev.ok !== undefined) {
                        card.badge.textContent = ev.ok ? 'ok' : 'err';
                        card.badge.classList.remove('is-pending');
                        card.badge.classList.add(ev.ok ? 'is-ok' : 'is-err');
                    }
                },
                done: (ev) => {
                    if (ev.error) throw new Error(ev.error);
                    status.remove();
                    answerBody = addMessage('assistant');
                    if (ev.answer) renderBody(answerBody, ev.answer);
                    if (ev.steps) {
                        ev.steps.forEach((entry, i) => {
                            const n = entry.step || (i + 1);
                            const card = cards.get(n) || toolCard(n);
                            fillToolCard(card, entry);
                        });
                    }
                    if (ev.model) {
                        const meta = document.createElement('div');
                        meta.className = 'agent-meta';
                        meta.textContent = `— ${ev.model} · ${ev.steps_used || 0} tool ${(ev.steps_used || 0) === 1 ? 'step' : 'steps'}`;
                        if (answerBody) answerBody.appendChild(meta);
                        if (metaEl) metaEl.textContent = `${ev.model} · ${ev.steps_used || 0} steps`;
                    }
                    scrollDown();
                },
            });
        } catch (err) {
            status.remove();
            addError(err.message || 'Request failed.');
        } finally {
            state.busy = false;
        }
    };

    /* ---- wiring ----------------------------------------------------------------- */
    const autoResize = () => {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 160) + 'px';
    };

    const resize = () => {
        if (input.value === '') {
            transcript.replaceChildren();
            addNote('New session. How can I help?');
            return;
        }
        input.value = '';
        input.focus();
        autoResize();
    };

    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const val = input.value.trim();
        if (!val || state.busy) return;
        if (val.startsWith('/')) {
            if (runCommand(val)) { input.value = ''; input.focus(); autoResize(); }
            return;
        }
        addUser(val);
        state.promptHistory.push(val);
        state.historyIndex = state.promptHistory.length;
        input.value = '';
        autoResize();
        run(val);
    });

    input.addEventListener('input', autoResize);
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            form.requestSubmit();
        } else if (e.key === 'ArrowUp') {
            if (state.historyIndex > 0) {
                state.historyIndex--;
                input.value = state.promptHistory[state.historyIndex];
                autoResize();
            }
            e.preventDefault();
        } else if (e.key === 'ArrowDown') {
            if (state.historyIndex < state.promptHistory.length) {
                state.historyIndex++;
                input.value = state.historyIndex < state.promptHistory.length ? state.promptHistory[state.historyIndex] : '';
                autoResize();
            }
            e.preventDefault();
        }
    });

    stepsSel.addEventListener('change', () => addNote(`Max steps set to ${stepsSel.value}.`));
    toolsToggle.addEventListener('click', () => { state.sandbox = !state.sandbox; syncToolsBtn(); addNote(`Coding tools ${state.sandbox ? 'on' : 'off'}.`); });
    clearBtn.addEventListener('click', resize);

    document.querySelectorAll('.agent-example').forEach((btn) => {
        btn.addEventListener('click', () => {
            input.value = btn.dataset.prompt || '';
            input.focus();
            autoResize();
        });
    });

    tickClock();
    setInterval(tickClock, 15000);
    addNote('Ready. Type a goal or use /help.');
    input.focus();
})();

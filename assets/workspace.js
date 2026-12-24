/* Workspace: a persistent, multi-model chat. Conversations are saved to a
 * thread server-side, so a reload brings you back exactly where you were.
 * Two models answer each prompt side by side, streamed via api/chat.php in
 * direct (unranked) mode - no battle, no Elo. */
(() => {
    'use strict';

    const R = window.ArenaResponse || {};
    const shell = window.ArenaShell || {};

    const state = {
        threadId: null,        // current thread id
        busy: false,
        models: [],            // roster used for the two selects
        turnSeq: 0,
        follow: true           // auto-follow streaming output while near the bottom
    };

    const FOLLOW_UPS = [
        'Explain that in simpler terms',
        'Give a concrete example',
        'List the key points briefly'
    ];

    const $ = (id) => document.getElementById(id);
    const els = {};

    const cacheElements = () => {
        ['thread-new', 'thread-list', 'thread-empty', 'thread-title', 'thread-subtitle',
            'ws-model-a', 'ws-model-b', 'ws-timeline', 'ws-empty', 'ws-form',
            'ws-input', 'ws-send', 'ws-message', 'ws-scroll-bottom', 'ws-starters'
        ].forEach((id) => {
            els[id.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = $(id);
        });
    };

    const showToast = (message, variant) => {
        if (typeof shell.showToast === 'function') shell.showToast(message, variant);
    };

    const setMessage = (message, variant) => {
        if (!els.wsMessage) return;
        if (!message) {
            els.wsMessage.hidden = true;
            els.wsMessage.textContent = '';
            return;
        }
        els.wsMessage.textContent = message;
        els.wsMessage.classList.toggle('is-success', variant === 'success');
        els.wsMessage.hidden = false;
    };

    /* API helpers --------------------------------------------------------- */
    const apiGet = async (url) => {
        const r = await fetch(url, { headers: { Accept: 'application/json' } });
        const data = await r.json().catch(() => null);
        if (!r.ok || !data || !data.ok) {
            throw new Error((data && data.error) || `Request failed (HTTP ${r.status}).`);
        }
        return data;
    };

    const apiPost = async (body) => {
        const r = await fetch('api/threads.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(body)
        });
        const data = await r.json().catch(() => null);
        if (!r.ok || !data || !data.ok) {
            throw new Error((data && data.error) || `Request failed (HTTP ${r.status}).`);
        }
        return data;
    };

    const ensureThread = async () => {
        if (state.threadId) return state.threadId;
        const data = await apiPost({ action: 'create' });
        state.threadId = data.thread.id;
        return state.threadId;
    };

    const logMessage = async (role, content, modelLabel) => {
        if (!state.threadId) return;
        try {
            await apiPost({ action: 'log', id: state.threadId, role, content, model_label: modelLabel });
        } catch (_) { /* persistence is best-effort while chatting */ }
    };

    const autoTitle = async (prompt) => {
        if (!state.threadId) return;
        const current = els.threadTitle ? els.threadTitle.textContent : '';
        if (current && current !== 'New chat') return;
        const title = prompt.replace(/\s+/g, ' ').trim().slice(0, 48);
        if (!title) return;
        try {
            await apiPost({ action: 'title', id: state.threadId, title });
            if (els.threadTitle) els.threadTitle.textContent = title;
        } catch (_) { }
    };

    /* Model selects ------------------------------------------------------- */
    const populateSelects = () => {
        fetch('api/models.php', { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((data) => {
                const allActive = (Array.isArray(data.models) ? data.models : [])
                    .filter((m) => m.active !== 0 && m.ready !== false)
                    .map((m) => ({ id: Number(m.id), name: m.name || 'Model', provider: m.provider || '', type: m.model_type || 'chat' }));
                const chatCompatible = allActive.filter((m) => m.type === 'chat' || m.type === 'router' || m.type === '');
                const models = chatCompatible.length ? chatCompatible : allActive.filter((m) => m.type !== 'agent');
                state.models = models;
                const fill = (select, fallbackIndex) => {
                    select.replaceChildren();
                    if (!models.length) {
                        const opt = document.createElement('option');
                        opt.value = '';
                        opt.textContent = 'No models available';
                        select.appendChild(opt);
                        return;
                    }
                    models.forEach((m) => {
                        const opt = document.createElement('option');
                        opt.value = String(m.id);
                        opt.textContent = `${m.name}${m.provider ? ` (${m.provider})` : ''}`;
                        select.appendChild(opt);
                    });
                    if (fallbackIndex !== undefined && select.options[fallbackIndex]) {
                        select.selectedIndex = fallbackIndex;
                    }
                };
                fill(els.wsModelA, models.length > 0 ? 0 : undefined);
                fill(els.wsModelB, models.length > 1 ? 1 : 0);
            })
            .catch(() => { /* keep empty selects */ });
    };

    /* Rendering ---------------------------------------------------------- */
    const svgIcon = (name) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    const makeId = () => `turn-${state.turnSeq++}`;

    const renderUserBubble = (text) => {
        const turn = document.createElement('div');
        turn.className = 'ws-turn';
        turn.dataset.turn = makeId();
        const msg = document.createElement('div');
        msg.className = 'ws-user';
        const body = document.createElement('div');
        body.className = 'ws-user-body';
        body.textContent = text;
        msg.appendChild(body);
        turn.appendChild(msg);
        els.wsTimeline.appendChild(turn);
        return turn;
    };

    const setScrollPill = (visible) => {
        if (els.wsScrollBottom) els.wsScrollBottom.hidden = !visible;
    };

    const scrollTimeline = (smooth = true) => {
        if (!els.wsTimeline) return;
        if (smooth) {
            els.wsTimeline.scrollTo({ top: els.wsTimeline.scrollHeight, behavior: 'smooth' });
        } else {
            els.wsTimeline.scrollTop = els.wsTimeline.scrollHeight;
        }
        state.follow = true;
        setScrollPill(false);
    };

    // While output streams, follow the bottom only if the visitor has not
    // scrolled up. Scrolling up pauses following and reveals the pill.
    const streamScroll = () => {
        if (state.follow) scrollTimeline(false);
    };

    const renderAssistantBubble = (side) => {
        const turn = els.wsTimeline.lastElementChild;
        const holder = document.createElement('div');
        holder.className = 'ws-assistant';
        holder.dataset.side = side;
        const head = document.createElement('div');
        head.className = 'ws-msg-head';
        const mark = document.createElement('span');
        mark.className = 'anonymous-mark';
        mark.textContent = side.toUpperCase();
        const label = document.createElement('strong');
        label.className = 'ws-msg-model';
        label.textContent = `Model ${side.toUpperCase()}`;
        head.append(mark, label);
        const body = document.createElement('div');
        body.className = 'ws-msg-body';
        const raw = document.createElement('div');
        raw.className = 'ws-stream-text';
        raw.textContent = '';
        body.appendChild(raw);
        holder.append(head, body);
        (turn || els.wsTimeline).appendChild(holder);
        return { holder, body, raw };
    };

    const hideEmptyState = () => {
        if (els.wsEmpty) els.wsEmpty.hidden = true;
        if (els.wsStarters) els.wsStarters.hidden = true;
    };

    const showEmptyState = () => {
        if (els.wsEmpty) els.wsEmpty.hidden = false;
        if (els.wsStarters) els.wsStarters.hidden = false;
    };

    const clearTimeline = () => {
        if (!els.wsTimeline) return;
        els.wsTimeline.innerHTML = '';
        state.turnSeq = 0;
    };

    const renderThreadMessage = (m) => {
        hideEmptyState();
        if (m.role === 'user') {
            const turn = document.createElement('div');
            turn.className = 'ws-turn';
            turn.dataset.turn = makeId();
            const msg = document.createElement('div');
            msg.className = 'ws-user';
            const body = document.createElement('div');
            body.className = 'ws-user-body';
            body.textContent = m.content || '';
            msg.appendChild(body);
            turn.appendChild(msg);
            els.wsTimeline.appendChild(turn);
            return;
        }
        // Assistant message: side A/B inferred from model label (best-effort).
        const side = (m.model_label || '').toLowerCase().includes('b') ? 'b' : 'a';
        const { body, raw } = renderAssistantBubble(side);
        if (typeof R.fillResponsePanel === 'function') {
            R.fillResponsePanel({ body }, { text: m.content || '', error: '' });
        } else {
            raw.textContent = m.content || '';
        }
    };

    /* Thread list -------------------------------------------------------- */
    const renderThreadList = (threads) => {
        const list = els.threadList;
        const empty = els.threadEmpty;
        if (!list) return;
        list.querySelectorAll('.thread-item').forEach((n) => n.remove());
        if (!threads.length) {
            if (empty) empty.hidden = false;
            return;
        }
        if (empty) empty.hidden = true;
        threads.forEach((t) => {
            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'thread-item' + (state.threadId === Number(t.id) ? ' is-active' : '');
            const title = document.createElement('span');
            title.className = 'thread-item-title';
            title.textContent = t.title || 'New chat';
            const preview = document.createElement('span');
            preview.className = 'thread-item-preview';
            preview.textContent = (t.last_preview || '').replace(/\s+/g, ' ').slice(0, 80);
            const meta = document.createElement('span');
            meta.className = 'thread-item-meta';
            meta.textContent = `$count msg${count === 1 ? '' : 's'}`
                .replace('$count', String(t.message_count ?? 0));
            item.append(title, preview, meta);
            item.addEventListener('click', () => openThread(Number(t.id)));
            list.appendChild(item);
        });
    };

    const loadThreads = async () => {
        try {
            const data = await apiGet('api/threads.php?list=1');
            renderThreadList(data.threads || []);
        } catch (_) { }
    };

    const openThread = async (id) => {
        if (state.busy) return;
        try {
            const data = await apiGet(`api/threads.php?id=${id}`);
            state.threadId = id;
            clearTimeline();
            hideEmptyState();
            if (els.threadTitle) els.threadTitle.textContent = (data.thread && data.thread.title) || 'New chat';
            (data.messages || []).forEach(renderThreadMessage);
            scrollTimeline(false);
            loadThreads();
        } catch (error) {
            setMessage(error.message, '');
        }
    };

    const newThread = () => {
        state.threadId = null;
        clearTimeline();
        if (els.threadTitle) els.threadTitle.textContent = 'New chat';
        showEmptyState();
        setScrollPill(false);
        if (els.wsInput) els.wsInput.value = '';
        setMessage('');
        if (els.threadList) els.threadList.querySelectorAll('.thread-item').forEach((n) => n.classList.remove('is-active'));
        els.wsInput.focus();
    };

    /* Send flow ---------------------------------------------------------- */
    const selectedModel = (select) => {
        if (!select || !select.value) return null;
        const id = Number(select.value);
        return state.models.find((m) => m.id === id) || { id, name: `Model ${select === els.wsModelA ? 'A' : 'B'}` };
    };

    const runTurn = async (prompt) => {
        const modelA = selectedModel(els.wsModelA);
        const modelB = selectedModel(els.wsModelB);
        if (!modelA || !modelB) {
            setMessage('Choose two models to chat with.', '');
            return;
        }
        state.busy = true;
        if (els.wsSend) els.wsSend.disabled = true;
        setMessage('');
        hideEmptyState();

        const turnEl = renderUserBubble(prompt);
        scrollTimeline(false);
        const { holder: hA, body: bA, raw: rA } = renderAssistantBubble('a');
        const { holder: hB, body: bB, raw: rB } = renderAssistantBubble('b');
        if (rA) rA.classList.add('is-streaming');
        if (rB) rB.classList.add('is-streaming');

        try {
            await ensureThread();
            await logMessage('user', prompt);
            await autoTitle(prompt);

            const stream = (model, holder, body, raw) => {
                const onToken = (_side, text) => {
                    if (raw && text) {
                        raw.textContent += text;
                        streamScroll();
                    }
                };
                return R.apiFetchStream('api/chat.php', { mode: 'direct', model_id: model.id, prompt }, onToken)
                    .then((data) => {
                        const turn = (data && data.turn) || {};
                        if (raw) raw.classList.remove('is-streaming');
                        const text = turn.response_a || '';
                        if (typeof R.fillResponsePanel === 'function') {
                            R.fillResponsePanel({ body }, {
                                text,
                                error: turn.error_a,
                                ms: turn.ms_a,
                                images: turn.images_a || turn.images || [],
                                citations: turn.citations
                            });
                        } else {
                            raw.textContent = text;
                        }
                        return { text, model, holder };
                    });
            };

            const [outA, outB] = await Promise.all([
                stream(modelA, hA, bA, rA),
                stream(modelB, hB, bB, rB)
            ]);

            await Promise.all([
                logMessage('assistant', outA.text, `${modelA.name} (A)`),
                logMessage('assistant', outB.text, `${modelB.name} (B)`)
            ]);
            if (typeof R.renderFollowUps === 'function') {
                R.renderFollowUps(turnEl, FOLLOW_UPS, (text) => {
                    if (!els.wsInput) return;
                    els.wsInput.value = text;
                    els.wsInput.focus();
                });
            }
            if (state.follow) scrollTimeline();
            loadThreads();
        } catch (error) {
            const msg = error.message || 'Something went wrong.';
            for (const { holder, body, raw } of [{ holder: hA, body: bA, raw: rA }, { holder: hB, body: bB, raw: rB }]) {
                holder.querySelector('.ws-msg-model').textContent = 'Error';
                if (raw) raw.classList.remove('is-streaming');
                if (typeof R.fillResponsePanel === 'function') {
                    R.fillResponsePanel({ body }, { text: '', error: msg });
                } else {
                    raw.textContent = msg;
                }
            }
            setMessage(msg, '');
            showToast(msg, 'error');
        } finally {
            state.busy = false;
            if (els.wsSend) els.wsSend.disabled = false;
            if (els.wsInput) els.wsInput.value = '';
        }
    };

    /* Wire up ------------------------------------------------------------ */
    const init = () => {
        cacheElements();
        populateSelects();
        loadThreads();

        if (els.threadNew) els.threadNew.addEventListener('click', newThread);
        if (els.wsForm) {
            els.wsForm.addEventListener('submit', (e) => {
                e.preventDefault();
                const prompt = (els.wsInput.value || '').trim();
                if (!prompt || state.busy) return;
                runTurn(prompt);
            });
        }
        if (els.wsInput) {
            els.wsInput.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    if (els.wsForm) els.wsForm.requestSubmit();
                }
            });
        }
        if (els.wsTimeline) {
            els.wsTimeline.addEventListener('scroll', () => {
                const gap = els.wsTimeline.scrollHeight - els.wsTimeline.scrollTop - els.wsTimeline.clientHeight;
                const nearBottom = gap < 48;
                state.follow = nearBottom;
                setScrollPill(!nearBottom && els.wsTimeline.scrollHeight > els.wsTimeline.clientHeight + 80);
            });
        }
        if (els.wsScrollBottom) {
            els.wsScrollBottom.addEventListener('click', () => scrollTimeline(true));
        }
        document.querySelectorAll('.starter-card').forEach((card) => {
            card.addEventListener('click', () => {
                if (!els.wsInput) return;
                els.wsInput.value = card.dataset.prompt || card.textContent.trim();
                els.wsInput.focus();
            });
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

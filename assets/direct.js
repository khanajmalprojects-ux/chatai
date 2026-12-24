/* Direct Chat: one named model, multi-turn, unranked. */
(() => {
    'use strict';

    const R = window.ArenaResponse;
    const shell = window.ArenaShell || {};
    if (!R) return;

    // Sentinel for the "Max" entry in the model picker. Max is not a model id:
    // the server picks the arena's best router and the provider chooses the
    // underlying model per request, so there is no id to send.
    const MAX_OPTION_VALUE = '__max__';

    // Static follow-up prompts shown under each answer. Clicking one fills the
    // follow-up composer so the visitor can edit or send it.
    const FOLLOW_UPS = [
        'Explain that in simpler terms',
        'Give a concrete example',
        'List the key points briefly'
    ];

    const state = { models: [], model: null, battleId: null, turns: 0, busy: false, isMax: false, hasRouter: false, routerName: '' };
    const $ = (id) => document.getElementById(id);
    const els = {};

    const setMessage = (node, message) => {
        if (!node) return;
        node.hidden = !message;
        node.textContent = message || '';
    };

    // Direct Chat is a text conversation: image/video generators cannot fight
    // here (the server rejects them with "cannot fight in the Text Arena"), so
    // keep them out of the picker rather than failing after the user picks one.
    const readyModels = () => state.models.filter((model) => model.ready && (!model.model_type || model.model_type === 'chat' || model.model_type === 'router'));

    const setBusy = (busy) => {
        state.busy = busy;
        if (els.send) els.send.disabled = busy || !els.input.value.trim() || !(state.model || state.isMax);
        if (els.followupSend) els.followupSend.disabled = busy || !els.followupInput.value.trim();
        if (els.input) els.input.readOnly = busy;
        if (els.followupInput) els.followupInput.readOnly = busy;
    };

    const syncSetup = () => {
        const ready = readyModels();
        if (els.readyMeta) {
            const parts = [];
            if (ready.length) parts.push(`${ready.length} ready models`);
            if (state.hasRouter) parts.push('router available for Max');
            els.readyMeta.textContent = parts.length
                ? `${parts.join(' · ')} · direct chats are unranked`
                : 'No ready models. Add provider keys or enable local demo models.';
        }
        R.autoResize(els.input, 260);
        if (els.char) els.char.textContent = `${els.input.value.length} / ${els.input.maxLength > 0 ? els.input.maxLength : 8000}`;
        if (!state.busy) els.send.disabled = els.input.value.trim().length === 0 || !(state.model || state.isMax);
    };

    /**
     * Resolve the picker value into either a concrete model or Max.
     *
     * state.isMax and state.model are kept mutually exclusive on purpose: every
     * other part of the page (the heading, the compare link, the send guard)
     * checks state.model, and leaving a stale model set alongside isMax would
     * label a router response with an unrelated model's name - the exact
     * misattribution Max is meant to avoid.
     */
    const syncModelSelection = () => {
        const value = els.select ? els.select.value : '';
        if (value === MAX_OPTION_VALUE && state.hasRouter) {
            state.isMax = true;
            state.model = null;
        } else {
            state.isMax = false;
            const asNumber = Number(value);
            state.model = readyModels().find((model) => model.id === asNumber) || null;
        }
        if (els.compareLink) {
            if (state.isMax) {
                // There is nothing to compare a router against: the model behind
                // a given answer is chosen by the provider per request.
                els.compareLink.hidden = true;
                els.compareLink.removeAttribute('href');
            } else {
                els.compareLink.hidden = false;
                if (state.model) els.compareLink.href = `compare.php?a=${state.model.id}`;
            }
        }
        syncSetup();
    };

    const syncFollowup = () => {
        R.autoResize(els.followupInput, 140);
        if (!state.busy) els.followupSend.disabled = els.followupInput.value.trim().length === 0;
    };

    const renderTurn = (turnNumber, prompt) => {
        const turn = document.createElement('section');
        turn.className = 'battle-turn';

        const promptCard = document.createElement('div');
        promptCard.className = 'turn-prompt';
        const head = document.createElement('div');
        head.className = 'turn-prompt-header';
        const who = document.createElement('strong');
        who.textContent = 'You';
        const meta = document.createElement('span');
        meta.textContent = turnNumber === 1 ? 'First message' : `Turn ${turnNumber}`;
        head.append(who, meta);
        const text = document.createElement('p');
        text.textContent = prompt;
        promptCard.append(head, text);

        const grid = document.createElement('div');
        grid.className = 'response-grid single-grid';
        const response = R.createResponsePanel({
            side: 'direct',
            title: state.isMax ? (state.routerName || 'Max (router)') : state.model.name,
            subtitle: state.isMax
                ? 'Router · the provider chooses the model per request'
                : state.model.organization || state.model.provider
        });
        grid.appendChild(response.panel);
        turn.append(promptCard, grid);
        els.turns.appendChild(turn);
        turn.scrollIntoView({ behavior: 'smooth', block: 'start' });
        return { ...response, turn };
    };

    const resetChat = () => {
        state.battleId = null;
        state.turns = 0;
        els.turns.replaceChildren();
        if (els.followupInput) {
            els.followupInput.value = '';
            syncFollowup();
        }
        setMessage(els.message, '');
        setMessage(els.followupMessage, '');
        els.select.disabled = false;
        els.setup.hidden = false;
        els.workspace.hidden = true;
        syncSetup();
        setBusy(false);
        els.input.focus();
    };

    const runTurn = async (prompt, followup) => {
        if (state.busy || !(state.model || state.isMax)) return;
        const trimmed = prompt.trim();
        if (!trimmed) {
            setMessage(followup ? els.followupMessage : els.message, 'Write a message before sending.');
            return;
        }

        setMessage(followup ? els.followupMessage : els.message, '');
        setBusy(true);
        els.setup.hidden = true;
        els.workspace.hidden = false;
        if (!followup) {
            state.turns = 0;
            els.turns.replaceChildren();
            els.select.disabled = true;
            els.heading.textContent = state.isMax ? (state.routerName || 'Max (router)') : state.model.name;
        }

        state.turns += 1;
        els.turnCount.textContent = state.turns === 1 ? 'Turn 1' : `Turn ${state.turns}`;
        const rendered = renderTurn(state.turns, trimmed);
        els.status.hidden = false;

        const payload = followup
            ? { battle_id: state.battleId, prompt: trimmed }
            : state.isMax
                ? { mode: 'max', prompt: trimmed }
                : { mode: 'direct', model_id: state.model.id, prompt: trimmed };

        // Composer style controls (temperature + style prompt). Only sent on the
        // opening turn: a follow-up belongs to a chat that was already created
        // with a style, and the server keeps that chat's settings for the rest of
        // the conversation.
        if (!followup && window.arenaStyle && typeof window.arenaStyle.payload === 'function') {
            Object.assign(payload, window.arenaStyle.payload());
        }

        try {
            let fullText = '';
            const streamInto = (rendered, side, text) => {
                fullText += text;
                const body = rendered.body;
                if (!body.querySelector('.response-stream-text')) {
                    body.replaceChildren();
                    const node = document.createElement('div');
                    node.className = 'response-stream-text is-streaming';
                    body.appendChild(node);
                }
                body.querySelector('.response-stream-text').textContent = fullText;
            };
            const data = await R.apiFetchStream('api/chat.php', payload, (_side, text) => streamInto(rendered, 'a', text));
            els.status.hidden = true;
            const turn = data.turn || {};
            R.fillResponsePanel(rendered, { text: turn.response_a, error: turn.error_a, ms: turn.ms_a, images: turn.images_a || turn.images, citations: turn.citations });
            if (turn.response_a && typeof R.renderFollowUps === 'function') {
                R.renderFollowUps(rendered.turn, FOLLOW_UPS, (text) => {
                    if (!els.followupInput) return;
                    els.followupInput.value = text;
                    syncFollowup();
                    els.followupInput.focus();
                });
            }
            if (!data.battle_id) throw new R.ApiError('The server did not return a chat id.', 500);
            state.battleId = data.battle_id;
            // Let the server's resolution win for the rest of the conversation.
            if (!followup && window.arenaStyle && typeof window.arenaStyle.adopt === 'function') {
                window.arenaStyle.adopt(data.style);
            }
            if (!followup && typeof shell.addHistory === 'function') {
                shell.addHistory({ id: state.battleId, page: 'direct', prompt: trimmed, category: 'unranked', voted: true });
            }
            if (!turn.response_a) {
                setMessage(els.followupMessage, 'The model did not respond. Check its provider configuration and try again.');
            }
        } catch (error) {
            els.status.hidden = true;
            const message = error instanceof R.ApiError ? error.message : 'The chat failed.';
            setMessage(followup ? els.followupMessage : els.message, message);
            R.fillResponsePanel(rendered, { error: message });
            if (els.turns.lastElementChild) {
                els.turns.lastElementChild.remove();
                state.turns = Math.max(0, state.turns - 1);
            }
            if (!followup) {
                state.battleId = null;
                els.select.disabled = false;
                els.setup.hidden = false;
                els.workspace.hidden = true;
            }
        } finally {
            setBusy(false);
        }
    };

    const loadModels = async () => {
        try {
            const response = await fetch('api/models.php', { headers: { Accept: 'application/json' } });
            const data = JSON.parse(await response.text());
            if (!response.ok || !data) throw new Error('Could not load models.');
            state.models = Array.isArray(data.models) ? data.models : [];
        } catch (_) {
            state.models = [];
            setMessage(els.message, 'Could not load the model roster. Check the database and try again.');
        }

        const params = new URLSearchParams(window.location.search);
        const ready = readyModels();
        els.select.replaceChildren();

        // "Max" first in the list: the server picks the arena's highest-rated
        // router and the provider chooses the model per request, so there is no
        // single model to name. It is a deliberate default for people who want
        // the strongest answer rather than a specific one.
        const routers = state.models.filter((model) => model.model_type === 'router' && model.ready);
        state.hasRouter = routers.length > 0;
        state.routerName = routers.length === 1 ? routers[0].name : '';
        if (state.hasRouter) {
            const maxOption = document.createElement('option');
            maxOption.value = MAX_OPTION_VALUE;
            maxOption.textContent = routers.length === 1
                ? `Max · ${routers[0].name}`
                : `Max · best of ${routers.length} routers`;
            els.select.appendChild(maxOption);
        }

        if (!ready.length) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = state.hasRouter ? 'Max (router only)' : 'No ready models';
            els.select.appendChild(option);
        } else {
            ready.forEach((model) => {
                const option = document.createElement('option');
                option.value = String(model.id);
                option.textContent = `${model.name} · ${model.organization || model.org || model.provider}`;
                els.select.appendChild(option);
            });
        }

        // Deep-link support: ?model=<id> preselects that model, ?model=max
        // preselects Max. Resolved after the options exist so the value is
        // always one the select actually has.
        const wanted = params.get('model');
        if (wanted === 'max' && state.hasRouter) {
            els.select.value = MAX_OPTION_VALUE;
        } else {
            const asNumber = Number(wanted || 0);
            const match = ready.find((model) => model.id === asNumber);
            if (match) els.select.value = String(match.id);
        }

        syncModelSelection();
    };

    const init = () => {
        [
            ['setup', 'direct-setup'], ['form', 'direct-form'], ['select', 'direct-model-select'],
            ['compareLink', 'direct-compare-link'], ['input', 'direct-input'], ['send', 'direct-send'],
            ['char', 'direct-char'], ['readyMeta', 'direct-ready'], ['message', 'direct-message'],
            ['workspace', 'direct-workspace'], ['heading', 'direct-heading'], ['status', 'direct-status'],
            ['turns', 'direct-turns'], ['turnCount', 'direct-turn-count'],
            ['followupForm', 'direct-followup-form'], ['followupInput', 'direct-followup-input'],
            ['followupSend', 'direct-followup-send'], ['followupMessage', 'direct-followup-message'],
            ['newButton', 'direct-new']
        ].forEach(([key, id]) => {
            els[key] = $(id);
        });
        if (!els.form) return;

        els.form.addEventListener('submit', (event) => {
            event.preventDefault();
            syncModelSelection();
            if (!state.model && !state.isMax) {
                setMessage(els.message, 'Choose a ready model first.');
                return;
            }
            runTurn(els.input.value, false);
        });

        els.input.addEventListener('input', syncSetup);
        els.select.addEventListener('change', syncModelSelection);
        els.followupInput.addEventListener('input', syncFollowup);
        els.followupForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const value = els.followupInput.value;
            els.followupInput.value = '';
            syncFollowup();
            runTurn(value, true);
        });
        els.newButton.addEventListener('click', resetChat);
        if (typeof shell.onNewBattle === 'function') shell.onNewBattle(resetChat);

        // Starter prompt cards on the empty setup screen fill the composer.
        document.querySelectorAll('.starter-card').forEach((card) => {
            card.addEventListener('click', () => {
                if (!els.input) return;
                els.input.value = card.dataset.prompt || card.textContent.trim();
                els.input.dispatchEvent(new Event('input', { bubbles: true }));
                els.input.focus();
            });
        });

        // Enter sends; Shift+Enter inserts a new line.
        els.input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                els.form.requestSubmit();
            }
        });
        els.followupInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                els.followupForm.requestSubmit();
            }
        });

        loadModels();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

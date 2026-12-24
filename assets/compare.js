/* Side-by-Side: named two-model comparison with an unranked preference vote. */
(() => {
    'use strict';

    const R = window.ArenaResponse;
    const shell = window.ArenaShell || {};
    if (!R) return;

    const state = {
        models: [],
        modelA: null,
        modelB: null,
        battleId: null,
        turns: 0,
        voted: false,
        busy: false
    };

    const $ = (id) => document.getElementById(id);
    const els = {};

    const setMessage = (node, message) => {
        if (!node) return;
        node.hidden = !message;
        node.textContent = message || '';
    };

    const setVoteEnabled = (enabled) => {
        els.votePanel?.querySelectorAll('.vote-button').forEach((button) => {
            button.disabled = !enabled;
        });
    };

    const setBusy = (busy) => {
        state.busy = busy;
        if (els.send) els.send.disabled = busy || !els.input.value.trim() || !canStart();
        if (els.followupSend) els.followupSend.disabled = busy || !els.followupInput.value.trim();
        if (els.input) els.input.readOnly = busy;
        if (els.followupInput) els.followupInput.readOnly = busy;
        if (busy) setVoteEnabled(false);
    };

    const modelLabel = (model) => `${model.name} · ${model.organization || model.org || model.provider}`;

    const readyModels = () => state.models.filter((model) => model.ready);

    const canStart = () => {
        const ready = readyModels();
        const a = Number(els.selectA?.value || 0);
        const b = Number(els.selectB?.value || 0);
        return ready.length >= 2 && a > 0 && b > 0 && a !== b;
    };

    const fillSelect = (select, selectedId) => {
        const ready = readyModels();
        select.replaceChildren();
        if (!ready.length) {
            const option = document.createElement('option');
            option.value = '';
            option.textContent = 'No ready models';
            select.appendChild(option);
            return;
        }
        ready.forEach((model) => {
            const option = document.createElement('option');
            option.value = String(model.id);
            option.textContent = modelLabel(model);
            if (model.id === selectedId) option.selected = true;
            select.appendChild(option);
        });
    };

    const syncSetup = () => {
        const ready = readyModels();
        if (els.readyMeta) {
            els.readyMeta.textContent = ready.length >= 2
                ? `${ready.length} ready models · preferences are unranked`
                : 'Need at least two ready models. Add provider keys or enable local demo models.';
        }
        R.autoResize(els.input, 260);
        if (els.char) els.char.textContent = `${els.input.value.length} / ${els.input.maxLength > 0 ? els.input.maxLength : 8000}`;
        if (!state.busy) els.send.disabled = els.input.value.trim().length === 0 || !canStart();
    };

    const syncFollowup = () => {
        R.autoResize(els.followupInput, 140);
        if (!state.busy) els.followupSend.disabled = els.followupInput.value.trim().length === 0;
    };

    const showWorkspace = () => {
        els.setup.hidden = true;
        els.workspace.hidden = false;
        // Thinking phase: only turns + status are visible.
        if (els.followupSection) els.followupSection.hidden = true;
        if (els.votePanel) els.votePanel.hidden = true;
        if (els.result) els.result.hidden = true;
    };

    const showSetup = () => {
        els.setup.hidden = false;
        els.workspace.hidden = true;
        if (els.followupSection) els.followupSection.hidden = true;
        if (els.votePanel) els.votePanel.hidden = true;
        if (els.result) els.result.hidden = true;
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
        grid.className = 'response-grid';
        const a = R.createResponsePanel({ side: 'a', title: state.modelA.name, subtitle: state.modelA.organization || state.modelA.provider });
        const b = R.createResponsePanel({ side: 'b', title: state.modelB.name, subtitle: state.modelB.organization || state.modelB.provider });
        grid.append(a.panel, b.panel);
        turn.append(promptCard, grid);
        els.turns.appendChild(turn);
        turn.scrollIntoView({ behavior: 'smooth', block: 'start' });
        return { panelA: a, panelB: b };
    };

    const resetComparison = () => {
        state.battleId = null;
        state.turns = 0;
        state.voted = false;
        els.turns.replaceChildren();
        if (els.followupInput) {
            els.followupInput.value = '';
            syncFollowup();
        }
        if (els.votePanel) els.votePanel.hidden = true;
        setVoteEnabled(true);
        if (els.result) els.result.hidden = true;
        if (els.followupSection) els.followupSection.hidden = true;
        setMessage(els.message, '');
        setMessage(els.voteMessage, '');
        els.selectA.disabled = false;
        els.selectB.disabled = false;
        showSetup();
        syncSetup();
        setBusy(false);
        els.input.focus();
    };

    const runTurn = async (prompt, followup) => {
        if (state.busy) return;
        const trimmed = prompt.trim();
        if (!trimmed) {
            setMessage(followup ? els.voteMessage : els.message, 'Write a message before sending.');
            return;
        }

        setMessage(followup ? els.voteMessage : els.message, '');
        setBusy(true);
        showWorkspace();

        if (!followup) {
            state.turns = 0;
            state.voted = false;
            els.turns.replaceChildren();
            if (els.result) els.result.hidden = true;
            if (els.votePanel) els.votePanel.hidden = true;
            setVoteEnabled(true);
            els.selectA.disabled = true;
            els.selectB.disabled = true;
        }

        state.turns += 1;
        if (els.turnCount) els.turnCount.textContent = state.turns === 1 ? 'Turn 1' : `Turn ${state.turns}`;
        const rendered = renderTurn(state.turns, trimmed);
        els.status.hidden = false;
        setVoteEnabled(false);

// Side-by-side is unranked, but the server still gates models per arena
        // (image generators cannot fight in the Text Arena and vice versa), so
        // infer the arena from the pair: matching media types compare in their
        // own arena, everything else compares as text.
        const pairArena = (!followup && state.modelA && state.modelB
            && state.modelA.model_type === 'image' && state.modelB.model_type === 'image') ? 'image'
            : (!followup && state.modelA && state.modelB
            && state.modelA.model_type === 'video' && state.modelB.model_type === 'video') ? 'video'
            : 'text';
        const payload = followup
            ? { battle_id: state.battleId, prompt: trimmed }
            : { mode: 'sidebyside', model_a_id: state.modelA.id, model_b_id: state.modelB.id, prompt: trimmed, arena: pairArena };

        // Composer style controls (temperature + style prompt). Only sent on the
        // opening turn: a follow-up belongs to a battle that was already created
        // with a style, and the server keeps that battle's settings for the rest
        // of the conversation.
        if (!followup && window.arenaStyle && typeof window.arenaStyle.payload === 'function') {
            Object.assign(payload, window.arenaStyle.payload());
        }

        try {
            const data = await R.apiFetch('api/chat.php', payload);
            els.status.hidden = true;
            const turn = data.turn || {};
            const citations = turn.citations || [];
            R.fillResponsePanel(rendered.panelA, { text: turn.response_a, error: turn.error_a, ms: turn.ms_a, images: turn.images_a, citations });
            R.fillResponsePanel(rendered.panelB, { text: turn.response_b, error: turn.error_b, ms: turn.ms_b, images: turn.images_b, citations });

            if (!data.battle_id) {
                throw new R.ApiError('The server did not return a battle id.', 500);
            }
            state.battleId = data.battle_id;
            els.votePanel.hidden = false;
            if (els.followupSection) els.followupSection.hidden = false;
            setVoteEnabled(true);

            // Let the server's resolution win for the rest of the conversation.
            if (!followup && window.arenaStyle && typeof window.arenaStyle.adopt === 'function') {
                window.arenaStyle.adopt(data.style);
            }

            if (!followup && typeof shell.addHistory === 'function') {
                shell.addHistory({ id: state.battleId, page: 'compare', prompt: trimmed, category: 'unranked' });
            }
            if (!turn.response_a && !turn.response_b) {
                setMessage(els.voteMessage, 'Both models failed to respond. You can still record “both are bad.”');
            }
        } catch (error) {
            els.status.hidden = true;
            const message = error instanceof R.ApiError ? error.message : 'The comparison failed.';
            setMessage(followup ? els.voteMessage : els.message, message);
            R.fillResponsePanel(rendered.panelA, { error: message });
            R.fillResponsePanel(rendered.panelB, { error: message });
            if (els.turns.lastElementChild) {
                els.turns.lastElementChild.remove();
                state.turns = Math.max(0, state.turns - 1);
            }
            if (!followup) {
                state.battleId = null;
                els.selectA.disabled = false;
                els.selectB.disabled = false;
                showSetup();
            } else if (state.battleId) {
                if (els.followupSection) els.followupSection.hidden = false;
                if (els.votePanel) els.votePanel.hidden = false;
            }
        } finally {
            setBusy(false);
            if (!state.busy) setVoteEnabled(!els.votePanel.hidden && !state.voted);
        }
    };

    const castPreference = async (winner) => {
        if (state.busy || state.voted || !state.battleId) return;
        setBusy(true);
        setVoteEnabled(false);
        setMessage(els.voteMessage, '');
        try {
            const result = await R.apiFetch('api/vote.php', { battle_id: state.battleId, winner });
            state.voted = true;
            const summaries = {
                a: `${result.model_a?.name || 'Model A'} was preferred.`,
                b: `${result.model_b?.name || 'Model B'} was preferred.`,
                tie: 'The responses were judged equally good.',
                both_bad: 'Both responses were flagged as unusable.'
            };
            if (els.resultSummary) els.resultSummary.textContent = summaries[result.winner || winner] || result.message || 'Preference saved.';
            els.votePanel.hidden = true;
            if (els.followupSection) els.followupSection.hidden = true;
            els.result.hidden = false;
            els.result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            R.toast(result.ranked ? 'Preference saved' : 'Unranked preference saved');
            // Post-vote feedback: why the user picked the side they did. Advisory
            // only - it never changes a rating, and every failure path is silent.
            if (window.arenaFeedback && typeof window.arenaFeedback.openFor === 'function') {
                window.arenaFeedback.openFor(state.battleId, result.winner || winner);
            }
        } catch (error) {
            setMessage(els.voteMessage, error instanceof R.ApiError ? error.message : 'The preference could not be saved.');
            setVoteEnabled(true);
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
        const a = Number(params.get('a') || 0);
        const b = Number(params.get('b') || 0);
        const first = ready.find((model) => model.id === a) || ready[0] || null;
        const second = ready.find((model) => model.id === b && (!first || model.id !== first.id)) || ready.find((model) => !first || model.id !== first.id) || null;
        state.modelA = first;
        state.modelB = second;
        fillSelect(els.selectA, first?.id);
        fillSelect(els.selectB, second?.id);
        syncSetup();
    };

    const init = () => {
        [
            ['setup', 'compare-setup'], ['form', 'compare-form'], ['selectA', 'model-a-select'], ['selectB', 'model-b-select'],
            ['swap', 'swap-models'], ['input', 'compare-input'], ['send', 'compare-send'], ['char', 'compare-char'],
            ['readyMeta', 'compare-ready'], ['message', 'compare-message'], ['workspace', 'compare-workspace'],
            ['titleA', 'compare-title-a'], ['titleB', 'compare-title-b'], ['status', 'compare-status'],
            ['statusText', 'compare-status-text'], ['turns', 'compare-turns'], ['turnCount', 'compare-turn-count'],
            ['followupForm', 'compare-followup-form'], ['followupInput', 'compare-followup-input'],
            ['followupSend', 'compare-followup-send'], ['followupSection', 'compare-followup-section'], ['votePanel', 'compare-vote-panel'],
            ['voteMessage', 'compare-vote-message'], ['result', 'compare-result'],
            ['resultSummary', 'compare-result-summary'], ['resultNew', 'compare-result-new'], ['newButton', 'compare-new']
        ].forEach(([key, id]) => {
            els[key] = $(id);
        });
        if (!els.form) return;

        els.form.addEventListener('submit', (event) => {
            event.preventDefault();
            const a = Number(els.selectA.value || 0);
            const b = Number(els.selectB.value || 0);
            state.modelA = readyModels().find((model) => model.id === a) || null;
            state.modelB = readyModels().find((model) => model.id === b) || null;
            if (!state.modelA || !state.modelB || state.modelA.id === state.modelB.id) {
                setMessage(els.message, 'Choose two different ready models.');
                return;
            }
            els.titleA.textContent = state.modelA.name;
            els.titleB.textContent = state.modelB.name;
            const value = els.input.value;
            runTurn(value, false);
        });

        els.input.addEventListener('input', syncSetup);
        els.selectA.addEventListener('change', syncSetup);
        els.selectB.addEventListener('change', syncSetup);
        els.swap.addEventListener('click', () => {
            const value = els.selectA.value;
            els.selectA.value = els.selectB.value;
            els.selectB.value = value;
            syncSetup();
        });

        els.followupInput.addEventListener('input', syncFollowup);
        els.followupForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const value = els.followupInput.value;
            els.followupInput.value = '';
            syncFollowup();
            runTurn(value, true);
        });

        els.votePanel.addEventListener('click', (event) => {
            const button = event.target.closest('.vote-button');
            if (button && !button.disabled) castPreference(button.dataset.vote);
        });
        els.newButton.addEventListener('click', resetComparison);
        els.resultNew.addEventListener('click', resetComparison);
        if (typeof shell.onNewBattle === 'function') shell.onNewBattle(resetComparison);

        loadModels();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();

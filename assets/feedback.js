/**
 * chataiopensource - post-vote feedback.
 *
 * After a vote, LMArena asks why the user picked the side they did. This module
 * fetches the reason set that applies to that particular vote from
 * api/feedback.php, renders it as checkboxes, and saves the selection.
 *
 * The reason set is chosen by the server from how the battle was actually
 * decided, so the client never decides which reasons are legitimate. Feedback is
 * advisory: it never changes a rating, and every failure path here is silent
 * from the user's point of view - the composer keeps working either way.
 *
 * The module is page-agnostic: it takes the element IDs it should use from the
 * `data-feedback-prefix` attribute on the panel root, so the same code powers
 * the feedback block on the battle, side-by-side and direct-chat pages. On a
 * page with no root element it does nothing at all.
 */
(function () {
    'use strict';

    const $ = (id) => document.getElementById(id);

    const prefix = () => {
        const root = $('feedback') || $('compare-feedback') || $('direct-feedback');
        if (!root) return null;
        const attr = root.getAttribute('data-feedback-prefix');
        // The battle page has no prefix attribute and uses the bare `feedback-*`
        // IDs; every other page sets one (e.g. `compare` -> `compare-feedback-*`).
        return (attr && attr.trim()) || 'feedback';
    };

    const pick = (base) => $(prefix() + '-' + base);

    const state = {
        battleId: 0,
        reasons: [],
        selected: new Set(),
        open: false,
        saving: false,
        // True once the selection has been accepted, so save() cannot be
        // triggered again and renderStatus can keep the button disabled.
        saved: false,
        // An explicit message ("Thanks - recorded.", or a server error) that
        // takes precedence over the selection count. Kept in state rather than
        // written straight to the DOM so that a later re-render cannot clobber it.
        message: ''
    };

    const els = {};

    /* Rendering ------------------------------------------------------------- */

    const questionFor = (outcome) => {
        switch (outcome) {
            case 'both_bad':
                return 'What was wrong with both?';
            case 'tie':
                return 'Why were they a tie?';
            default:
                return 'Why did you pick that one?';
        }
    };

    const selectedCount = () => state.selected.size;

    const renderStatus = () => {
        if (!els.status) return;
        const count = selectedCount();
        if (els.save) els.save.disabled = state.saving || count === 0 || state.saved === true;

        if (state.message !== '') {
            els.status.textContent = state.message;
            return;
        }
        if (count === 0) {
            els.status.textContent = '';
        } else {
            els.status.textContent = count === 1 ? '1 reason selected' : count + ' reasons selected';
        }
    };

    const renderOptions = () => {
        if (!els.options) return;
        els.options.replaceChildren();

        state.reasons.forEach((reason) => {
            const id = 'feedback-reason-' + reason.slug;
            const label = document.createElement('label');
            label.className = 'feedback-option';
            label.setAttribute('for', id);

            const input = document.createElement('input');
            input.type = 'checkbox';
            input.id = id;
            input.value = reason.slug;
            input.checked = state.selected.has(reason.slug);
            input.addEventListener('change', () => {
                if (input.checked) {
                    state.selected.add(reason.slug);
                } else {
                    state.selected.delete(reason.slug);
                }
                // Any edit clears a previous success/failure notice: it no longer
                // describes what is on screen.
                state.message = '';
                renderStatus();
            });

            const text = document.createElement('span');
            text.textContent = reason.label;

            label.appendChild(input);
            label.appendChild(text);
            els.options.appendChild(label);
        });
    };

    const setOpen = (open) => {
        state.open = open;
        if (!els.panel || !els.toggle) return;
        els.panel.hidden = !open;
        els.toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    /* Saving ---------------------------------------------------------------- */

    const save = async () => {
        if (state.saving || state.saved === true || state.battleId <= 0 || selectedCount() === 0) return;
        state.saving = true;
        state.message = '';
        renderStatus();

        try {
            const response = await fetch('api/feedback.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ battle_id: state.battleId, reasons: Array.from(state.selected) })
            });
            const data = await response.json().catch(() => ({}));

            if (!response.ok || data.ok !== true) {
                state.message = data.error || 'Could not save. Try again.';
                return;
            }

            state.saved = true;
            state.message = 'Thanks — recorded.';
            // Keep the panel open but locked: silently closing it would look like
            // the answers were thrown away.
            els.options.querySelectorAll('input').forEach((input) => { input.disabled = true; });
            if (els.toggle) els.toggle.disabled = true;
        } catch (err) {
            state.message = 'Could not save. Try again.';
        } finally {
            state.saving = false;
            renderStatus();
        }
    };

    /* Entry point ----------------------------------------------------------- */

    /**
     * Show the feedback panel for a battle that has just been voted on.
     *
     * @param {number} battleId
     * @param {string} [outcome] Optional hint; the server's answer wins.
     */
    const openFor = async (battleId, outcome) => {
        if (!els.root) return;

        // Reset first, then validate. Bailing out before the reset would leave
        // the previous battle's panel - and its selection - on screen.
        reset();
        if (!battleId || battleId <= 0) return;

        state.battleId = battleId;

        try {
            const response = await fetch('api/feedback.php?battle_id=' + encodeURIComponent(battleId), {
                headers: { Accept: 'application/json' }
            });
            if (!response.ok) return;
            const data = await response.json();
            if (data.ok !== true) return;
            // Guard against a slow response for a battle the user has moved on from.
            if (state.battleId !== battleId) return;

            state.reasons = Array.isArray(data.reasons) ? data.reasons : [];
            (data.selected || []).forEach((slug) => state.selected.add(slug));
            if (data.outcome && els.question) {
                els.question.textContent = questionFor(data.outcome);
            }
            if (state.reasons.length === 0) return;

            renderOptions();
            renderStatus();
            els.root.hidden = false;
        } catch (err) {
            /* feedback is optional; stay hidden */
        }
    };

    const reset = () => {
        state.battleId = 0;
        state.reasons = [];
        state.selected = new Set();
        state.saving = false;
        state.saved = false;
        state.message = '';
        if (els.root) {
            els.root.hidden = true;
            els.root.querySelectorAll('input').forEach((input) => { input.disabled = false; });
        }
        if (els.toggle) els.toggle.disabled = false;
        if (els.options) els.options.replaceChildren();
        if (els.status) els.status.textContent = '';
        setOpen(false);
    };

    const init = () => {
        els.root = $('feedback') || $('compare-feedback') || $('direct-feedback');
        if (!els.root) return;

        const p = pick;
        els.toggle = p('toggle');
        els.panel = p('panel');
        els.options = p('options');
        els.status = p('status');
        els.save = p('save');
        els.question = p('question');

        if (els.toggle) {
            els.toggle.addEventListener('click', () => setOpen(!state.open));
        }
        if (els.save) {
            els.save.addEventListener('click', save);
        }
        renderStatus();
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();

    window.arenaFeedback = { openFor, reset, save, state };
})();

/* Coding Sandbox: build two agent projects side by side, preview them, and
 * judge the better build. */
(() => {
    'use strict';

    const shell = window.ArenaShell || {};
    const state = {
        sessionId: null,
        voted: false,
        busy: false
    };

    const $ = (id) => document.getElementById(id);
    const els = {};

    const cacheElements = () => {
        ['sandbox-form', 'sandbox-prompt', 'sandbox-model-a', 'sandbox-model-b',
            'sandbox-build', 'sandbox-message', 'sandbox-hint', 'sandbox-workspace',
            'sb-files-a', 'sb-files-b', 'sb-preview-a', 'sb-preview-b',
            'sb-steps', 'sb-vote', 'sb-reveal', 'sb-followup', 'sb-followup-input',
            'sb-mark-a', 'sb-mark-b'
        ].forEach((id) => {
            els[id.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = $(id);
        });
    };

    const showToast = (message, variant) => {
        if (typeof shell.showToast === 'function') shell.showToast(message, variant);
    };

    const setMessage = (message, variant) => {
        if (!els.sandboxMessage) return;
        if (!message) {
            els.sandboxMessage.hidden = true;
            els.sandboxMessage.textContent = '';
            return;
        }
        els.sandboxMessage.textContent = message;
        els.sandboxMessage.classList.toggle('is-success', variant === 'success');
        els.sandboxMessage.hidden = false;
    };

    const isDemoModel = (value) => value === '' || value === 'demo';

    const svgIcon = (name) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    /* Model selects ------------------------------------------------------- */
    const populateModelSelects = () => {
        if (!els.sandboxModelA || !els.sandboxModelB) return;
        const placeholder = (label) => {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = label;
            return opt;
        };
        [els.sandboxModelA, els.sandboxModelB].forEach((select) => {
            select.replaceChildren(placeholder('Demo (built-in)'));
        });
        fetch('api/models.php?model_type=agent', { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((data) => {
                const models = Array.isArray(data.models) ? data.models : [];
                models.forEach((m) => {
                    [els.sandboxModelA, els.sandboxModelB].forEach((select) => {
                        const opt = document.createElement('option');
                        opt.value = String(m.id);
                        opt.textContent = `${m.name || 'Agent'} (${m.provider || '?'})`;
                        select.appendChild(opt);
                    });
                });
            })
            .catch(() => { /* keep the demo defaults */ });
    };

    /* Rendering ---------------------------------------------------------- */
    const pickMainHtml = (files) => {
        if (!Array.isArray(files)) return null;
        const html = files.filter((f) => /\.html?$/i.test(f.path));
        return html.find((f) => f.path.toLowerCase() === 'index.html') || html[0] || null;
    };

    const renderFiles = (container, files, onPreview) => {
        container.replaceChildren();
        if (!Array.isArray(files) || files.length === 0) {
            const p = document.createElement('p');
            p.className = 'sb-empty';
            p.textContent = 'No files yet.';
            container.appendChild(p);
            return;
        }
        files.forEach((file) => {
            const details = document.createElement('details');
            details.className = 'sb-file';
            const summary = document.createElement('summary');
            const name = document.createElement('span');
            name.className = 'sb-file-name';
            name.textContent = file.path;
            const size = document.createElement('span');
            size.className = 'sb-file-size';
            size.textContent = `${file.size} B`;
            summary.append(name, size);
            const pre = document.createElement('pre');
            pre.textContent = file.content;
            details.append(summary, pre);
            container.appendChild(details);
            if (onPreview && /\.html?$/i.test(file.path)) {
                summary.classList.add('is-previewable');
                summary.addEventListener('click', () => onPreview(file.path));
            }
        });
    };

    const renderPreview = (iframe, files) => {
        if (!iframe) return;
        const main = pickMainHtml(files);
        if (main) {
            iframe.hidden = false;
            iframe.srcdoc = main.content;
        } else {
            iframe.hidden = true;
        }
    };

    const renderSteps = (sides) => {
        if (!els.sbSteps) return;
        els.sbSteps.replaceChildren();
        ['a', 'b'].forEach((side) => {
            const data = sides[side];
            const steps = Array.isArray(data.steps) ? data.steps : [];
            const details = document.createElement('details');
            details.className = 'agent-trace';
            const summary = document.createElement('summary');
            summary.textContent = `Side ${side.toUpperCase()} — agent steps (${steps.length})`;
            const list = document.createElement('ol');
            list.className = 'agent-trace-list';
            steps.forEach((s) => {
                const li = document.createElement('li');
                li.classList.add('agent-trace-step', s.ok ? 'is-ok' : 'is-fail');
                const tool = document.createElement('strong');
                tool.textContent = s.tool || '?';
                const label = document.createElement('span');
                label.textContent = s.ok ? 'ok' : 'failed';
                li.append(tool, label);
                list.appendChild(li);
            });
            details.append(summary, list);
            els.sbSteps.appendChild(details);
        });
    };

    const renderSides = (data) => {
        const sides = data.sides || {};
        const mark = (side) => (side === 'a' ? els.sbMarkA : els.sbMarkB);
        const filesId = (side) => (side === 'a' ? els.sbFilesA : els.sbFilesB);
        const previewId = (side) => (side === 'a' ? els.sbPreviewA : els.sbPreviewB);

        ['a', 'b'].forEach((side) => {
            const s = sides[side] || {};
            if (mark(side)) mark(side).textContent = side.toUpperCase();
            renderFiles(filesId(side), s.files, () => renderPreview(previewId(side), s.files));
            renderPreview(previewId(side), s.files);
            if (s.synthetic) {
                const badge = document.querySelector(`.sandbox-panel[data-side="${side}"] .sb-synthetic-badge`);
                if (badge) badge.hidden = false;
            }
            if (s.verify) {
                const head = document.querySelector(`.sandbox-panel[data-side="${side}"] .sandbox-panel-head`);
                if (head && !head.querySelector('.sb-verify')) {
                    const badge = document.createElement('span');
                    badge.className = 'sb-verify' + (s.verify.ok ? ' is-ok' : ' is-fail');
                    badge.textContent = s.verify.ok ? '✓ verified' : '! issues';
                    badge.title = s.verify.summary || '';
                    head.appendChild(badge);
                }
            }
        });
        renderSteps(sides);
    };

    const reveal = () => {
        if (!state.sessionId || !els.sbReveal) return;
        fetch(`api/sandbox.php?session_id=${encodeURIComponent(state.sessionId)}&reveal=1`, {
            headers: { Accept: 'application/json' }
        }).then((r) => r.json()).then((data) => {
            const a = data.a && data.a.name ? data.a.name : 'Side A';
            const b = data.b && data.b.name ? data.b.name : 'Side B';
            els.sbReveal.textContent = `Side A was ${a}. Side B was ${b}.`;
        }).catch(() => {
            els.sbReveal.textContent = 'Could not reveal models right now.';
        });
    };

    // The vote is recorded server-side first; the reveal endpoint refuses to
    // name the models until that row exists. Recording locally and asking
    // for the reveal anyway would just get a 403.
    const recordVote = async (winner) => {
        const response = await fetch('api/sandbox.php?action=vote', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ session_id: state.sessionId, winner })
        });
        const data = await response.json().catch(() => null);
        if (!response.ok || !data || !data.ok) {
            throw new Error((data && data.error) || `Vote failed (HTTP ${response.status}).`);
        }
    };

    /* Build flow --------------------------------------------------------- */
    const setBusy = (busy) => {
        state.busy = busy;
        if (els.sandboxBuild) els.sandboxBuild.disabled = busy;
        if (els.sandboxBuild) els.sandboxBuild.innerHTML = '';
        if (els.sandboxBuild) els.sandboxBuild.append(svgIcon('arrow-up-right'), document.createTextNode(busy ? ' Building…' : ' Build'));
    };

    const runBuild = async ({ followup }) => {
        const prompt = (followup || els.sandboxPrompt.value || '').trim();
        if (!prompt) {
            setMessage('Write a build prompt first.', '');
            return;
        }
        const modelA = els.sandboxModelA ? els.sandboxModelA.value : '';
        const modelB = els.sandboxModelB ? els.sandboxModelB.value : '';
        const body = {
            prompt,
            session_id: followup ? state.sessionId : undefined,
            followup: followup || undefined,
            model_a: isDemoModel(modelA) ? undefined : modelA,
            model_b: isDemoModel(modelB) ? undefined : modelB
        };
        setBusy(true);
        setMessage('');
        try {
            const response = await fetch('api/sandbox.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(body)
            });
            const text = await response.text();
            let data = null;
            try { data = text ? JSON.parse(text) : null; } catch (_) { data = null; }
            if (!response.ok || !data || !data.ok) {
                throw new Error((data && data.error) || `Request failed (HTTP ${response.status}).`);
            }
            state.sessionId = data.session_id;
            state.voted = false;
            if (els.sandboxWorkspace) els.sandboxWorkspace.hidden = false;
            renderSides(data);
            if (els.sbVote) els.sbVote.hidden = false;
            if (els.sbReveal) els.sbReveal.hidden = true;
            if (els.sbFollowup) els.sbFollowup.hidden = false;
            if (els.sbFollowupInput) els.sbFollowupInput.value = '';
            setMessage('', 'success');
        } catch (error) {
            setMessage(error.message, '');
            showToast(error.message, 'error');
        } finally {
            setBusy(false);
        }
    };

    /* Wire up ------------------------------------------------------------ */
    const init = () => {
        cacheElements();
        populateModelSelects();
        if (els.sandboxForm) {
            els.sandboxForm.addEventListener('submit', (e) => {
                e.preventDefault();
                runBuild({ followup: false });
            });
        }
        if (els.sbVote) {
            els.sbVote.querySelectorAll('button[data-vote]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    if (state.voted) return;
                    state.voted = true;
                    if (els.sbVote) {
                        els.sbVote.querySelectorAll('button[data-vote]').forEach((b) => {
                            b.disabled = true;
                            b.classList.toggle('is-selected', b === btn);
                        });
                    }
                    try {
                        await recordVote(btn.dataset.vote || 'tie');
                    } catch (error) {
                        // The vote did not land: re-enable the buttons so a
                        // transient failure does not strand the visitor.
                        state.voted = false;
                        if (els.sbVote) {
                            els.sbVote.querySelectorAll('button[data-vote]').forEach((b) => {
                                b.disabled = false;
                                b.classList.remove('is-selected');
                            });
                        }
                        showToast(error.message, 'error');
                        return;
                    }
                    if (els.sbReveal) els.sbReveal.hidden = false;
                    reveal();
                });
            });
        }
        if (els.sbFollowup) {
            els.sbFollowup.addEventListener('submit', (e) => {
                e.preventDefault();
                runBuild({ followup: true });
            });
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

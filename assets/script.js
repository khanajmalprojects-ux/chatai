/* Arena battle flow: prompt -> anonymous comparison -> follow-ups -> vote -> reveal. */
(() => {
    'use strict';

    const shell = window.ArenaShell || {};
    const els = {};
    const state = {
        battleId: null,
        category: 'overall',
        arena: 'text',
        turns: 0,
        voted: false,
        busy: false,
        timer: null,
        elapsed: 0,
        attachments: [],
        mockMode: false,
        latencyA: 0,
        latencyB: 0
    };

    // Restore practice mode preference across reloads.
    try {
        state.mockMode = localStorage.getItem(PRACTICE_KEY) === '1';
    } catch (_) { /* ignore */ }

    const $ = (id) => document.getElementById(id);

    const cacheElements = () => {
        [
            'prompt-form', 'prompt-input', 'send-btn', 'char-count', 'form-message', 'category-select',
            'battle-landing', 'battle-workspace', 'battle-turns', 'battle-status', 'battle-status-text',
            'battle-category', 'battle-title', 'new-battle-btn', 'result-new-battle', 'followup-section',
            'followup-form', 'followup-input', 'followup-send', 'turn-count', 'vote-panel', 'vote-message',
            'vote-result', 'result-summary', 'rating-results', 'result-share',
            'result-share-link', 'result-share-copy', 'attachment-bar',
            'practice-toggle', 'practice-hint', 'practice-badge',
            'attachment-list', 'attachment-input', 'vote-title'
        ].forEach((id) => {
            els[id.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = $(id);
        });
    };

    /* Utilities ------------------------------------------------------------ */
    const showToast = (message, variant) => {
        if (typeof shell.showToast === 'function') shell.showToast(message, variant);
    };

    const setMessage = (node, message, variant) => {
        if (!node) return;
        if (!message) {
            node.hidden = true;
            node.textContent = '';
            return;
        }
        node.textContent = message;
        node.classList.toggle('is-success', variant === 'success');
        node.hidden = false;
    };

    const svgIcon = (name, className) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        if (className) svg.setAttribute('class', className);
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    const formatDuration = (ms) => {
        const seconds = Math.max(0, Math.round(ms / 1000));
        if (seconds < 60) return `${seconds}s`;
        const minutes = Math.floor(seconds / 60);
        return `${minutes}m ${String(seconds % 60).padStart(2, '0')}s`;
    };

    const autoResize = (textarea, max) => {
        if (!textarea) return;
        textarea.style.height = 'auto';
        textarea.style.height = `${Math.min(textarea.scrollHeight, max)}px`;
    };

    class ApiError extends Error {
        constructor(message, status) {
            super(message);
            this.name = 'ApiError';
            this.status = status;
        }
    }

    const api = async (path, payload) => {
        let response;
        try {
            response = await fetch(path, window.ArenaShell.withByok({
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload || {})
            }));
        } catch (_) {
            throw new ApiError('Could not reach the server. Check your connection and try again.', 0);
        }

        const text = await response.text();
        let data = null;
        if (text) {
            try {
                data = JSON.parse(text);
            } catch (_) {
                data = null;
            }
        }
        if (!response.ok || !data) {
            const message = (data && data.error) || (response.status === 404
                ? 'The API endpoint is missing. Make sure the api/ folder is deployed.'
                : `Request failed (HTTP ${response.status}).`);
            throw new ApiError(message, response.status);
        }
        return data;
    };

    /* Streaming (SSE) chat request ---------------------------------------- */
    const appendStreamText = (panel, fullText) => {
        const body = panel.querySelector('.response-body');
        if (!body) return;
        if (!body.dataset.streaming) {
            body.dataset.streaming = '1';
            body.replaceChildren();
            const node = document.createElement('div');
            node.className = 'response-stream-text is-streaming';
            node.setAttribute('role', 'region');
            node.setAttribute('aria-live', 'polite');
            node.setAttribute('aria-label', 'Streaming response');
            body.appendChild(node);
        }
        const node = body.firstElementChild;
        if (node) node.textContent = fullText;
    };

    const readSSE = async (response, { onToken, onDone }) => {
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        const processEvent = (block) => {
            let event = 'message';
            let data = '';
            for (const line of block.split('\n')) {
                if (line.startsWith('event:')) event = line.slice(6).trim();
                else if (line.startsWith('data:')) data += line.slice(5).trim();
            }
            if (!data) return;
            let parsed;
            try { parsed = JSON.parse(data); } catch (_) { return; }
            if (event === 'token') onToken(parsed);
            else if (event === 'done') onDone(parsed);
        };
        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, { stream: true });
            let idx;
            while ((idx = buffer.indexOf('\n\n')) !== -1) {
                const block = buffer.slice(0, idx);
                buffer = buffer.slice(idx + 2);
                processEvent(block);
            }
        }
    };

    // Like api() but asks the server to stream and appends tokens to the two
    // battle panels as they arrive. Resolves with the final "done" payload.
    // Falls back to plain JSON when the server (or a proxy) does not stream.
    const requestChat = (payload, panelA, panelB) => new Promise((resolve, reject) => {
        fetch('api/chat.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'text/event-stream' },
            body: JSON.stringify({ ...payload, stream: true })
        }).then(async (response) => {
            const type = (response.headers.get('content-type') || '').toLowerCase();
            if (!response.ok || !type.includes('text/event-stream')) {
                const text = await response.text();
                let data = null;
                if (text) { try { data = JSON.parse(text); } catch (_) { data = null; } }
                if (!response.ok || !data) {
                    reject(new ApiError((data && data.error) || `Request failed (HTTP ${response.status}).`, response.status));
                } else {
                    resolve(data);
                }
                return;
            }
            const acc = { a: '', b: '' };
            let donePayload = null;
            readSSE(response, {
                onToken: ({ side, text }) => {
                    if (side !== 'a' && side !== 'b') return;
                    acc[side] += text;
                    appendStreamText(side === 'a' ? panelA : panelB, acc[side]);
                },
                onDone: (p) => { donePayload = p; }
            }).then(() => {
                if (donePayload) resolve(donePayload);
                else reject(new ApiError('Stream ended without a completion event.', 502));
            }).catch(reject);
        }).catch(() => reject(new ApiError('Could not reach the server. Check your connection and try again.', 0)));
    });

    /* Safe markdown rendering --------------------------------------------- */
    const SAFE_PROTOCOL = /^(https?:|mailto:)/i;
    const BLOCK_START = /^(```|\s*```|#{1,6}\s|>\s?|([-*+]|\d+[.)])\s|\s*(---+|___+|\*\*\*+)\s*$)/;
    const isDelimiterRow = (line) => /^\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(line);
    const splitRow = (line) => {
        const trimmed = line.trim().replace(/^\||\|$/g, '');
        return trimmed.split('|').map((cell) => cell.trim());
    };

    // Render a fenced code block as a self-contained card: a header row with
    // the language label and a copy button, plus the preformatted body.
    const renderCodeBlock = (root, codeLines, lang) => {
        const wrap = document.createElement('div');
        wrap.className = 'code-block';

        const header = document.createElement('div');
        header.className = 'code-block-header';

        if (lang) {
            const langEl = document.createElement('span');
            langEl.className = 'code-lang';
            langEl.textContent = lang;
            header.appendChild(langEl);
        }

        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'code-copy';
        copy.setAttribute('aria-label', 'Copy code');
        copy.textContent = 'Copy';
        const codeText = codeLines.join('\n');
        copy.addEventListener('click', () => {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(codeText).then(
                    () => {
                        copy.textContent = 'Copied';
                        copy.classList.add('is-copied');
                        window.setTimeout(() => { copy.textContent = 'Copy'; copy.classList.remove('is-copied'); }, 1500);
                    },
                    () => { copy.textContent = 'Copy failed'; }
                );
            } else {
                copy.textContent = 'Copy unavailable';
            }
        });
        header.appendChild(copy);

        const pre = document.createElement('pre');
        const codeEl = document.createElement('code');
        codeEl.textContent = codeText;
        pre.appendChild(codeEl);

        wrap.append(header, pre);
        root.appendChild(wrap);
    };

    const renderTable = (root, lines, index) => {
        const header = splitRow(lines[index]);
        const alignments = splitRow(lines[index + 1]).map((cell) => {
            if (/^:-+:$/.test(cell)) return 'center';
            if (/^-+:$/.test(cell)) return 'right';
            return 'left';
        });
        const table = document.createElement('table');
        const head = document.createElement('thead');
        const headRow = document.createElement('tr');
        header.forEach((cell, position) => {
            const th = document.createElement('th');
            th.style.textAlign = alignments[position] || 'left';
            appendInline(th, cell);
            headRow.appendChild(th);
        });
        head.appendChild(headRow);
        table.appendChild(head);

        const body = document.createElement('tbody');
        index += 2;
        while (index < lines.length && lines[index].includes('|') && lines[index].trim() !== '') {
            const row = document.createElement('tr');
            splitRow(lines[index]).forEach((cell, position) => {
                const td = document.createElement('td');
                td.style.textAlign = alignments[position] || 'left';
                appendInline(td, cell);
                row.appendChild(td);
            });
            body.appendChild(row);
            index += 1;
        }
        table.appendChild(body);
        root.appendChild(table);
        return index;
    };

    const appendInline = (parent, raw) => {
        const pattern = /(`[^`]+`)|(\*\*[^*\n]+\*\*)|(__[^_\n]+__)|(\*[^*\n]+\*)|(_[^_\n]+_)|(\[[^\]]+\]\([^)\s]+\))/g;
        let lastIndex = 0;
        let match;

        const pushText = (value) => {
            if (!value) return;
            value.split('\n').forEach((chunk, index) => {
                if (index > 0) parent.appendChild(document.createElement('br'));
                parent.appendChild(document.createTextNode(chunk));
            });
        };

        while ((match = pattern.exec(raw)) !== null) {
            pushText(raw.slice(lastIndex, match.index));
            lastIndex = pattern.lastIndex;
            const token = match[0];

            if (token.startsWith('`')) {
                const code = document.createElement('code');
                code.textContent = token.slice(1, -1);
                parent.appendChild(code);
            } else if (token.startsWith('**') || token.startsWith('__')) {
                const strong = document.createElement('strong');
                strong.textContent = token.slice(2, -2);
                parent.appendChild(strong);
            } else if (token.startsWith('[')) {
                const split = token.indexOf('](');
                const label = token.slice(1, split);
                const href = token.slice(split + 2, -1);
                if (SAFE_PROTOCOL.test(href)) {
                    const link = document.createElement('a');
                    link.href = href;
                    link.textContent = label;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer nofollow';
                    parent.appendChild(link);
                } else {
                    pushText(label);
                }
            } else {
                const em = document.createElement('em');
                em.textContent = token.slice(1, -1);
                parent.appendChild(em);
            }
        }
        pushText(raw.slice(lastIndex));
    };

    const renderMarkdown = (root, text) => {
        root.replaceChildren();
        const lines = String(text ?? '').replace(/\r\n?/g, '\n').split('\n');
        let index = 0;

        while (index < lines.length) {
            const line = lines[index];

            if (!line.trim()) {
                index += 1;
                continue;
            }

            const fence = line.match(/^\s*```(\w+)?\s*$/);
            if (fence) {
                const code = [];
                index += 1;
                while (index < lines.length && !/^\s*```\s*$/.test(lines[index])) {
                    code.push(lines[index]);
                    index += 1;
                }
                index += 1;
                renderCodeBlock(root, code, fence[1] || '');
                continue;
            }

            const heading = line.match(/^(#{1,6})\s+(.*)$/);
            if (heading) {
                const level = Math.min(heading[1].length + 1, 6);
                const title = document.createElement(`h${level}`);
                appendInline(title, heading[2]);
                root.appendChild(title);
                index += 1;
                continue;
            }

            if (/^\s*(---+|___+|\*\*\*+)\s*$/.test(line)) {
                root.appendChild(document.createElement('hr'));
                index += 1;
                continue;
            }

            if (/^>\s?/.test(line)) {
                const quote = document.createElement('blockquote');
                while (index < lines.length && /^>\s?/.test(lines[index])) {
                    appendInline(quote, lines[index].replace(/^>\s?/, ''));
                    index += 1;
                }
                root.appendChild(quote);
                continue;
            }

            // GFM table: a row followed by a delimiter row.
            if (line.includes('|') && index + 1 < lines.length && isDelimiterRow(lines[index + 1])) {
                index = renderTable(root, lines, index);
                continue;
            }

            const listMatch = line.match(/^\s*([-*+]|\d+[.)])\s+(.*)$/);
            if (listMatch) {
                const ordered = /\d/.test(listMatch[1]);
                const list = document.createElement(ordered ? 'ol' : 'ul');
                while (index < lines.length) {
                    const item = lines[index].match(/^\s*([-*+]|\d+[.)])\s+(.*)$/);
                    if (!item || /\d/.test(item[1]) !== ordered) break;
                    const li = document.createElement('li');
                    appendInline(li, item[2]);
                    index += 1;
                    while (index < lines.length && /^\s{2,}\S/.test(lines[index]) && !/^\s*([-*+]|\d+[.)])\s+/.test(lines[index])) {
                        appendInline(li, '\n' + lines[index].trim());
                        index += 1;
                    }
                    list.appendChild(li);
                }
                root.appendChild(list);
                continue;
            }

            const paragraph = [line];
            index += 1;
            while (index < lines.length && lines[index].trim() && !BLOCK_START.test(lines[index])) {
                paragraph.push(lines[index]);
                index += 1;
            }
            const p = document.createElement('p');
            appendInline(p, paragraph.join('\n'));
            root.appendChild(p);
        }
    };

    /* Turn rendering ------------------------------------------------------- */
    const createSkeleton = () => {
        const wrap = document.createElement('div');
        wrap.className = 'loading-block';

        const thinking = document.createElement('div');
        thinking.className = 'loading-thinking';
        thinking.setAttribute('role', 'status');
        thinking.setAttribute('aria-live', 'polite');
        for (let i = 0; i < 3; i += 1) {
            const dot = document.createElement('span');
            dot.className = 'loading-dot';
            thinking.appendChild(dot);
        }
        const label = document.createElement('span');
        label.className = 'loading-thinking-label';
        label.textContent = 'Thinking';
        thinking.appendChild(label);
        wrap.appendChild(thinking);

        for (let i = 0; i < 5; i += 1) {
            const line = document.createElement('div');
            line.className = 'loading-line';
            wrap.appendChild(line);
        }
        return wrap;
    };

    const createErrorState = (message) => {
        const wrap = document.createElement('div');
        wrap.className = 'response-error';
        wrap.appendChild(svgIcon('alert'));
        const strong = document.createElement('strong');
        strong.textContent = 'No response';
        const p = document.createElement('p');
        p.textContent = message || 'This model did not return an answer. You can still vote for the other side.';
        wrap.append(strong, p);
        return wrap;
    };

    const createPanel = (side, turnNumber) => {
        const panel = document.createElement('article');
        panel.className = 'response-panel';
        panel.dataset.side = side;

        const header = document.createElement('header');
        header.className = 'response-panel-header';

        const identity = document.createElement('div');
        identity.className = 'model-identity';
        const mark = document.createElement('span');
        mark.className = 'anonymous-mark';
        mark.textContent = side.toUpperCase();
        const text = document.createElement('div');
        text.className = 'model-identity-text';
        const name = document.createElement('strong');
        name.textContent = `Anonymous ${side.toUpperCase()}`;
        const sub = document.createElement('span');
        sub.textContent = 'Identity hidden until you vote';
        text.append(name, sub);
        identity.append(mark, text);

        const actions = document.createElement('div');
        actions.className = 'panel-actions';
        const stat = document.createElement('span');
        stat.className = 'panel-stat';
        stat.textContent = '…';
        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'copy-button';
        copy.hidden = true;
        copy.setAttribute('aria-label', `Copy response ${side.toUpperCase()}`);
        copy.appendChild(svgIcon('copy'));
        copy.addEventListener('click', () => {
            const body = panel.querySelector('.response-body');
            if (!body) return;
            const text = body.dataset.rawText || body.innerText;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(
                    () => showToast(`Response ${side.toUpperCase()} copied`),
                    () => showToast('Copy failed — select the text manually', 'error')
                );
            } else {
                showToast('Copy is unavailable in this browser', 'error');
            }
        });
        actions.append(stat, copy);

        header.append(identity, actions);

        const body = document.createElement('div');
        body.className = 'response-body';
        body.dataset.turn = String(turnNumber);
        body.appendChild(createSkeleton());

        panel.append(header, body);
        return panel;
    };

    const SAFE_MEDIA = /^(https:\/\/|data:(image|video)\/[a-z+]+;base64,)/i;
    const isVideoMedia = (src) => /^data:video\//i.test(src) || /\.(mp4|webm|mov)(\?|#|$)/i.test(src);

    const renderMedia = (body, images) => {
        const list = Array.isArray(images) ? images.filter((src) => typeof src === 'string' && SAFE_MEDIA.test(src)) : [];
        if (!list.length) return;
        const wrap = document.createElement('div');
        wrap.className = 'response-media';
        list.slice(0, 4).forEach((src, index) => {
            const figure = document.createElement('figure');
            figure.className = 'response-image';
            if (isVideoMedia(src)) {
                const video = document.createElement('video');
                video.src = src;
                video.controls = true;
                video.preload = 'metadata';
                video.setAttribute('aria-label', `Generated video ${index + 1}`);
                figure.appendChild(video);
            } else {
                const img = document.createElement('img');
                img.src = src;
                img.alt = `Generated image ${index + 1}`;
                img.loading = 'lazy';
                figure.appendChild(img);
            }
            wrap.appendChild(figure);
        });
        body.prepend(wrap);
    };

    const citationHost = (url) => {
        try {
            return new URL(url).hostname.replace(/^www\./, '');
        } catch (_) {
            return '';
        }
    };

    // Horizontal source rail above the answer. Each numbered pill shows a
    // hover/focus preview card with the source title, host and snippet.
    const renderCitations = (body, citations) => {
        const list = (Array.isArray(citations) ? citations : [])
            .filter((c) => c && typeof c.url === 'string' && SAFE_PROTOCOL.test(c.url))
            .slice(0, 5);
        if (!list.length) return;
        const rail = document.createElement('div');
        rail.className = 'source-rail';
        rail.setAttribute('aria-label', 'Sources');
        list.forEach((c, index) => {
            const wrap = document.createElement('span');
            wrap.className = 'source-item';
            const pill = document.createElement('a');
            pill.className = 'source-pill';
            pill.href = c.url;
            pill.target = '_blank';
            pill.rel = 'noopener noreferrer nofollow';
            const num = document.createElement('span');
            num.className = 'source-num';
            num.textContent = String(index + 1);
            const host = document.createElement('span');
            host.className = 'source-host';
            host.textContent = citationHost(c.url) || 'source';
            pill.append(num, host);

            const pop = document.createElement('span');
            pop.className = 'source-pop';
            pop.setAttribute('role', 'tooltip');
            const popTitle = document.createElement('strong');
            popTitle.textContent = c.title || c.url;
            const popHost = document.createElement('small');
            popHost.textContent = citationHost(c.url);
            pop.append(popTitle, popHost);
            if (c.snippet) {
                const snippet = document.createElement('span');
                snippet.textContent = String(c.snippet).slice(0, 220);
                pop.appendChild(snippet);
            }
            wrap.append(pill, pop);
            rail.appendChild(wrap);
        });
        body.prepend(rail);
    };

    const extractHtmlPreview = (text) => {
        const match = String(text || '').match(/```html\n([\s\S]{20,60000}?)\n```/i);
        return match ? match[1] : null;
    };

    const renderWebPreview = (body, text) => {
        if (state.arena !== 'webdev') return;
        const html = extractHtmlPreview(text);
        if (!html) return;
        const details = document.createElement('details');
        details.className = 'web-preview';
        details.open = true;
        const summary = document.createElement('summary');
        summary.textContent = 'Live preview';
        details.appendChild(summary);
        const frame = document.createElement('iframe');
        frame.className = 'web-preview-frame';
        frame.setAttribute('sandbox', '');
        frame.setAttribute('loading', 'lazy');
        frame.setAttribute('title', 'Rendered page preview');
        frame.srcdoc = html;
        details.appendChild(frame);
        body.appendChild(details);
    };

    const fillPanel = (panel, side, payload) => {
        const body = panel.querySelector('.response-body');
        const stat = panel.querySelector('.panel-stat');
        const copy = panel.querySelector('.copy-button');
        const text = typeof payload === 'string' ? payload : (payload && payload.text) || '';
        const error = typeof payload === 'object' && payload ? payload.error : '';
        const ms = typeof payload === 'object' && payload ? Number(payload.ms) : 0;
        const images = typeof payload === 'object' && payload ? payload.images : null;
        const citations = typeof payload === 'object' && payload ? payload.citations : null;

        if (stat) stat.textContent = ms ? formatDuration(ms) : '';
        if (copy) copy.hidden = !text && !(images && images.length);

        if (error || (!text && !(images && images.length))) {
            body.replaceChildren(createErrorState(error || (typeof payload === 'object' ? payload.error_text : '')));
            return;
        }

        body.dataset.rawText = text;
        renderMarkdown(body, text);
        renderMedia(body, images);
        renderCitations(body, citations);
        renderWebPreview(body, text);
        renderAgentSteps(body, typeof payload === 'object' && payload ? payload.steps : null);
    };

    // Render an agent's tool-use trace as a collapsible accordion.
    const renderAgentSteps = (body, steps) => {
        const list = Array.isArray(steps) ? steps.filter((s) => s && typeof s.tool === 'string') : [];
        if (!list.length) return;
        const details = document.createElement('details');
        details.className = 'agent-trace';
        const summary = document.createElement('summary');
        summary.textContent = `Agent steps (${list.length})`;
        const items = document.createElement('ol');
        items.className = 'agent-trace-list';
        list.forEach((s) => {
            const li = document.createElement('li');
            li.classList.add('agent-trace-step', s.ok ? 'is-ok' : 'is-fail');
            const tool = document.createElement('strong');
            tool.textContent = s.tool;
            const label = document.createElement('span');
            label.textContent = s.ok ? 'ok' : 'failed';
            li.append(tool, label);
            items.appendChild(li);
        });
        details.append(summary, items);
        body.appendChild(details);
    };

    const setPanelIdentity = (panel, model) => {
        if (!model || !panel) return;
        const mark = panel.querySelector('.anonymous-mark');
        const name = panel.querySelector('.model-identity-text strong');
        const sub = panel.querySelector('.model-identity-text span');
        const initials = String(model.name || '?')
            .split(/[\s/_-]+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part[0].toUpperCase())
            .join('');
        if (mark) mark.textContent = initials || '?';
        if (name) name.textContent = model.name || 'Unknown model';
        if (sub) sub.textContent = [model.organization || model.org, model.license].filter(Boolean).join(' · ') || 'Identity revealed';
    };

    const renderTurn = (turnNumber, prompt) => {
        const turn = document.createElement('section');
        turn.className = 'battle-turn';
        turn.dataset.turn = String(turnNumber);

        const promptCard = document.createElement('div');
        promptCard.className = 'turn-prompt';
        const promptHeader = document.createElement('div');
        promptHeader.className = 'turn-prompt-header';
        const promptTitle = document.createElement('strong');
        promptTitle.textContent = 'You';
        const promptMeta = document.createElement('span');
        promptMeta.textContent = turnNumber === 1 ? 'First message' : `Turn ${turnNumber}`;
        promptHeader.append(promptTitle, promptMeta);
        const promptText = document.createElement('p');
        promptText.textContent = prompt;
        promptCard.append(promptHeader, promptText);

        const grid = document.createElement('div');
        grid.className = 'response-grid';
        const panelA = createPanel('a', turnNumber);
        const panelB = createPanel('b', turnNumber);
        grid.append(panelA, panelB);

        turn.append(promptCard, grid);
        els.battleTurns.appendChild(turn);
        turn.scrollIntoView({ behavior: 'smooth', block: 'start' });
        return { panelA, panelB };
    };

    /* Battle state --------------------------------------------------------- */
    const CATEGORY_LABELS = {
        overall: 'Overall', coding: 'Coding', math: 'Math', reasoning: 'Reasoning',
        knowledge: 'Knowledge', creative: 'Creative writing', hard: 'Hard prompts',
        long_context: 'Long context', multilingual: 'Multilingual'
    };

    const categoryLabel = (key) => CATEGORY_LABELS[key] || 'Overall';

    const startTimer = () => {
        state.elapsed = 0;
        window.clearInterval(state.timer);
        state.timer = window.setInterval(() => {
            state.elapsed += 1000;
            if (els.battleStatusText) {
                const seconds = Math.round(state.elapsed / 1000);
                els.battleStatusText.textContent = seconds > 90
                    ? 'Still generating — complex prompts can take a while.'
                    : `Two models are thinking… ${formatDuration(state.elapsed)}`;
            }
        }, 1000);
    };

    const stopTimer = () => {
        window.clearInterval(state.timer);
        state.timer = null;
    };

    const setVoteEnabled = (enabled) => {
        if (!els.votePanel) return;
        els.votePanel.querySelectorAll('.vote-button').forEach((button) => {
            button.disabled = !enabled;
        });
    };

    const setBusy = (busy) => {
        state.busy = busy;
        if (els.sendBtn) els.sendBtn.disabled = busy || !els.promptInput.value.trim();
        if (els.followupSend) els.followupSend.disabled = busy || !els.followupInput.value.trim();
        if (els.promptInput) els.promptInput.readOnly = busy;
        if (els.followupInput) els.followupInput.readOnly = busy;
        if (busy) setVoteEnabled(false);
    };

    const showBattle = () => {
        if (els.battleLanding) els.battleLanding.hidden = true;
        if (els.battleWorkspace) els.battleWorkspace.hidden = false;
        if (els.battleStatus) {
            els.battleStatus.hidden = false;
            els.battleStatus.classList.remove('is-static');
            els.battleStatus.setAttribute('aria-live', 'polite');
        }
        // Thinking phase: only the turn cards + status are visible.
        if (els.followupSection) els.followupSection.hidden = true;
        if (els.votePanel) els.votePanel.hidden = true;
        if (els.voteResult) els.voteResult.hidden = true;
        // Collapse the hero + suggestions so the comparison cards sit above
        // the fold. The landing section is hidden entirely, but the class is
        // kept so that if the landing is ever shown again (e.g. after a new
        // battle) it starts collapsed only when a battle is active.
        if (els.battleLanding) els.battleLanding.classList.add('is-collapsed');
    };

    const showLanding = () => {
        if (els.battleLanding) els.battleLanding.hidden = false;
        if (els.battleWorkspace) els.battleWorkspace.hidden = true;
        if (els.battleStatus) {
            els.battleStatus.hidden = true;
            els.battleStatus.classList.remove('is-static');
        }
        if (els.followupSection) els.followupSection.hidden = true;
        if (els.votePanel) els.votePanel.hidden = true;
        if (els.voteResult) els.voteResult.hidden = true;
        // Restore the full hero + suggestions when returning to the landing.
        if (els.battleLanding) els.battleLanding.classList.remove('is-collapsed');
    };

    /* Attachments (vision / image-edit / video arenas) ---------------------- */

    const renderAttachments = () => {
        if (!els.attachmentList) return;
        els.attachmentList.replaceChildren();
        state.attachments.forEach((attachment) => {
            const item = document.createElement('li');
            item.className = 'attachment-item';
            const thumb = document.createElement('img');
            thumb.src = attachment.url;
            thumb.alt = 'Attached image';
            thumb.loading = 'lazy';
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'attachment-remove';
            remove.setAttribute('aria-label', 'Remove attached image');
            remove.textContent = '×';
            remove.addEventListener('click', () => {
                state.attachments = state.attachments.filter((entry) => entry.id !== attachment.id);
                renderAttachments();
            });
            item.append(thumb, remove);
            els.attachmentList.appendChild(item);
        });
    };

    const uploadFiles = async (files) => {
        const remaining = 4 - state.attachments.length;
        const picked = Array.from(files || []).slice(0, Math.max(remaining, 0));
        if (!picked.length) {
            showToast('Up to 4 images per turn.', 'error');
            return;
        }
        for (const file of picked) {
            if (!file.type.startsWith('image/')) {
                showToast(`${file.name || 'File'} is not an image.`, 'error');
                continue;
            }
            if (file.size > 8 * 1024 * 1024) {
                showToast(`${file.name || 'File'} is too large (8 MB max).`, 'error');
                continue;
            }
            const form = new FormData();
            form.append('image', file);
            try {
                const response = await fetch('api/upload.php', { method: 'POST', body: form });
                const data = await response.json();
                if (!response.ok || !data.ok) {
                    throw new Error((data && data.error) || `Upload failed (HTTP ${response.status}).`);
                }
                state.attachments.push(data.media);
                renderAttachments();
            } catch (error) {
                showToast(error.message || 'Upload failed.', 'error');
            }
        }
        if (els.attachmentInput) els.attachmentInput.value = '';
    };

    const resetBattle = () => {
        state.battleId = null;
        state.turns = 0;
        state.voted = false;
        stopTimer();
        if (els.battleTurns) els.battleTurns.replaceChildren();
        setMessage(els.formMessage, '');
        setMessage(els.voteMessage, '');
        if (els.votePanel) els.votePanel.hidden = true;
        setVoteEnabled(true);
        if (els.voteResult) els.voteResult.hidden = true;
        if (els.followupSection) els.followupSection.hidden = true;
        if (els.ratingResults) els.ratingResults.replaceChildren();
        if (els.resultShare) els.resultShare.hidden = true;
        if (els.resultShareLink) els.resultShareLink.href = '#';
        state.attachments = [];
        renderAttachments();
        if (els.categorySelect) {
            els.categorySelect.disabled = false;
            state.category = els.categorySelect.value;
        }
        if (els.followupInput) {
            els.followupInput.value = '';
            autoResize(els.followupInput, 140);
        }
        showLanding();
        setBusy(false);
        if (els.promptInput) {
            els.promptInput.focus();
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    };

    /* Offline practice mode ------------------------------------------------ */
    // Local demo voices, mirrored from includes/llm.php's llm_local_voices().
    // They let a visitor feel the arena flow with no server, no API keys, and
    // no leaderboard side-effects: replies are deterministic, and the battle
    // never returns a battle_id, so voting stays off.
    //
    // The reply is prompt-aware: it reads the actual prompt and produces text
    // that is about the prompt, not a fixed template. The old version returned
    // the same canned strings ("Here's a more conversational take...") for
    // every prompt, which is a placeholder, not a model.
    const MOCK_VOICES = [
        { name: 'Aurora', trait: 'clear and structured', open: 'Here is my take on this.' },
        { name: 'Nimbus', trait: 'concise and direct', open: 'Short answer first.' },
        { name: 'Ember', trait: 'creative and expansive', open: 'Let me explore this from a few angles.' },
        { name: 'Sage', trait: 'rigorous and detailed', open: 'To reason about this carefully:' },
        { name: 'Fable', trait: 'accessible and friendly', open: 'Let me break this down in plain terms.' },
        { name: 'Quill', trait: 'editorial and polished', open: 'Here is a considered response.' }
    ];

    const hashString = (str) => {
        let h = 0;
        for (let i = 0; i < str.length; i++) {
            h = ((h << 5) - h + str.charCodeAt(i)) | 0;
        }
        return Math.abs(h);
    };

    const mockReply = (prompt, turnNumber, panelIndex, seed) => {
        const voice = MOCK_VOICES[(seed + panelIndex) % MOCK_VOICES.length];
        const lower = prompt.toLowerCase();
        const wantsCode = /code|html|function|array|<div|css|api|script|json/.test(lower);
        const wantsList = /list|steps|plan|roadmap|todo|bullet|compare|options/.test(lower);
        const wantsMath = /solve|calcul|math|probability|percent|average|total|sum/.test(lower);
        const wantsExplain = /explain|why|what is|how does|what does|meaning/.test(lower);
        const wantsCreative = /story|poem|creative|imagine|write|describe|character|scene/.test(lower);

        // Deterministic per (prompt, panel) so the same prompt always gets the
        // same answer - which is what makes the arena fair.
        const pick = (options) => options[seed % options.length];

        const goal = wantsExplain
            ? 'The core question is what the user actually needs to know, so the first move is to separate the real question from the assumed one.'
            : 'The first thing to pin down is the goal, because the right answer depends on what "done" looks like.';
        const path = pick([
            'A default path that would work for a first version is to start with the smallest complete slice and add the rest only when the slice proves the direction.',
            'The simplest path is to answer the question directly, then note the one assumption that would change the answer if it were wrong.',
            'A pragmatic path is to give the user the decision they need now, with the trade-offs stated so they can choose a different direction.',
        ]);
        const risk = pick([
            'The riskiest assumption is that the user wants a general answer rather than a specific one; a cheap test is to ask a clarifying question before committing.',
            'The riskiest assumption is that the context is complete; if it is not, the answer will be confidently wrong, so state the boundary explicitly.',
            'The riskiest assumption is that the user can act on the answer; if they cannot, the useful move is to make the next step concrete.',
        ]);

        let body = goal + ' ' + path + ' ' + risk;
        if (wantsCode) {
            body += ' For code, the equivalent is to sketch the smallest runnable version, then add the failure cases only after the happy path works.';
        }
        if (wantsList) {
            body += ' If a list is what is needed, keep it to the items that change the decision and drop the rest.';
        }
        if (wantsMath) {
            body += ' If there is a number in it, check the units and the sign before you trust the result.';
        }
        if (wantsCreative) {
            body += ' If it is creative, lead with a concrete image instead of an abstract thesis.';
        }

        return [
            `**${voice.name}** — ${voice.trait}.`,
            '',
            voice.open,
            '',
            body,
            '',
            '_Practice demo — generated locally, not recorded._'
        ].join('\n');
    };

    const PRACTICE_KEY = 'arena-practice';

    const setPracticeMode = (on) => {
        state.mockMode = Boolean(on);
        try { localStorage.setItem(PRACTICE_KEY, state.mockMode ? '1' : '0'); } catch (_) { /* ignore */ }
        if (els.practiceToggle) {
            els.practiceToggle.setAttribute('aria-pressed', state.mockMode ? 'true' : 'false');
            els.practiceToggle.classList.toggle('is-active', state.mockMode);
        }
        if (els.practiceHint) els.practiceHint.hidden = !state.mockMode;
        if (els.practiceBadge) els.practiceBadge.hidden = !state.mockMode;
        showToast(state.mockMode ? 'Practice mode on — local demos, votes off.' : 'Practice mode off', state.mockMode ? 'success' : '');
    };

    /* Requests ------------------------------------------------------------- */
    const runTurn = async (prompt, { followup }) => {
        if (state.busy) return;
        const trimmed = prompt.trim();
        if (!trimmed) {
            setMessage(followup ? els.voteMessage : els.formMessage, 'Write a message before sending.');
            return;
        }
        const maxChars = (els.promptInput && els.promptInput.maxLength > 0) ? els.promptInput.maxLength : 4000;
        if (trimmed.length > maxChars) {
            setMessage(followup ? els.voteMessage : els.formMessage, `Messages are limited to ${maxChars} characters.`);
            return;
        }

        setMessage(followup ? els.voteMessage : els.formMessage, '');
        setBusy(true);
        showBattle();

        if (!followup) {
            state.turns = 0;
            state.voted = false;
            state.category = els.categorySelect ? els.categorySelect.value : 'overall';
            if (els.categorySelect) els.categorySelect.disabled = true;
            if (els.battleTurns) els.battleTurns.replaceChildren();
            if (els.voteResult) els.voteResult.hidden = true;
            if (els.votePanel) els.votePanel.hidden = true;
            // The previous battle's feedback belongs to that battle, not this one.
            if (window.arenaFeedback && typeof window.arenaFeedback.reset === 'function') {
                window.arenaFeedback.reset();
            }
            setVoteEnabled(true);
            if (els.ratingResults) els.ratingResults.replaceChildren();
            if (els.battleCategory) els.battleCategory.textContent = categoryLabel(state.category);
            if (els.battleTitle) els.battleTitle.textContent = trimmed.length > 60 ? `${trimmed.slice(0, 60)}…` : trimmed;
        }

        state.turns += 1;
        const turnNumber = state.turns;
        const { panelA, panelB } = renderTurn(turnNumber, trimmed);
        if (els.turnCount) els.turnCount.textContent = turnNumber === 1 ? 'Turn 1' : `Turn ${turnNumber}`;
        if (els.battleStatusText) els.battleStatusText.textContent = `Two models are thinking…`;
        startTimer();

        const payload = { prompt: trimmed, arena: state.arena };
        if (state.attachments.length) {
            payload.media_ids = state.attachments.map((attachment) => attachment.id);
        }
        if (followup) {
            if (state.battleId) payload.battle_id = state.battleId;
        } else {
            payload.category = state.category;
            // Composer style controls (temperature + style prompt). Only sent on
            // the opening turn: a follow-up continues a battle that already has
            // its style recorded against it.
            if (window.arenaStyle && typeof window.arenaStyle.payload === 'function') {
                Object.assign(payload, window.arenaStyle.payload());
            }
        }

        try {
            let data;
            if (state.mockMode) {
                const seed = hashString(trimmed + (followup ? `|t${state.turns}` : ''));
                data = {
                    turn: {
                        response_a: mockReply(trimmed, turnNumber, 0, seed),
                        response_b: mockReply(trimmed, turnNumber, 1, seed + 1),
                        ms_a: 1400 + (seed % 6) * 350,
                        ms_b: 1800 + ((seed >> 3) % 6) * 350
                    },
                    degraded: false,
                    practice: true
                };
            } else {
                data = await requestChat(payload, panelA, panelB);
            }
            stopTimer();
            if (els.battleStatus) els.battleStatus.hidden = true;
            // The server clamps and may resolve a stale preset slug, so adopt
            // what it actually ran with rather than what was asked for.
            if (!followup && window.arenaStyle && typeof window.arenaStyle.adopt === 'function') {
                window.arenaStyle.adopt(data.style);
            }

            const turnPayload = data.turn || {};
            const citations = data.citations || turnPayload.citations || [];
            fillPanel(panelA, 'a', { text: turnPayload.response_a, error: turnPayload.error_a, ms: turnPayload.ms_a, images: turnPayload.images_a, citations, steps: turnPayload.steps_a });
            fillPanel(panelB, 'b', { text: turnPayload.response_b, error: turnPayload.error_b, ms: turnPayload.ms_b, images: turnPayload.images_b, citations, steps: turnPayload.steps_b });
            state.latencyA = Number(turnPayload.ms_a) || 0;
            state.latencyB = Number(turnPayload.ms_b) || 0;
            // Claimed uploads live on the battle now; drop the composer copies.
            state.attachments = [];
            renderAttachments();

            // A one-sided failure is not a comparison, and voting on one puts a
            // measurement error into the leaderboard. The decision itself lives in
            // app.js as ArenaShell.isTurnDegraded so it can be tested directly.
            const degraded = typeof shell.isTurnDegraded === 'function'
                ? shell.isTurnDegraded(data)
                : (data.degraded === true || !turnPayload.response_a || !turnPayload.response_b);

            if (data.practice) {
                state.battleId = null;
                if (els.votePanel) els.votePanel.hidden = true;
                if (els.battleStatus) {
                    els.battleStatus.hidden = false;
                    els.battleStatus.classList.add('is-static');
                }
                if (els.battleStatusText) els.battleStatusText.textContent = 'Practice mode — replies are local demos, nothing is recorded.';
                setMessage(followup ? els.voteMessage : els.formMessage, 'Practice mode is on. Votes are off because these answers are local demos, not a real comparison.');
            } else if (data.battle_id) {
                state.battleId = data.battle_id;
                if (els.votePanel) els.votePanel.hidden = false;
                setVoteEnabled(!degraded);
                if (degraded) {
                    const notice = typeof shell.degradedNotice === 'function'
                        ? shell.degradedNotice(data)
                        : 'One side of this battle has no response. Voting is off for this turn.';
                    setMessage(followup ? els.voteMessage : els.formMessage, notice);
                }
            } else {
                setMessage(followup ? els.voteMessage : els.formMessage,
                    'This deployment did not return a battle id, so voting is unavailable. Update api/chat.php to the latest version.');
            }

            // Follow-up + vote are available once the reply is on screen.
            if (els.followupSection) els.followupSection.hidden = false;

            if (!followup && typeof shell.addHistory === 'function') {
                shell.addHistory({ id: state.battleId, prompt: trimmed, category: state.category });
            }

        } catch (error) {
            stopTimer();
            if (els.battleStatus) els.battleStatus.hidden = true;
            const message = error instanceof ApiError ? error.message : 'Something went wrong while starting the battle.';
            setMessage(followup ? els.voteMessage : els.formMessage, message);
            fillPanel(panelA, 'a', { error: message });
            fillPanel(panelB, 'b', { error: message });
            if (els.battleTurns.lastElementChild) {
                els.battleTurns.lastElementChild.remove();
                state.turns = Math.max(0, state.turns - 1);
            }
            if (!followup) {
                state.battleId = null;
                if (els.categorySelect) els.categorySelect.disabled = false;
                showLanding();
                if (els.promptInput) els.promptInput.focus();
            } else {
                if (els.followupSection) els.followupSection.hidden = false;
                if (els.votePanel && state.battleId) els.votePanel.hidden = false;
            }
        } finally {
            setBusy(false);
        }
    };

    /* Voting --------------------------------------------------------------- */
    const renderRatingChips = (result) => {
        if (!els.ratingResults) return;
        els.ratingResults.replaceChildren();
        [['model_a', 'A'], ['model_b', 'B']].forEach(([key, label]) => {
            const model = result[key];
            if (!model) return;
            const chip = document.createElement('div');
            chip.className = 'rating-chip';
            const name = document.createElement('span');
            name.textContent = model.name || `Model ${label}`;
            const rating = document.createElement('strong');
            const value = Number(model.rating ?? model.elo_rating);
            rating.textContent = Number.isFinite(value) ? value.toFixed(1) : '—';
            chip.append(name, rating);
            const delta = Number(model.delta ?? model.elo_change ?? model.elo_diff);
            if (Number.isFinite(delta)) {
                const change = document.createElement('em');
                change.textContent = `${delta > 0 ? '+' : ''}${delta.toFixed(1)}`;
                chip.appendChild(change);
            }
            els.ratingResults.appendChild(chip);
        });
    };

    const applyVoteOutcome = (winner, result) => {
        const panels = els.battleTurns.querySelectorAll('.response-panel');
        panels.forEach((panel) => {
            const side = panel.dataset.side;
            const model = side === 'a' ? result.model_a : result.model_b;
            setPanelIdentity(panel, model);
            if (winner === 'a' || winner === 'b') {
                panel.classList.toggle('is-selected', side === winner);
                panel.classList.toggle('is-muted', side !== winner);
            } else {
                panel.classList.toggle('is-muted', winner === 'both_bad');
            }
        });
    };

    /* Reveal facts: a small strip that makes the trade-offs legible the moment
     * identities are public - how fast each model was and its rating move. */
    const renderRevealFacts = (result) => {
        if (!els.voteResult) return;
        let factsEl = els.voteResult.querySelector('.reveal-facts');
        if (!factsEl) {
            factsEl = document.createElement('div');
            factsEl.className = 'reveal-facts';
            els.voteResult.insertBefore(factsEl, els.ratingResults || null);
        }
        factsEl.replaceChildren();
        [['model_a', 'a'], ['model_b', 'b']].forEach(([key, side]) => {
            const model = result[key];
            if (!model) return;
            const fact = document.createElement('span');
            fact.className = 'fact';
            const label = document.createElement('em');
            label.textContent = `Side ${side.toUpperCase()}`;
            const detail = document.createElement('span');
            const rating = Number(model.rating ?? model.elo_rating);
            const delta = Number(model.delta ?? model.elo_change ?? model.elo_diff);
            const ms = side === 'a' ? state.latencyA : state.latencyB;
            const parts = [];
            if (Number.isFinite(rating)) parts.push(`${rating.toFixed(1)} Elo`);
            if (Number.isFinite(delta)) parts.push((delta > 0 ? '+' : '') + delta.toFixed(1));
            if (ms > 0) parts.push(formatDuration(ms));
            detail.textContent = parts.join(' · ') || '—';
            fact.append(label, detail);
            factsEl.appendChild(fact);
        });
    };

    const castVote = async (winner) => {
        if (state.busy || state.voted) return;
        if (!state.battleId) {
            setMessage(els.voteMessage, 'Voting needs a battle id. Reload the page and start a new battle.');
            return;
        }
        setBusy(true);
        setMessage(els.voteMessage, '');
        setVoteEnabled(false);

        try {
            const result = await api('api/vote.php', { battle_id: state.battleId, winner });
            state.voted = true;
            if (window.ArenaRewards && typeof window.ArenaRewards.report === 'function') {
                window.ArenaRewards.report('vote');
            }
            if (typeof shell.markHistoryVoted === 'function') shell.markHistoryVoted(state.battleId);
            if (typeof shell.addHistory === 'function' && els.battleTitle) {
                shell.addHistory({ id: state.battleId, prompt: els.battleTitle.textContent.replace(/…$/, ''), category: state.category, voted: true });
            }

            applyVoteOutcome(result.winner || winner, result);
            renderRatingChips(result);
            renderRevealFacts(result);

            const summaries = {
                a: 'Response A was the better answer.',
                b: 'Response B was the better answer.',
                tie: 'You judged the two responses equally good.',
                both_bad: 'You flagged both responses as unusable. They were excluded from the ratings.'
            };
            if (els.resultSummary) els.resultSummary.textContent = summaries[result.winner || winner] || (result.message || 'Vote recorded.');
            if (els.battleStatus) els.battleStatus.hidden = true;
            if (els.votePanel) els.votePanel.hidden = true;
            if (els.voteResult) els.voteResult.hidden = false;
            if (els.followupSection) els.followupSection.hidden = true;
            // A voted battle has a permanent read-only URL. Reveal it now that
            // the identities are public for this battle.
            if (els.resultShare && els.resultShareLink && state.battleId) {
                const shareUrl = `battle.php?id=${encodeURIComponent(state.battleId)}`;
                els.resultShareLink.href = shareUrl;
                els.resultShare.hidden = false;
            }
            // Ask why, now that there is a decision to explain. The reason set
            // comes from the server, which derives it from the recorded vote.
            if (window.arenaFeedback && typeof window.arenaFeedback.openFor === 'function') {
                window.arenaFeedback.openFor(state.battleId, result.winner || winner);
            }
            els.voteResult.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        } catch (error) {
            const message = error instanceof ApiError ? error.message : 'The vote could not be recorded.';
            setMessage(els.voteMessage, message);
            setVoteEnabled(true);
            if (els.votePanel && state.battleId) els.votePanel.hidden = false;
            if (els.followupSection && !state.voted) els.followupSection.hidden = false;
        } finally {
            setBusy(false);
        }
    };

    /* Wiring --------------------------------------------------------------- */
    const init = () => {
        cacheElements();
        if (!els.promptForm) return;

        state.category = els.categorySelect ? els.categorySelect.value : 'overall';
        if (els.categorySelect) {
            els.categorySelect.addEventListener('change', () => {
                state.category = els.categorySelect.value;
                if (els.battleCategory && state.turns === 0) {
                    els.battleCategory.textContent = categoryLabel(state.category);
                }
            });
        }

        const syncSendState = () => {
            const length = els.promptInput.value.length;
            // The cap comes from the server-rendered maxlength, which is the
            // same prompt_limit_for_arena() value api/chat.php enforces.
            const max = els.promptInput.maxLength > 0 ? els.promptInput.maxLength : 8000;
            if (els.charCount) els.charCount.textContent = `${length} / ${max}`;
            if (!state.busy) els.sendBtn.disabled = els.promptInput.value.trim().length === 0;
            autoResize(els.promptInput, 300);
        };

        els.promptInput.addEventListener('input', syncSendState);
        els.promptInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                els.promptForm.requestSubmit();
            }
        });
        syncSendState();

        els.promptForm.addEventListener('submit', (event) => {
            event.preventDefault();
            runTurn(els.promptInput.value, { followup: false });
        });

        if (els.practiceToggle) {
            els.practiceToggle.addEventListener('click', () => setPracticeMode(!state.mockMode));
        }

        document.querySelectorAll('.suggestion-card').forEach((card) => {
            card.addEventListener('click', () => {
                els.promptInput.value = card.dataset.prompt || '';
                els.promptInput.dispatchEvent(new Event('input', { bubbles: true }));
                els.promptInput.focus();
            });
        });

        // One main page: arena chips swap the composer in place. Keep this
        // module's state and the landing view in sync after a switch.
        document.addEventListener('arena:switch', () => {
            const main = document.getElementById('main-content');
            if (main && main.dataset.arena) state.arena = main.dataset.arena;
            const allowsUpload = ['vision', 'image-edit', 'video'].includes(state.arena);
            if (els.attachmentBar) els.attachmentBar.hidden = !allowsUpload;
            if (els.voteTitle) {
                els.voteTitle.textContent = (state.arena === 'image' || state.arena === 'image-edit' || state.arena === 'video')
                    ? 'Which image is better?' : 'Which response was better?';
            }
            resetBattle();
            // resetBattle re-enables the category select; re-apply the lock for
            // arenas that pin their category (code/webdev/copilot/document).
            const switchedCopy = window.__ARENA_COPIES && window.__ARENA_COPIES[state.arena];
            if (els.categorySelect && switchedCopy) els.categorySelect.disabled = !!switchedCopy.category_locked;
        });

        // Arena identity comes from the page itself (data-arena on main), so
        // every arena page reuses this one script unchanged.
        const main = document.getElementById('main-content');
        state.arena = (main && main.dataset.arena) || 'text';
        const allowsUpload = ['vision', 'image-edit', 'video'].includes(state.arena);
        if (els.attachmentBar) els.attachmentBar.hidden = !allowsUpload;
        if (els.attachmentInput) {
            els.attachmentInput.addEventListener('change', (event) => {
                uploadFiles(event.target.files);
            });
        }
        // Image arenas judge pictures, not prose.
        if (els.voteTitle && (state.arena === 'image' || state.arena === 'image-edit' || state.arena === 'video')) {
            els.voteTitle.textContent = 'Which image is better?';
        }

        const followupSync = () => {
            if (!state.busy) els.followupSend.disabled = els.followupInput.value.trim().length === 0;
            autoResize(els.followupInput, 140);
        };
        els.followupInput.addEventListener('input', followupSync);
        els.followupInput.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                els.followupForm.requestSubmit();
            }
        });
        els.followupForm.addEventListener('submit', (event) => {
            event.preventDefault();
            const value = els.followupInput.value;
            els.followupInput.value = '';
            followupSync();
            runTurn(value, { followup: true });
        });
        followupSync();

        els.newBattleBtn.addEventListener('click', resetBattle);
        els.resultNewBattle.addEventListener('click', resetBattle);

        if (els.resultShareCopy) {
            els.resultShareCopy.addEventListener('click', () => {
                const href = (els.resultShareLink && els.resultShareLink.href) || '';
                if (!href || href.endsWith('#') || !state.battleId) return;
                const fallbackCopy = () => {
                    const area = document.createElement('textarea');
                    area.value = href;
                    area.setAttribute('readonly', '');
                    area.style.position = 'fixed';
                    area.style.opacity = '0';
                    document.body.appendChild(area);
                    area.select();
                    let ok = false;
                    try { ok = document.execCommand('copy'); } catch (_) { ok = false; }
                    area.remove();
                    showToast(ok ? 'Share link copied' : 'Copy failed — copy the link manually', ok ? '' : 'error');
                };
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(href).then(
                        () => showToast('Share link copied'),
                        fallbackCopy
                    );
                } else {
                    fallbackCopy();
                }
            });
        }

        els.votePanel.addEventListener('click', (event) => {
            const button = event.target.closest('.vote-button');
            if (!button || button.disabled) return;
            castVote(button.dataset.vote);
        });

        // Keyboard shortcuts
        document.addEventListener('keydown', (event) => {
            // Don't trigger shortcuts when typing in text inputs
            if (event.target.tagName === 'INPUT' || event.target.tagName === 'TEXTAREA' || event.target.tagName === 'SELECT') {
                return;
            }
            if (event.defaultPrevented) return;

            // Voting shortcuts (only when vote panel is visible and not disabled)
            if (els.votePanel && !els.votePanel.hidden && !state.busy && !state.voted) {
                switch (event.key) {
                    case '1':
                        castVote('a');
                        event.preventDefault();
                        break;
                    case '2':
                        castVote('tie');
                        event.preventDefault();
                        break;
                    case '3':
                        castVote('b');
                        event.preventDefault();
                        break;
                    case '4':
                        castVote('both_bad');
                        event.preventDefault();
                        break;
                }
            }

            // New battle shortcut (N)
            if (event.key === 'n' || event.key === 'N') {
                if (state.battleId && !state.busy) {
                    resetBattle();
                    event.preventDefault();
                }
            }

            // Follow-up shortcut (F)
            if ((event.key === 'f' || event.key === 'F') && els.followupInput && !els.followupSection.hidden) {
                els.followupInput.focus();
                event.preventDefault();
            }
        });

        if (typeof shell.onNewBattle === 'function') shell.onNewBattle(resetBattle);

        if (window.location.hash === '#new') {
            history.replaceState(null, '', window.location.pathname + window.location.search);
            els.promptInput.focus();
        }

        // If the page was restored from history with an active battle, start
        // collapsed so the comparison cards are above the fold. The landing
        // section is hidden in that case anyway, but the class keeps the
        // transition consistent if it is ever shown again.
        if (els.battleLanding && els.battleLanding.classList.contains('is-collapsed')) {
            // Already collapsed (e.g. restored from a previous session).
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

/* Live meta-arena feed ------------------------------------------------ */
(() => {
    'use strict';
    const feed = document.getElementById('meta-arena-feed');
    if (!feed) return;

    const arenaLabel = (slug) => {
        const labels = {
            text: 'Text', code: 'Code', webdev: 'WebDev', copilot: 'Copilot',
            vision: 'Vision', search: 'Search', document: 'Document', image: 'Image',
            'image-edit': 'Image Edit', video: 'Video', agents: 'Agents'
        };
        return labels[slug] || (slug || 'Text');
    };

    const timeAgo = (ts) => {
        const then = new Date(ts).getTime();
        if (!Number.isFinite(then)) return '';
        const s = Math.max(0, Math.round((Date.now() - then) / 1000));
        if (s < 60) return 'just now';
        const m = Math.round(s / 60);
        if (m < 60) return `${m}m ago`;
        const h = Math.round(m / 60);
        if (h < 24) return `${h}h ago`;
        return `${Math.round(h / 24)}d ago`;
    };

    const render = (items) => {
        feed.replaceChildren();
        if (!items.length) {
            const empty = document.createElement('p');
            empty.className = 'meta-arena-empty';
            empty.textContent = 'No battles yet — start the first one above.';
            feed.appendChild(empty);
            return;
        }
        items.forEach((item) => {
            const row = document.createElement('a');
            row.className = 'meta-arena-item';
            row.href = `battle.php?id=${item.battle_id}`;
            const arena = document.createElement('span');
            arena.className = 'meta-arena-arena';
            arena.textContent = arenaLabel(item.arena);
            const prompt = document.createElement('span');
            prompt.className = 'meta-arena-prompt';
            prompt.textContent = item.prompt || 'Battle';
            const models = document.createElement('span');
            models.className = 'meta-arena-models';
            const modelName = (model) => (typeof model === 'string' ? model : (model && model.name) || 'Anonymous');
            models.textContent = `${modelName(item.model_a)} vs ${modelName(item.model_b)}`;
            const status = document.createElement('span');
            status.classList.add('meta-arena-status', item.voted ? 'is-voted' : 'is-open');
            status.textContent = item.voted ? 'decided' : 'open';
            const time = document.createElement('span');
            time.className = 'meta-arena-time';
            time.textContent = timeAgo(item.ts);
            row.append(arena, prompt, models, status, time);
            feed.appendChild(row);
        });
    };

    let inFlight = false;
    const load = async () => {
        if (inFlight) return;
        inFlight = true;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        const timer = window.setTimeout(() => {
            if (controller) controller.abort();
        }, 8000);
        try {
            const res = await fetch('api/activity.php?limit=12', {
                headers: { Accept: 'application/json' },
                signal: controller ? controller.signal : undefined
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            const data = await res.json();
            render(Array.isArray(data && data.items) ? data.items : []);
        } catch (_) {
            feed.replaceChildren();
            const empty = document.createElement('p');
            empty.className = 'meta-arena-empty';
            empty.textContent = 'Live feed is unavailable right now. Start a battle to add the first entry.';
            feed.appendChild(empty);
        } finally {
            window.clearTimeout(timer);
            inFlight = false;
        }
    };

    load();
    // Light polling keeps the feed fresh without SSE complexity on shared hosting.
    window.setInterval(load, 45000);
})();

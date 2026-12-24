/* Shared safe response rendering for Arena conversation pages. */
(() => {
    'use strict';

    class ApiError extends Error {
        constructor(message, status) {
            super(message);
            this.name = 'ApiError';
            this.status = status;
        }
    }

    const apiFetch = async (path, payload, options = {}) => {
        let response;
        try {
            response = await fetch(path, {
                method: options.method || 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: options.method === 'GET' ? undefined : JSON.stringify(payload || {})
            });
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

    // Streaming chat request. Sends `stream:true` and parses SSE token events,
    // invoking onToken(side, text) as they arrive, then resolves with the final
    // "done" payload. Falls back to plain JSON when the server does not stream.
    const apiFetchStream = async (path, payload, onToken) => {
        let response;
        try {
            response = await fetch(path, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'text/event-stream' },
                body: JSON.stringify({ ...(payload || {}), stream: true })
            });
        } catch (_) {
            throw new ApiError('Could not reach the server. Check your connection and try again.', 0);
        }

        const type = (response.headers.get('content-type') || '').toLowerCase();
        if (!response.ok || !type.includes('text/event-stream')) {
            const text = await response.text();
            let data = null;
            if (text) {
                try { data = JSON.parse(text); } catch (_) { data = null; }
            }
            if (!response.ok || !data) {
                throw new ApiError((data && data.error) || `Request failed (HTTP ${response.status}).`, response.status);
            }
            return data;
        }

        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        let donePayload = null;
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
            if (event === 'token') {
                if (typeof onToken === 'function') onToken(parsed.side, parsed.text || '');
            } else if (event === 'done') {
                donePayload = parsed;
            }
        };

        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, { stream: true });
            let idx;
            while ((idx = buffer.indexOf('\n\n')) !== -1) {
                processEvent(buffer.slice(0, idx));
                buffer = buffer.slice(idx + 2);
            }
        }
        if (!donePayload) {
            throw new ApiError('Stream ended without a completion event.', 502);
        }
        return donePayload;
    };

    const svgIcon = (name) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    const toast = (message, variant) => {
        if (window.ArenaShell && typeof window.ArenaShell.showToast === 'function') {
            window.ArenaShell.showToast(message, variant);
        }
    };

    const formatDuration = (ms) => {
        const seconds = Math.max(0, Math.round(Number(ms || 0) / 1000));
        if (seconds < 60) return `${seconds}s`;
        return `${Math.floor(seconds / 60)}m ${String(seconds % 60).padStart(2, '0')}s`;
    };

    const autoResize = (textarea, max = 180) => {
        if (!textarea) return;
        textarea.style.height = 'auto';
        textarea.style.height = `${Math.min(textarea.scrollHeight, max)}px`;
    };

    const SAFE_PROTOCOL = /^(https?:|mailto:)/i;
    const BLOCK_START = /^(```|\s*```|#{1,6}\s|>\s?|\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$|([-*+]|\d+[.)])\s|\s*(---+|___+|\*\*\*+)\s*$)/;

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

    const isDelimiterRow = (line) => /^\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(line);
    const splitRow = (line) => {
        const trimmed = line.trim().replace(/^\||\|$/g, '');
        return trimmed.split('|').map((cell) => cell.trim());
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

            if (/^\s*```/.test(line)) {
                const langMatch = line.match(/^`{3,}([a-zA-Z0-9_+.-]*)/);
                const lang = (langMatch && langMatch[1]) || '';
                const code = [];
                index += 1;
                while (index < lines.length && !/^\s*```\s*$/.test(lines[index])) {
                    code.push(lines[index]);
                    index += 1;
                }
                index += 1;
                renderCodeBlock(root, code, lang);
                continue;
            }

            const heading = line.match(/^(#{1,6})\s+(.*)$/);
            if (heading) {
                const title = document.createElement(`h${Math.min(heading[1].length + 1, 6)}`);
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
                    appendInline(quote, `${lines[index].replace(/^>\s?/, '')}\n`);
                    index += 1;
                }
                root.appendChild(quote);
                continue;
            }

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
                        appendInline(li, `\n${lines[index].trim()}`);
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

    const createErrorState = (message) => {
        const wrap = document.createElement('div');
        wrap.className = 'response-error';
        wrap.appendChild(svgIcon('alert'));
        const strong = document.createElement('strong');
        strong.textContent = 'No response';
        const p = document.createElement('p');
        p.textContent = message || 'This model did not return an answer.';
        wrap.append(strong, p);
        return wrap;
    };

    const createSkeleton = () => {
        const wrap = document.createElement('div');
        wrap.className = 'loading-block';
        for (let i = 0; i < 6; i += 1) {
            const line = document.createElement('div');
            line.className = 'loading-line';
            wrap.appendChild(line);
        }
        return wrap;
    };

    const createResponsePanel = ({ side = 'a', title = null, subtitle = null, copyLabel = null } = {}) => {
        const panel = document.createElement('article');
        panel.className = 'response-panel';
        panel.dataset.side = side;

        const header = document.createElement('header');
        header.className = 'response-panel-header';
        const identity = document.createElement('div');
        identity.className = 'model-identity';
        const mark = document.createElement('span');
        mark.className = 'anonymous-mark';
        mark.textContent = side.length === 1 ? side.toUpperCase() : '•';
        const text = document.createElement('div');
        text.className = 'model-identity-text';
        const name = document.createElement('strong');
        name.textContent = title || (side.length === 1 ? `Model ${side.toUpperCase()}` : 'Response');
        const sub = document.createElement('span');
        sub.textContent = subtitle || '';
        text.append(name, sub);
        identity.append(mark, text);

        const actions = document.createElement('div');
        actions.className = 'panel-actions';
        const stat = document.createElement('span');
        stat.className = 'panel-stat';
        stat.textContent = '…';
        const speak = document.createElement('button');
        speak.type = 'button';
        speak.className = 'copy-button panel-action speak-button';
        speak.hidden = true;
        speak.setAttribute('aria-label', 'Read response aloud');
        speak.appendChild(svgIcon('volume'));
        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'copy-button panel-action';
        copy.hidden = true;
        copy.setAttribute('aria-label', copyLabel || 'Copy response');
        copy.appendChild(svgIcon('copy'));
        actions.append(stat, speak, copy);
        header.append(identity, actions);

        const body = document.createElement('div');
        body.className = 'response-body';
        body.setAttribute('aria-live', 'polite');
        body.appendChild(createSkeleton());
        panel.append(header, body);

        copy.addEventListener('click', () => {
            const textToCopy = body.dataset.rawText || body.innerText || '';
            if (!textToCopy) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(textToCopy).then(
                    () => {
                        copy.classList.add('is-copied');
                        copy.replaceChildren(svgIcon('check'));
                        toast('Response copied');
                        window.setTimeout(() => {
                            copy.classList.remove('is-copied');
                            copy.replaceChildren(svgIcon('copy'));
                        }, 1500);
                    },
                    () => toast('Copy failed — select the text manually', 'error')
                );
            } else {
                toast('Copy is unavailable in this browser', 'error');
            }
        });

        speak.addEventListener('click', () => {
            const speech = window.speechSynthesis;
            if (!speech || typeof window.SpeechSynthesisUtterance !== 'function') {
                toast('Read aloud is unavailable in this browser', 'error');
                return;
            }
            if (speak.classList.contains('is-speaking')) {
                speech.cancel();
                speak.classList.remove('is-speaking');
                return;
            }
            const textToSpeak = body.dataset.rawText || body.innerText || '';
            if (!textToSpeak.trim()) return;
            speech.cancel();
            const utterance = new window.SpeechSynthesisUtterance(textToSpeak.slice(0, 6000));
            utterance.onend = () => speak.classList.remove('is-speaking');
            utterance.onerror = () => speak.classList.remove('is-speaking');
            speak.classList.add('is-speaking');
            speech.speak(utterance);
        });

        return { panel, body, stat, copy, speak };
    };

    const SAFE_MEDIA_SRC = /^(https:\/\/|data:(image|video)\/[a-z+]+;base64,)/i;
    const isVideoSrc = (src) => /^data:video\//i.test(src) || /\.(mp4|webm|mov)(\?|#|$)/i.test(src);

    const renderMediaNodes = (body, images) => {
        const list = Array.isArray(images) ? images.filter((src) => typeof src === 'string' && SAFE_MEDIA_SRC.test(src)) : [];
        if (!list.length) return;
        const wrap = document.createElement('div');
        wrap.className = 'response-media';
        list.slice(0, 4).forEach((src, index) => {
            const figure = document.createElement('figure');
            figure.className = 'response-image';
            if (isVideoSrc(src)) {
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
    const renderCitationNodes = (body, citations) => {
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

    // Follow-up suggestion chips below an answer. Clicking a chip calls onPick
    // with the prompt text so the page can fill or send it.
    const renderFollowUps = (host, prompts, onPick) => {
        const list = (Array.isArray(prompts) ? prompts : [])
            .filter((p) => typeof p === 'string' && p.trim())
            .slice(0, 3);
        if (!host || !list.length) return null;
        const wrap = document.createElement('div');
        wrap.className = 'followup-chips';
        list.forEach((prompt) => {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'followup-chip';
            chip.textContent = prompt;
            chip.addEventListener('click', () => {
                if (typeof onPick === 'function') onPick(prompt);
            });
            wrap.appendChild(chip);
        });
        host.appendChild(wrap);
        return wrap;
    };

    // Render an agent's tool-use trace as a collapsible accordion. The steps
    // come straight from the battle payload (steps_a / steps_b), so this works
    // for any arena where the backend captures tool calls.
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
            li.className = 'agent-trace-step ' + (s.ok ? 'is-ok' : 'is-fail');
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

    const fillResponsePanel = ({ body, stat, copy, speak }, { text = '', error = '', ms = 0, images = [], citations = [], steps = [] } = {}) => {
        if (stat) stat.textContent = Number(ms) ? formatDuration(ms) : '';
        if (copy) copy.hidden = !text;
        if (speak) {
            const canSpeak = typeof window !== 'undefined' && 'speechSynthesis' in window
                && typeof window.SpeechSynthesisUtterance === 'function';
            speak.hidden = !text || !String(text).trim() || !canSpeak;
        }
        if (error || (!text && !(Array.isArray(images) && images.length))) {
            body.replaceChildren(createErrorState(error));
            return;
        }
        body.dataset.rawText = text;
        renderMarkdown(body, text);
        renderMediaNodes(body, images);
        renderCitationNodes(body, citations);
        renderAgentSteps(body, steps);
    };

    const setResponseIdentity = (panel, model, fallbackTitle = 'Response') => {
        if (!panel || !model) return;
        const mark = panel.querySelector('.anonymous-mark');
        const name = panel.querySelector('.model-identity-text strong');
        const sub = panel.querySelector('.model-identity-text span');
        const initials = String(model.name || '?')
            .split(/[\s/_-]+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part[0].toUpperCase())
            .join('');
        if (mark) mark.textContent = initials || '•';
        if (name) name.textContent = model.name || fallbackTitle;
        if (sub) {
            sub.textContent = [model.organization || model.org, model.license].filter(Boolean).join(' · ') || 'Identity revealed';
        }
    };

    window.ArenaResponse = {
        ApiError,
        apiFetch,
        apiFetchStream,
        svgIcon,
        toast,
        formatDuration,
        autoResize,
        renderMarkdown,
        renderFollowUps,
        createResponsePanel,
        fillResponsePanel,
        setResponseIdentity
    };
})();

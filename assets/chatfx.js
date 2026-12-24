/* chatfx.js — DOM-level modern-chat enhancements shared by every surface.
 *
 * Everything here is progressive enhancement: it observes the DOM the page
 * renderers already produce and adds the missing micro-interactions —
 * a scroll-to-bottom pill on window-scrolled chat pages, sandboxed Preview
 * buttons on HTML/SVG code blocks, a speak button + copy morph on battle
 * panels, and hover actions on workspace bubbles. No renderer is replaced.
 */
(() => {
    'use strict';

    const SVG_NS = 'http://www.w3.org/2000/svg';
    const icon = (name) => {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS(SVG_NS, 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    const toast = (message, variant) => {
        if (window.ArenaResponse && typeof window.ArenaResponse.toast === 'function') {
            window.ArenaResponse.toast(message, variant);
            return;
        }
        if (window.ArenaShell && typeof window.ArenaShell.showToast === 'function') {
            window.ArenaShell.showToast(message, variant);
        }
    };

    const copyText = (text, done) => {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(() => done(true), () => done(false));
        } else {
            done(false);
        }
    };

    // icons.svg has no speaker glyph; draw a minimal one inline.
    const volumeIcon = () => {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');
        ['M11 5 6 9H3v6h3l5 4V5z', 'M15.5 8.5a5 5 0 0 1 0 7', 'M18.5 5.5a9 9 0 0 1 0 13']
            .forEach((d) => {
                const p = document.createElementNS(SVG_NS, 'path');
                p.setAttribute('d', d);
                svg.appendChild(p);
            });
        return svg;
    };

    /* --- Scroll-to-bottom pill (window-scrolled pages) -------------------- */

    // Battle and direct chat scroll the window, not an inner container, so
    // the pill tracks window scroll and appears once the visitor is well
    // above the bottom. Workspace has its own in-timeline pill already.
    const attachWindowScrollPill = () => {
        const anchor = document.getElementById('battle-turns')
            || document.getElementById('direct-turns')
            || document.getElementById('compare-turns');
        if (!anchor) return;
        let pill = null;

        const ensurePill = () => {
            if (pill) return pill;
            pill = document.createElement('button');
            pill.type = 'button';
            pill.className = 'scroll-bottom-pill';
            pill.hidden = true;
            pill.setAttribute('aria-label', 'Scroll to bottom');
            const svg = document.createElementNS(SVG_NS, 'svg');
            svg.setAttribute('viewBox', '0 0 24 24');
            svg.setAttribute('fill', 'none');
            svg.setAttribute('stroke', 'currentColor');
            svg.setAttribute('stroke-width', '2');
            svg.setAttribute('stroke-linecap', 'round');
            svg.setAttribute('stroke-linejoin', 'round');
            const path = document.createElementNS(SVG_NS, 'path');
            path.setAttribute('d', 'M12 5v14m0 0l-6-6m6 6l6-6');
            svg.appendChild(path);
            const label = document.createElement('span');
            label.textContent = 'Latest';
            pill.append(svg, label);
            pill.addEventListener('click', () => {
                window.scrollTo({ top: document.documentElement.scrollHeight, behavior: 'smooth' });
            });
            document.body.appendChild(pill);
            return pill;
        };

        const update = () => {
            const el = ensurePill();
            const distance = document.documentElement.scrollHeight
                - window.scrollY - window.innerHeight;
            const hasChat = anchor.children.length > 0;
            el.hidden = !(hasChat && distance > 480);
        };

        let ticking = false;
        const onScroll = () => {
            if (ticking) return;
            ticking = true;
            window.requestAnimationFrame(() => { ticking = false; update(); });
        };
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll);
        // Turns stream in over time; re-check as children are added.
        new MutationObserver(onScroll).observe(anchor, { childList: true });
        update();
    };

    /* --- Code block preview ------------------------------------------------ */

    const PREVIEWABLE = /^(html|svg|xml)$/i;
    const previewableSource = (code, lang) => {
        const text = String(code || '');
        if (PREVIEWABLE.test(lang || '')) return text;
        const head = text.slice(0, 200).toLowerCase();
        return /<!doctype\s+html|<html[\s>]|<svg[\s>]/.test(head) ? text : null;
    };

    const enhanceCodeBlock = (block) => {
        if (block.dataset.fxDone) return;
        const body = block.querySelector('pre code');
        if (!body) return;
        const responseBody = block.closest('.response-body, .ws-msg-body');
        // Battle's webdev arena already renders a dedicated live preview.
        if (responseBody && responseBody.querySelector('.web-preview')) return;
        const source = previewableSource(body.textContent, (block.querySelector('.code-lang') || {}).textContent);
        if (source === null || !source.trim()) return;
        block.dataset.fxDone = '1';

        const header = block.querySelector('.code-block-header');
        if (!header) return;
        const copy = header.querySelector('.code-copy');

        let actions = header.querySelector('.code-actions');
        if (!actions) {
            actions = document.createElement('span');
            actions.className = 'code-actions';
            if (copy) actions.appendChild(copy);
            header.appendChild(actions);
        }

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'code-preview-btn';
        btn.textContent = 'Preview';
        btn.setAttribute('aria-expanded', 'false');

        let frame = null;
        btn.addEventListener('click', () => {
            if (!frame) {
                frame = document.createElement('iframe');
                frame.className = 'code-preview-frame';
                frame.setAttribute('sandbox', '');
                frame.setAttribute('loading', 'lazy');
                frame.setAttribute('title', 'Code preview');
                frame.srcdoc = source;
                frame.hidden = true;
                block.appendChild(frame);
            }
            const open = frame.hidden;
            frame.hidden = !open;
            btn.textContent = open ? 'Hide' : 'Preview';
            btn.setAttribute('aria-expanded', String(open));
        });

        actions.appendChild(btn);
        // Keep Copy last (right-most) for a stable muscle-memory position.
        if (copy && copy.parentNode === actions) actions.appendChild(copy);
    };

    const scanCodeBlocks = (root) => {
        (root.querySelectorAll ? root.querySelectorAll('.code-block') : [])
            .forEach(enhanceCodeBlock);
        if (root.classList && root.classList.contains('code-block')) enhanceCodeBlock(root);
    };

    /* --- Battle panel actions (copy morph + speak) ------------------------- */

    // script.js battle panels have a copy button that only toasts. Give it
    // the same icon morph response.js uses, plus a speak button. response.js
    // panels are skipped: they already ship both behaviours.
    const enhanceBattlePanel = (panel) => {
        if (panel.dataset.fxDone) return;
        const actions = panel.querySelector('.panel-actions');
        const body = panel.querySelector('.response-body');
        if (!actions || !body || panel.querySelector('.speak-button')) return;
        panel.dataset.fxDone = '1';

        const copy = actions.querySelector('.copy-button');
        if (copy) {
            copy.addEventListener('click', () => {
                window.setTimeout(() => {
                    copy.innerHTML = '';
                    copy.appendChild(icon('check'));
                    copy.classList.add('is-copied');
                    window.setTimeout(() => {
                        copy.classList.remove('is-copied');
                        copy.innerHTML = '';
                        copy.appendChild(icon('copy'));
                    }, 1500);
                }, 350);
            });
        }

        if (!('speechSynthesis' in window) || typeof window.SpeechSynthesisUtterance !== 'function') return;
        const speak = document.createElement('button');
        speak.type = 'button';
        speak.className = 'copy-button panel-action speak-button';
        speak.hidden = true;
        speak.setAttribute('aria-label', 'Read response aloud');
        speak.appendChild(volumeIcon());
        const syncSpeak = () => {
            const text = (body.dataset.rawText || body.innerText || '').trim();
            speak.hidden = !text;
        };
        speak.addEventListener('click', () => {
            const speech = window.speechSynthesis;
            if (speak.classList.contains('is-speaking')) {
                speech.cancel();
                speak.classList.remove('is-speaking');
                return;
            }
            const text = (body.dataset.rawText || body.innerText || '').slice(0, 6000);
            if (!text.trim()) return;
            speech.cancel();
            const utterance = new window.SpeechSynthesisUtterance(text);
            utterance.onend = utterance.onerror = () => speak.classList.remove('is-speaking');
            speak.classList.add('is-speaking');
            speech.speak(utterance);
        });
        new MutationObserver(syncSpeak).observe(body, { childList: true, characterData: true, subtree: true });
        syncSpeak();
        actions.appendChild(speak);
    };

    /* --- Workspace bubble actions ------------------------------------------- */

    // Workspace bubbles are rendered without per-message chrome. Append a
    // compact action row (copy + speak) once the body has content.
    const enhanceWorkspaceBubble = (holder) => {
        if (holder.dataset.fxDone) return;
        const head = holder.querySelector('.ws-msg-head');
        const body = holder.querySelector('.ws-msg-body');
        if (!head || !body) return;
        holder.dataset.fxDone = '1';

        const actions = document.createElement('div');
        actions.className = 'fx-msg-actions';

        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'fx-action';
        copy.setAttribute('aria-label', 'Copy response');
        copy.appendChild(icon('copy'));
        copy.addEventListener('click', () => {
            const text = body.dataset.rawText || body.innerText || '';
            copyText(text, (ok) => {
                if (!ok) { toast('Copy failed — select the text manually', 'error'); return; }
                copy.innerHTML = '';
                copy.appendChild(icon('check'));
                toast('Response copied');
                window.setTimeout(() => { copy.innerHTML = ''; copy.appendChild(icon('copy')); }, 1500);
            });
        });

        actions.appendChild(copy);
        if ('speechSynthesis' in window && typeof window.SpeechSynthesisUtterance === 'function') {
            const speak = document.createElement('button');
            speak.type = 'button';
            speak.className = 'fx-action speak-button';
            speak.setAttribute('aria-label', 'Read response aloud');
            speak.appendChild(volumeIcon());
            speak.addEventListener('click', () => {
                const speech = window.speechSynthesis;
                if (speak.classList.contains('is-speaking')) {
                    speech.cancel();
                    speak.classList.remove('is-speaking');
                    return;
                }
                const text = (body.dataset.rawText || body.innerText || '').slice(0, 6000);
                if (!text.trim()) return;
                speech.cancel();
                const utterance = new window.SpeechSynthesisUtterance(text);
                utterance.onend = utterance.onerror = () => speak.classList.remove('is-speaking');
                speak.classList.add('is-speaking');
                speech.speak(utterance);
            });
            actions.appendChild(speak);
        }
        head.appendChild(actions);
    };

    /* --- Wiring -------------------------------------------------------------- */

    const boot = () => {
        attachWindowScrollPill();

        const enhancePanel = (node) => {
            if (node.nodeType !== 1) return;
            if (node.matches && node.matches('.response-panel')) enhanceBattlePanel(node);
            if (node.matches && node.matches('.ws-assistant')) enhanceWorkspaceBubble(node);
            if (node.querySelectorAll) {
                node.querySelectorAll('.response-panel').forEach(enhanceBattlePanel);
                node.querySelectorAll('.ws-assistant').forEach(enhanceWorkspaceBubble);
            }
            scanCodeBlocks(node);
        };

        enhancePanel(document.body);
        new MutationObserver((mutations) => {
            for (const m of mutations) {
                m.addedNodes.forEach(enhancePanel);
            }
        }).observe(document.body, { childList: true, subtree: true });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.ArenaChatFX = { attachWindowScrollPill };
})();

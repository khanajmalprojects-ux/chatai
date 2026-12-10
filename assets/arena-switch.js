/* One-page skill switcher. The chip row + JSON copy payload live in
 * includes/battle-page.php (arena_skill_toolbar). Picking a chip swaps the
 * composer for that arena in place, then tells script.js (via an event) to
 * re-read the arena and reset the battle view. */
(() => {
    'use strict';

    const readCopies = () => {
        const el = document.getElementById('arena-copies');
        if (!el) return null;
        try {
            return JSON.parse(el.textContent);
        } catch (_) {
            return null;
        }
    };

    const SAFE = /^[a-z0-9-]+$/i;
    const UPLOAD_ARENAS = ['vision', 'image-edit', 'video'];
    const IMAGE_ARENAS = ['image', 'image-edit', 'video'];

    const svgUse = (name) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    const setActiveChip = (slug) => {
        document.querySelectorAll('.skill-chip').forEach((chip) => {
            const on = chip.dataset.arena === slug;
            chip.classList.toggle('is-active', on);
            chip.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    };

    const buildSuggestions = (list) => {
        const grid = document.querySelector('.suggestion-grid');
        if (!grid) return;
        grid.replaceChildren();
        (list || []).forEach((s) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'suggestion-card';
            btn.dataset.prompt = s.prompt || '';

            const iconWrap = document.createElement('span');
            iconWrap.className = 'suggestion-icon ' + (SAFE.test(s.tone || '') ? s.tone : '');
            iconWrap.appendChild(svgUse(SAFE.test(s.icon || '') ? s.icon : 'sparkles'));
            btn.appendChild(iconWrap);

            const word = document.createElement('span');
            const strong = document.createElement('strong');
            strong.textContent = s.title || '';
            const small = document.createElement('small');
            small.textContent = s.sub || '';
            word.appendChild(strong);
            word.appendChild(small);
            btn.appendChild(word);

            btn.appendChild(svgUse('arrow-up-right'));
            btn.lastChild.setAttribute('class', 'suggestion-arrow');

            btn.addEventListener('click', () => {
                const input = document.getElementById('prompt-input');
                if (!input) return;
                input.value = btn.dataset.prompt;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
            });
            grid.appendChild(btn);
        });
    };

    const applyArena = (slug) => {
        const copies = window.__ARENA_COPIES;
        const copy = copies && copies[slug];
        if (!copy) return;

        const main = document.getElementById('main-content');
        if (main) main.dataset.arena = slug;

        const title = document.getElementById('landing-title');
        if (title) title.textContent = copy.title || '';
        const lede = document.querySelector('.landing-copy');
        if (lede) lede.textContent = copy.lede || '';
        const kicker = document.getElementById('battle-kicker');
        if (kicker) kicker.textContent = copy.kicker || '';
        const foot = document.querySelector('.landing-footnote p');
        if (foot) foot.textContent = 'Your vote matters. ' + (copy.footnote || '');
        const ta = document.getElementById('prompt-input');
        if (ta) {
            ta.placeholder = copy.placeholder || '';
            ta.setAttribute('maxlength', String(copy.maxLen || 8000));
        }
        const count = document.getElementById('char-count');
        if (count) count.dataset.max = String(copy.maxLen || 8000);

        const select = document.getElementById('category-select');
        if (select) {
            select.disabled = !!copy.category_locked;
            select.replaceChildren();
            (copy.category_choices || []).forEach((c) => {
                const o = document.createElement('option');
                o.value = c.value;
                o.textContent = c.label || c.value;
                if (c.value === copy.category) o.selected = true;
                select.appendChild(o);
            });
        }

        const bar = document.getElementById('attachment-bar');
        if (bar) bar.hidden = !UPLOAD_ARENAS.includes(slug);
        const lab = document.querySelector('.attachment-button span');
        if (lab) lab.textContent = copy.attachment_label || '';
        const inp = document.getElementById('attachment-input');
        if (inp) inp.accept = copy.accept || '';

        buildSuggestions(copy.suggestions);
        setActiveChip(slug);

        const drop = document.getElementById('battle-workspace');
        if (drop) {
            const landing = document.getElementById('battle-landing');
            drop.hidden = true;
            if (landing) landing.hidden = false;
        }

        document.dispatchEvent(new CustomEvent('arena:switch', { detail: { slug } }));
    };

    const init = () => {
        const raw = readCopies();
        if (!raw) return;
        window.__ARENA_COPIES = raw;
        document.querySelectorAll('.skill-chip').forEach((chip) => {
            chip.addEventListener('click', () => applyArena(chip.dataset.arena));
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

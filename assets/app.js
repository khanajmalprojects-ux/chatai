/* Arena shell: theme, sidebar, battle history, command search. */
(() => {
    'use strict';

    const THEME_KEY = 'arena-theme';
    const HISTORY_KEY = 'arena-history';
    const HISTORY_LIMIT = 40;

    const listeners = { newBattle: [] };
    const currentPage = () => document.body?.dataset?.page || 'battle';
    const pagePromptId = (page) => ({
        battle: 'prompt-input',
        compare: 'compare-input',
        direct: 'direct-input'
    })[page] || 'prompt-input';

    const read = (key, fallback) => {
        try {
            const raw = localStorage.getItem(key);
            return raw === null ? fallback : raw;
        } catch (_) {
            return fallback;
        }
    };

    const write = (key, value) => {
        try {
            localStorage.setItem(key, value);
        } catch (_) {
            /* storage unavailable (private mode) - keep working in memory only */
        }
    };

    const getHistory = () => {
        try {
            const parsed = JSON.parse(read(HISTORY_KEY, '[]'));
            return Array.isArray(parsed) ? parsed : [];
        } catch (_) {
            return [];
        }
    };

    const setHistory = (items) => {
        const safe = Array.isArray(items) ? items.slice(0, HISTORY_LIMIT) : [];
        write(HISTORY_KEY, JSON.stringify(safe));
        renderHistory();
        return safe;
    };

    const addHistory = (entry) => {
        const item = {
            id: entry.id || null,
            page: entry.page || currentPage(),
            prompt: String(entry.prompt || '').trim().slice(0, 4000),
            category: entry.category || 'overall',
            voted: Boolean(entry.voted),
            at: Date.now()
        };
        if (!item.prompt) return item;
        const items = getHistory().filter((row) => row.prompt !== item.prompt || row.id !== item.id);
        items.unshift(item);
        return setHistory(items)[0] || item;
    };

    const markHistoryVoted = (id) => {
        const items = getHistory();
        const match = items.find((row) => (id && row.id === id) || (!id && items.length));
        if (!match) return;
        match.voted = true;
        setHistory(items);
    };

    const relativeTime = (timestamp) => {
        const seconds = Math.max(0, Math.round((Date.now() - Number(timestamp)) / 1000));
        if (seconds < 60) return 'just now';
        const minutes = Math.round(seconds / 60);
        if (minutes < 60) return `${minutes}m ago`;
        const hours = Math.round(minutes / 60);
        if (hours < 24) return `${hours}h ago`;
        const days = Math.round(hours / 24);
        if (days < 30) return `${days}d ago`;
        return new Date(Number(timestamp)).toLocaleDateString();
    };

    /* Theme ---------------------------------------------------------------- */
    const applyTheme = (theme) => {
        const dark = theme === 'dark';
        document.documentElement.dataset.theme = dark ? 'dark' : 'light';
        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) meta.setAttribute('content', dark ? '#11110f' : '#f7f7f5');
        document.querySelectorAll('[data-theme-toggle]').forEach((button) => {
            button.setAttribute('title', dark ? 'Switch to light mode' : 'Switch to dark mode');
        });
    };

    const currentTheme = () => document.documentElement.dataset.theme === 'dark' ? 'dark' : 'light';

    const toggleTheme = () => {
        const next = currentTheme() === 'dark' ? 'light' : 'dark';
        write(THEME_KEY, next);
        applyTheme(next);
    };

    document.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-theme-toggle]');
        if (toggle) {
            event.preventDefault();
            toggleTheme();
        }
    });

    /* Sidebar -------------------------------------------------------------- */
    const setSidebar = (open) => {
        document.body.classList.toggle('sidebar-open', open);
        const sidebar = document.getElementById('app-sidebar');
        if (sidebar) sidebar.setAttribute('aria-hidden', open ? 'false' : 'true');
    };

    /* Desktop collapse ----------------------------------------------------- */
    const setSidebarCollapsed = (collapsed) => {
        document.body.classList.toggle('sidebar-collapsed', collapsed);
        const toggle = document.querySelector('[data-sidebar-collapse]');
        if (toggle) {
            toggle.setAttribute('aria-label', collapsed ? 'Expand sidebar' : 'Collapse sidebar');
            toggle.setAttribute('aria-expanded', String(!collapsed));
        }
        // When collapsed, the labels are hidden; surface them as hover tooltips.
        document.querySelectorAll('.sidebar-link').forEach((link) => {
            const labelEl = link.querySelector('span:not(.sidebar-shortcut)');
            if (collapsed && labelEl && labelEl.textContent.trim()) {
                if (!link.hasAttribute('data-nav-label')) {
                    link.setAttribute('data-nav-label', labelEl.textContent.trim());
                }
                link.setAttribute('title', link.getAttribute('data-nav-label'));
            } else {
                link.removeAttribute('title');
            }
        });
        try {
            localStorage.setItem('arena-sidebar-collapsed', collapsed ? '1' : '0');
        } catch (_) { /* ignore */ }
    };

    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-sidebar-open]')) {
            event.preventDefault();
            setSidebar(true);
        } else if (event.target.closest('[data-sidebar-close]')) {
            event.preventDefault();
            setSidebar(false);
        }
    });

    // Bind the collapse toggle directly on the element so no ancestor handler
    // can swallow the click before it reaches the button.
    const collapseToggleEl = document.querySelector('[data-sidebar-collapse]');
    if (collapseToggleEl) {
        collapseToggleEl.addEventListener('click', (event) => {
            event.preventDefault();
            setSidebarCollapsed(!document.body.classList.contains('sidebar-collapsed'));
        });
    }

    // Restore the desktop collapse state on load (only meaningful on wide screens).
    try {
        if (localStorage.getItem('arena-sidebar-collapsed') === '1') {
            setSidebarCollapsed(true);
        }
    } catch (_) { /* ignore */ }

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && document.body.classList.contains('sidebar-open')) {
            setSidebar(false);
        }
    });

    /* History sidebar ------------------------------------------------------ */
    const historyList = document.getElementById('battle-history');

    const renderHistory = () => {
        if (!historyList) return;
        const items = getHistory();
        historyList.replaceChildren();
        if (!items.length) {
            const empty = document.createElement('p');
            empty.className = 'history-empty';
            empty.textContent = 'Your battles will appear here.';
            historyList.appendChild(empty);
            return;
        }
        items.slice(0, 12).forEach((item) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'history-item';
            button.title = item.prompt;

            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', 'assets/icons.svg#icon-edit');
            icon.appendChild(use);

            const label = document.createElement('span');
            label.textContent = item.prompt;

            button.append(icon, label);
            button.addEventListener('click', () => {
                restorePrompt(item.prompt, item.category, item.page || 'battle');
            });
            historyList.appendChild(button);
        });
    };

    const restorePrompt = (prompt, category, destination = 'battle') => {
        const targetPage = destination || 'battle';
        const targetFile = targetPage === 'compare' ? 'compare.php' : targetPage === 'direct' ? 'direct.php' : 'index.php';
        if (targetPage !== currentPage()) {
            const params = new URLSearchParams({ prompt });
            if (targetPage === 'battle' && category) params.set('category', category);
            window.location.href = `${targetFile}?${params.toString()}`;
            return;
        }

        const input = document.getElementById(pagePromptId(targetPage));
        const select = document.getElementById('category-select');
        const start = () => {
            listeners.newBattle.forEach((fn) => fn());
            if (select && category && !select.disabled) select.value = category;
            if (input) {
                input.value = prompt;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                input.focus();
                try {
                    input.setSelectionRange(prompt.length, prompt.length);
                } catch (_) {
                    /* non-text inputs cannot set a caret; focus is enough */
                }
            }
        };
        if (window.location.hash === '#new') {
            history.replaceState(null, '', window.location.pathname + window.location.search);
            start();
        } else {
            start();
        }
    };

    const clearButton = document.getElementById('clear-history');
    if (clearButton) {
        clearButton.addEventListener('click', () => {
            if (!getHistory().length) return;
            setHistory([]);
            showToast('Battle history cleared');
        });
    }

    /* Command search ------------------------------------------------------- */
    const dialog = document.getElementById('history-search-dialog');
    const searchInput = document.getElementById('history-search-input');
    const searchResults = document.getElementById('history-search-results');
    let activeIndex = 0;

    const renderSearchResults = () => {
        if (!searchResults) return;
        const query = (searchInput ? searchInput.value : '').trim().toLowerCase();
        const items = getHistory().filter((item) => !query || item.prompt.toLowerCase().includes(query));
        searchResults.replaceChildren();
        activeIndex = 0;

        if (!items.length) {
            const empty = document.createElement('p');
            empty.className = 'search-empty';
            empty.textContent = query ? `No battles match “${query}”.` : 'No battles yet. Start one from the battle page.';
            searchResults.appendChild(empty);
            return;
        }

        items.slice(0, 20).forEach((item, index) => {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'search-result' + (index === 0 ? ' is-active' : '');
            row.dataset.index = String(index);

            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', 'assets/icons.svg#icon-edit');
            icon.appendChild(use);

            const label = document.createElement('span');
            label.textContent = item.prompt;

            const time = document.createElement('time');
            time.textContent = item.voted ? `voted · ${relativeTime(item.at)}` : relativeTime(item.at);

            row.append(icon, label, time);
            row.addEventListener('click', () => {
                if (dialog && typeof dialog.close === 'function') dialog.close();
                restorePrompt(item.prompt, item.category, item.page || 'battle');
            });
            searchResults.appendChild(row);
        });
    };

    const moveActive = (delta) => {
        const rows = Array.from(searchResults ? searchResults.querySelectorAll('.search-result') : []);
        if (!rows.length) return;
        rows[activeIndex]?.classList.remove('is-active');
        activeIndex = (activeIndex + delta + rows.length) % rows.length;
        rows[activeIndex].classList.add('is-active');
        rows[activeIndex].scrollIntoView({ block: 'nearest' });
    };

    const openSearch = () => {
        if (!dialog) return;
        if (typeof dialog.showModal === 'function') {
            if (!dialog.open) dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
        if (searchInput) {
            searchInput.value = '';
            renderSearchResults();
            searchInput.focus();
        }
    };

    document.addEventListener('click', (event) => {
        if (event.target.closest('#open-history-search')) {
            event.preventDefault();
            openSearch();
        }
    });

    if (searchInput) {
        searchInput.addEventListener('input', renderSearchResults);
        searchInput.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                moveActive(1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                moveActive(-1);
            } else if (event.key === 'Enter') {
                event.preventDefault();
                searchResults?.querySelector(`.search-result[data-index="${activeIndex}"]`)?.click();
            }
        });
    }

    /* Keyboard shortcuts --------------------------------------------------- */
    document.addEventListener('keydown', (event) => {
        const target = event.target;
        const typing = target instanceof HTMLElement && (
            target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT' || target.isContentEditable
        );

        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            openSearch();
            return;
        }

        if (!typing && !event.metaKey && !event.ctrlKey && !event.altKey && event.key.toLowerCase() === 'n') {
            const onConversationPage = Boolean(document.getElementById('prompt-form') || document.getElementById('compare-form') || document.getElementById('direct-form'));
            if (onConversationPage) {
                event.preventDefault();
                listeners.newBattle.forEach((fn) => fn());
            }
        }
    });

    /* Toasts --------------------------------------------------------------- */
    let toastRegion = null;

    const showToast = (message, variant) => {
        if (!toastRegion) toastRegion = document.getElementById('toast-region');
        if (!toastRegion) return;
        const toast = document.createElement('div');
        toast.className = 'toast' + (variant === 'error' ? ' is-error' : '');
        const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${variant === 'error' ? 'alert' : 'check'}`);
        icon.appendChild(use);
        const text = document.createElement('span');
        text.textContent = message;
        toast.append(icon, text);
        toastRegion.appendChild(toast);
        window.setTimeout(() => {
            toast.classList.add('dismiss');
            window.setTimeout(() => toast.remove(), 200);
        }, 3200);
    };

    /* Boot ----------------------------------------------------------------- */
    // Honor prefers-reduced-motion on the <html> element
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        document.documentElement.classList.add('reduced-motion');
    }

    applyTheme(currentTheme());
    renderHistory();

    // Battle card entrance: add enter/enter-active classes after DOM load
    document.addEventListener('DOMContentLoaded', () => {
        requestAnimationFrame(() => {
            const cards = document.querySelectorAll('.battle-card');
            cards.forEach((card, i) => {
                setTimeout(() => card.classList.add('battle-card-enter'), i * 100);
            });
        });
    });

    // Theme toggle morph: add/remove theme-morph class on click
    document.querySelectorAll('[data-theme-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            btn.classList.add('theme-morph');
            setTimeout(() => btn.classList.remove('theme-morph'), 300);
        });
    });

    const params = new URLSearchParams(window.location.search);
    if (params.has('prompt')) {
        const preset = params.get('prompt') || '';
        const category = params.get('category') || 'overall';
        const page = currentPage();
        window.setTimeout(() => {
            const input = document.getElementById(pagePromptId(page));
            if (!input) return;
            restorePrompt(preset, category, page);
        }, 0);
    }

    // Whether a completed turn is safe to put to a vote.
    //
    // A one-sided failure is not a comparison. If side B returned a 429 while side
    // A answered, then "A is better" measures nothing and "both bad" is a lie
    // about a model that merely ran out of quota - but the vote buttons used to be
    // enabled anyway, and those votes landed in the leaderboard as real signal.
    //
    // The server already substitutes a healthy model wherever it can, and reports
    // `degraded` from the provider circuit breaker, so the client checks the flag
    // *and* the actual response text. Either one is enough: a payload that says it
    // is fine but arrives with an empty column is still not votable.
    // A column is only "answered" if it has something to render. Whitespace counts
    // as empty: a model that returns "   " paints a blank column, so treating it as
    // a real answer hands the visitor a comparison with nothing on one side.
    const answered = (text) => typeof text === 'string' && text.trim() !== '';

    const isTurnDegraded = (data) => {
        const turn = (data && data.turn) || {};
        return (data && data.degraded === true)
            || !answered(turn.response_a)
            || !answered(turn.response_b);
    };

    // The message shown when a turn is not votable. `retry_after` comes from the
    // provider circuit breaker, so when it is present the wait is a real estimate
    // rather than a guess.
    const degradedNotice = (data) => {
        const turn = (data && data.turn) || {};
        const missing = [];
        if (!answered(turn.response_a)) missing.push('The first model');
        if (!answered(turn.response_b)) missing.push('The second model');
        const which = missing.length === 2
            ? 'Both models failed to respond'
            : `${missing[0] || 'One model'} failed to respond`;
        const seconds = Number(data && data.retry_after) || 0;
        let wait = ' Try again in a moment.';
        if (seconds > 0) {
            const minutes = Math.max(1, Math.ceil(seconds / 60));
            wait = ` The provider is rate limiting; try again in about ${minutes} minute${minutes === 1 ? '' : 's'}.`;
        }
        return `${which}.${wait} Voting is off for this turn, because one side has no answer to compare.`;
    };

    /* Consent --------------------------------------------------------------- */
    const CONSENT_KEY = 'arena-consent';

    const getConsent = () => {
        try {
            return localStorage.getItem(CONSENT_KEY);
        } catch (_) {
            return null;
        }
    };
    const setConsent = (value) => {
        try {
            localStorage.setItem(CONSENT_KEY, value);
        } catch (_) {
            /* storage unavailable - keep in-memory only */
        }
    };

    // When the visitor declines, stop third-party ad scripts from running. They
    // load async from <head>, so we strip any that have already been injected
    // and set a flag future loads can check.
    const disableThirdPartyScripts = () => {
        document.querySelectorAll('script[src*="5gvci.com"]').forEach((s) => s.remove());
        document.documentElement.dataset.consent = 'decline';
    };

    const initConsent = () => {
        if (getConsent()) {
            if (getConsent() === 'decline') disableThirdPartyScripts();
            return;
        }
        const dialog = document.getElementById('consent-dialog');
        if (!dialog) return;
        const show = () => {
            try {
                if (typeof dialog.showModal === 'function') dialog.showModal();
                else dialog.setAttribute('open', '');
            } catch (_) {
                dialog.setAttribute('open', '');
            }
        };
        const decide = (value) => {
            setConsent(value);
            if (value === 'decline') disableThirdPartyScripts();
            if (value === 'accept') {
                // Ads are deferred behind consent (see arena_ad_deferred in
                // shell.php); inject them now that they are allowed.
                if (typeof window.__arenaAdsInject === 'function') window.__arenaAdsInject();
                sendAnalytics('pageview');
            }
            try {
                if (typeof dialog.close === 'function') dialog.close();
                else dialog.removeAttribute('open');
            } catch (_) {
                dialog.removeAttribute('open');
            }
        };
        dialog.querySelectorAll('[data-consent]').forEach((btn) => {
            btn.addEventListener('click', () => decide(btn.dataset.consent));
        });
        // Keep the banner open until the visitor picks Accept or Decline.
        dialog.addEventListener('cancel', (event) => event.preventDefault());
        show();
    };

    /* First-party analytics beacon: only fires after consent, sends nothing
       that can identify a person (no IP on the server, no cookie). */
    const sendAnalytics = (event, extra) => {
        if (getConsent() !== 'accept') return;
        const data = new FormData();
        data.append('event', event);
        data.append('path', location.pathname + location.search);
        data.append('referrer', document.referrer || '');
        if (extra) {
            Object.entries(extra).forEach(([k, v]) => data.append(k, v));
        }
        try {
            if (navigator.sendBeacon) {
                navigator.sendBeacon('api/analytics.php', data);
            } else {
                fetch('api/analytics.php', { method: 'POST', body: data, keepalive: true }).catch(() => {});
            }
        } catch (_) { /* analytics must never break the page */ }
    };

    window.ArenaShell = {
        getHistory,
        addHistory,
        markHistoryVoted,
        setHistory,
        clearHistory: () => setHistory([]),
        openSearch,
        showToast,
        isTurnDegraded,
        degradedNotice,
        onNewBattle: (fn) => listeners.newBattle.push(fn),
        // BYOK: the visitor's own provider key, stored in localStorage and
        // sent as X-API-Key on every chat request. The server never writes it
        // to the database - it is used for that one request only.
        getByokKey: () => {
            try { return localStorage.getItem('arena-byok-key') || ''; } catch (_) { return ''; }
        },
        setByokKey: (key) => {
            try {
                if (key) localStorage.setItem('arena-byok-key', key);
                else localStorage.removeItem('arena-byok-key');
            } catch (_) { /* ignore */ }
        },
        // Inject the BYOK header into a fetch init object. Call this before
        // any fetch that should use the visitor's own key.
        withByok: (init = {}) => {
            const key = window.ArenaShell.getByokKey();
            if (!key) return init;
            return { ...init, headers: { ...(init.headers || {}), 'X-API-Key': key } };
        }
    };

    initConsent();

    window.addEventListener('load', () => sendAnalytics('pageview'));

    /* PWA: register a conservative service worker (network-first, API-safe) */
    try {
        if (location.protocol === 'https:' && 'serviceWorker' in navigator && location.hostname !== 'localhost') {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('./sw.js').catch(() => {});
            });
        }
    } catch (_) {
        /* non-browser or restricted context (e.g. test DOM stub): skip */
    }
})();

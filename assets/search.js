/* Models directory: filter the roster and jump into any chat mode. */
(() => {
    'use strict';

    const state = { models: [], query: '', readyOnly: false, activeOnly: true, sortBy: 'elo', provider: '', type: '', freeOnly: false };
    const form = document.getElementById('search-form');
    const input = document.getElementById('q');
    const grid = document.getElementById('model-grid');
    const count = document.getElementById('model-count');
    const readyOnly = document.getElementById('ready-only');
    const activeOnly = document.getElementById('active-only');
    const sortSelect = document.getElementById('sort-select');
    const providerSelect = document.getElementById('filter-provider');
    const typeSelect = document.getElementById('filter-type');
    const priceSelect = document.getElementById('filter-price');
    if (!form || !input || !grid) return;

    const setStatus = (message) => {
        grid.replaceChildren();
        const p = document.createElement('p');
        p.className = 'muted';
        p.textContent = message;
        grid.appendChild(p);
        if (count) count.textContent = '';
    };

    const statusPill = (model) => {
        const pill = document.createElement('span');
        const active = Number(model.active) === 1;
        pill.className = `status-pill${active && model.ready ? '' : ' is-inactive'}`;
        pill.textContent = model.ready ? 'Ready' : active ? 'No key' : 'Disabled';
        return pill;
    };

    const typeBadge = (model) => {
        const type = String(model.model_type || 'chat');
        if (type === 'chat') return null;
        const pill = document.createElement('span');
        pill.className = 'status-pill is-type';
        pill.textContent = type === 'router' ? 'Router' : type === 'image' ? 'Image' : type === 'video' ? 'Video' : type;
        return pill;
    };

    const metaLine = (model) => {
        const org = model.organization || model.org || model.provider || 'Unknown maker';
        const license = model.license ? ` · ${model.license}` : '';
        const battles = Number(model.total_battles ?? 0);
        const winRate = Number(model.win_rate ?? 0);
        const price = model.input_price_per_1M === null || model.input_price_per_1M === undefined
            ? '' : Number(model.input_price_per_1M) === 0 ? ' · Free' : ` · $${Number(model.input_price_per_1M)}/1M`;
        const vision = model.supports_vision ? ' · Vision' : '';
        const codename = model.is_codename ? ' · Codename' : '';
        return `${org}${license} · ${(Number(model.rating ?? model.elo_rating) || 0).toFixed(1)} Elo · ${battles} battles · ${Math.round(winRate)}% wins${price}${vision}${codename}`;
    };

    const actionLink = (href, label, primary) => {
        const link = document.createElement('a');
        link.className = `button ${primary ? 'button-primary' : 'button-secondary'}`;
        link.href = href;
        link.textContent = label;
        return link;
    };

    const sortModels = (models) => {
        const sorted = [...models];
        switch (state.sortBy) {
            case 'name':
                sorted.sort((a, b) => (a.name || '').localeCompare(b.name || ''));
                break;
            case 'battles':
                sorted.sort((a, b) => (b.total_battles || 0) - (a.total_battles || 0));
                break;
            case 'winrate':
                sorted.sort((a, b) => (b.win_rate || 0) - (a.win_rate || 0));
                break;
            case 'elo':
            default:
                sorted.sort((a, b) => (b.elo_rating || b.rating || 0) - (a.elo_rating || a.rating || 0));
                break;
        }
        return sorted;
    };

    const render = () => {
        const query = state.query.trim().toLowerCase();
        let models = state.models.filter((model) => {
            if (state.readyOnly && !model.ready) return false;
            if (state.activeOnly && Number(model.active) !== 1) return false;
            if (state.provider && String(model.provider || '') !== state.provider) return false;
            if (state.type && String(model.model_type || 'chat') !== state.type) return false;
            if (state.freeOnly && Number(model.input_price_per_1M ?? NaN) !== 0) return false;
            if (!query) return true;
            return [model.name, model.provider, model.organization || model.org]
                .filter(Boolean)
                .some((value) => String(value).toLowerCase().includes(query));
        });

        models = sortModels(models);

        grid.replaceChildren();
        const filtered = query || state.readyOnly || state.provider || state.type || state.freeOnly;
        if (count) {
            count.textContent = filtered
                ? `${models.length} of ${state.models.length} models`
                : `${models.length} models`;
        }
        if (!models.length) {
            setStatus(query ? `No models match “${state.query.trim()}”.` : 'No models are available yet.');
            return;
        }

        models.forEach((model) => {
            const card = document.createElement('article');
            card.className = 'model-card';

            const header = document.createElement('div');
            header.className = 'model-header';
            const name = document.createElement('h3');
            name.textContent = model.name || 'Unnamed model';
            header.append(name, statusPill(model));
            const badge = typeBadge(model);
            if (badge) header.appendChild(badge);

            const meta = document.createElement('p');
            meta.className = 'model-meta';
            meta.textContent = metaLine(model);

            const actions = document.createElement('div');
            actions.className = 'model-actions';
            actions.append(
                actionLink('index.php', 'Battle', false),
                actionLink(`compare.php?a=${encodeURIComponent(model.id)}`, 'Compare', false),
                actionLink(`model.php?id=${encodeURIComponent(model.id)}`, 'Details', !model.ready)
            );
            if (model.ready) {
                actions.append(actionLink(`direct.php?model=${encodeURIComponent(model.id)}`, 'Chat', true));
            }

            card.append(header, meta, actions);
            grid.appendChild(card);
        });
    };

    const load = async () => {
        setStatus('Loading models…');
        try {
            const response = await fetch('api/models.php', { headers: { Accept: 'application/json' } });
            const text = await response.text();
            const data = text ? JSON.parse(text) : null;
            if (!response.ok || !data) throw new Error('Could not load models.');
            state.models = Array.isArray(data.models) ? data.models : [];
            if (providerSelect) {
                const providers = [...new Set(state.models.map((model) => String(model.provider || '')).filter(Boolean))].sort();
                providers.forEach((provider) => {
                    const option = document.createElement('option');
                    option.value = provider;
                    option.textContent = provider;
                    providerSelect.appendChild(option);
                });
            }
            render();
        } catch (error) {
            setStatus(`${error.message} Check the database and try again.`);
        }
    };

    form.addEventListener('submit', (event) => event.preventDefault());
    input.addEventListener('input', () => {
        state.query = input.value;
        render();
    });
    if (readyOnly) {
        readyOnly.addEventListener('change', () => {
            state.readyOnly = readyOnly.checked;
            render();
        });
    }

    if (activeOnly) {
        activeOnly.addEventListener('change', () => {
            state.activeOnly = activeOnly.checked;
            render();
        });
    }

    if (sortSelect) {
        sortSelect.addEventListener('change', () => {
            state.sortBy = sortSelect.value;
            render();
        });
    }

    if (providerSelect) {
        providerSelect.addEventListener('change', () => {
            state.provider = providerSelect.value;
            render();
        });
    }

    if (typeSelect) {
        typeSelect.addEventListener('change', () => {
            state.type = typeSelect.value;
            render();
        });
    }

    if (priceSelect) {
        priceSelect.addEventListener('change', () => {
            state.freeOnly = priceSelect.value === '0';
            render();
        });
    }

    const params = new URLSearchParams(window.location.search);
    if (params.has('q')) {
        input.value = params.get('q') || '';
        state.query = input.value;
    }

    load();
})();

/* Leaderboard: fetches api/leaderboard.php and renders rows with DOM APIs only. */
(() => {
    'use strict';

    const state = { arena: 'text', category: 'overall', query: '', models: [], stats: null, filters: null, selectedModels: new Set(), ratingView: 'elo', license: '', maxPrice: '', minContext: '', sort: 'elo' };

    const el = {
        rows: document.getElementById('leaderboard-rows'),
        count: document.getElementById('leaderboard-count'),
        search: document.getElementById('leaderboard-search'),
        statModels: document.getElementById('stat-models'),
        statModelsSub: document.getElementById('stat-models-sub'),
        statBattles: document.getElementById('stat-battles'),
        statTop: document.getElementById('stat-top'),
        statTopSub: document.getElementById('stat-top-sub'),
        statAverage: document.getElementById('stat-average'),
        compareSelected: document.getElementById('compare-selected'),
        selectAll: document.getElementById('select-all-models')
    };

    const svgIcon = (name) => {
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('aria-hidden', 'true');
        const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
        use.setAttribute('href', `assets/icons.svg#icon-${name}`);
        svg.appendChild(use);
        return svg;
    };

    const setStatusRow = (message, retry) => {
        if (!el.rows) return;
        el.rows.replaceChildren();
        const row = document.createElement('tr');
        const cell = document.createElement('td');
        cell.colSpan = 8;
        cell.className = retry ? 'table-error' : 'table-empty';
        cell.textContent = message;
        if (retry) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'retry-button';
            button.append(svgIcon('refresh'), document.createTextNode('Try again'));
            button.addEventListener('click', load);
            cell.appendChild(button);
        }
        row.appendChild(cell);
        el.rows.appendChild(row);
    };

    const initials = (name) => String(name || '?')
        .split(/[\s/_-]+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('') || '?';

    const renderStats = (stats) => {
        if (!stats) return;
        if (el.statModels) el.statModels.textContent = Number(stats.total_models ?? 0).toLocaleString();
        if (el.statModelsSub) el.statModelsSub.textContent = `${Number(stats.active_models ?? 0).toLocaleString()} with API access`;
        if (el.statBattles) el.statBattles.textContent = Number(stats.total_battles ?? 0).toLocaleString();
        if (el.statTop) el.statTop.textContent = Number(stats.top_rating ?? 0).toFixed(1);
        if (el.statTopSub) el.statTopSub.textContent = stats.top_model ? String(stats.top_model) : '—';
        if (el.statAverage) el.statAverage.textContent = Number(stats.average_rating ?? 0).toFixed(1);
    };

    /**
     * Disclose what a filter cannot decide.
     *
     * A price ceiling cannot exclude models that have no recorded price - we do
     * not know whether they are over budget. Silently listing them makes the
     * visible rows look like every model inside the budget, which is a claim the
     * data does not support. Saying so is the honest alternative to a filter
     * that looks like it is doing more than it is.
     */
    const priceDisclosure = () => {
        const unknown = Number(state.stats?.models_without_price ?? 0);
        if (state.maxPrice === '' || unknown <= 0) return '';
        return ` · ${unknown.toLocaleString()} with no published price can't be checked against this limit`;
    };

    /**
     * `shown` is passed in rather than closed over. The filtered list is a local
     * of render(); reading it from here instead threw a ReferenceError, which
     * aborted the render before the count line was ever written.
     */
    const updateMeta = (query, shown) => {
        if (!el.count) return;
        const visible = Array.isArray(shown) ? shown.length : 0;
        el.count.textContent = query
            ? `${visible} of ${state.models.length} models`
            : `${visible} models · updated ${new Date().toLocaleTimeString()}`;
        el.count.textContent += priceDisclosure();
    };

    const render = () => {
        const query = state.query.trim().toLowerCase();
        const models = state.models.filter((model) => {
            if (!query) return true;
            return [model.name, model.organization, model.license]
                .filter(Boolean)
                .some((value) => String(value).toLowerCase().includes(query));
        });

        if (!el.rows) return;
        el.rows.replaceChildren();

        if (!models.length) {
            const noData = state.category !== 'overall' && state.models.length === 0;
            setStatusRow(
                noData
                    ? `No rated battles in this category yet. Vote in battles with a category selected to build this leaderboard.`
                    : (query ? `No models match “${state.query.trim()}”.` : 'No models are available yet. Add them from the admin panel.'),
                Boolean(query)
            );
            updateMeta(query, models);
            return;
        }

        const ratingOf = (model) => state.ratingView === 'bt' && model.bt_rating !== null && model.bt_rating !== undefined
            ? Number(model.bt_rating) || 0 : Number(model.rating) || 0;
        const ratings = models.map(ratingOf);
        const maxRating = Math.max(...ratings, 1);
        const minRating = Math.min(...ratings, 0);
        const span = Math.max(maxRating - minRating, 1);

        models.forEach((model, index) => {
            const row = document.createElement('tr');
            row.dataset.modelId = String(model.id);

            const selectCell = document.createElement('td');
            selectCell.className = 'select-column';
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.dataset.modelId = String(model.id);
            checkbox.checked = state.selectedModels.has(String(model.id));
            checkbox.addEventListener('change', (e) => {
                const modelId = e.target.dataset.modelId;
                if (e.target.checked) {
                    state.selectedModels.add(modelId);
                } else {
                    state.selectedModels.delete(modelId);
                }
                row.classList.toggle('selected', e.target.checked);
                updateCompareButton();
                if (el.selectAll) {
                    el.selectAll.checked = state.selectedModels.size === models.length;
                }
            });
            selectCell.appendChild(checkbox);

            const rank = document.createElement('td');
            const rankBadge = document.createElement('span');
            rankBadge.className = 'rank-number' + (index < 3 ? ' top-rank' : '');
            rankBadge.textContent = String(index + 1);
            rank.appendChild(rankBadge);

            const modelCell = document.createElement('td');
            const wrapper = document.createElement('div');
            wrapper.className = 'model-cell';
            const avatar = document.createElement('span');
            avatar.className = 'model-avatar';
            avatar.textContent = initials(model.name);
            const text = document.createElement('div');
            text.className = 'model-cell-text';
            const name = document.createElement('strong');
            name.textContent = model.name || 'Unnamed model';
            const org = document.createElement('span');
            org.textContent = [model.organization, model.license].filter(Boolean).join(' · ') || '—';
            text.append(name, org);
            wrapper.append(avatar, text);
            modelCell.appendChild(wrapper);

            const rating = document.createElement('td');
            rating.className = 'numeric';
            const ratingWrap = document.createElement('div');
            ratingWrap.className = 'rating-cell';
            const bar = document.createElement('span');
            bar.className = 'rating-bar';
            const fill = document.createElement('span');
            const ratio = (ratingOf(model) - minRating) / span;
            fill.style.width = `${Math.round(Math.min(Math.max(ratio, 0.05), 1) * 100)}%`;
            bar.appendChild(fill);
            const value = document.createElement('span');
            value.textContent = ratingOf(model).toFixed(1);
            ratingWrap.append(bar, value);
            rating.appendChild(ratingWrap);

            // 95% bootstrap CI, rendered like LMArena's +X/-X sub-line. Hidden
            // until the model has rated battles (the API returns null then).
            const ciLow = model.rating_ci_low;
            const ciHigh = model.rating_ci_high;
            if (state.ratingView !== 'bt' && ciLow !== null && ciLow !== undefined && ciHigh !== null && ciHigh !== undefined) {
                const ci = document.createElement('small');
                ci.className = 'rating-ci';
                ci.textContent = `+${Math.max(0, Number(ciHigh) - Number(model.rating)).toFixed(0)} / -${Math.max(0, Number(model.rating) - Number(ciLow)).toFixed(0)}`;
                rating.appendChild(ci);
            }

            const votes = document.createElement('td');
            votes.className = 'numeric';
            votes.textContent = Number(model.votes ?? 0).toLocaleString();

            const battles = document.createElement('td');
            battles.className = 'numeric';
            battles.textContent = Number(model.total_battles ?? 0).toLocaleString();

            const winRate = document.createElement('td');
            winRate.className = 'numeric';
            winRate.textContent = `${Math.round(Number(model.win_rate ?? 0))}%`;

            const valueCell = document.createElement('td');
            valueCell.className = 'numeric';
            const inPrice = model.input_price_per_1M;
            const outPrice = model.output_price_per_1M;
            if (inPrice !== null && inPrice !== undefined && outPrice !== null && outPrice !== undefined) {
                const cost = Number(inPrice) + Number(outPrice);
                const score = cost > 0 ? Number(ratingOf(model)) / cost : null;
                if (score !== null && Number.isFinite(score)) {
                    const valueWrap = document.createElement('span');
                    valueWrap.className = 'value-dial';
                    valueWrap.title = 'Elo per blended $/1M tokens (input + output)';
                    valueWrap.textContent = score >= 1000 ? score.toFixed(0) : score.toFixed(1);
                    valueCell.appendChild(valueWrap);
                } else {
                    valueCell.textContent = '—';
                }
            } else {
                valueCell.textContent = '—';
            }

            const status = document.createElement('td');
            const pill = document.createElement('span');
            const active = model.active === undefined ? true : Boolean(Number(model.active));
            pill.className = 'status-pill' + (active ? '' : ' is-inactive');
            pill.textContent = active ? 'Live' : 'Retired';
            status.appendChild(pill);

            row.append(selectCell, rank, modelCell, rating, votes, battles, winRate, valueCell, status);
            row.classList.toggle('selected', state.selectedModels.has(String(model.id)));
            el.rows.appendChild(row);
        });

        updateMeta(query, models);
        updateCompareButton();
    };

    const updateCompareButton = () => {
        if (!el.compareSelected) return;
        const count = state.selectedModels.size;
        el.compareSelected.disabled = count < 2 || count > 2;
        if (count === 2) {
            el.compareSelected.textContent = 'Compare selected';
        } else if (count > 2) {
            el.compareSelected.textContent = 'Select exactly 2 models';
        } else {
            el.compareSelected.textContent = 'Select 2 models to compare';
        }
    };

    const compareSelectedModels = () => {
        if (state.selectedModels.size !== 2) return;
        const [modelA, modelB] = Array.from(state.selectedModels);
        window.location.href = `compare.php?a=${modelA}&b=${modelB}`;
    };

    const load = async () => {
        setStatusRow('Loading ratings…', false);
        if (el.count) el.count.textContent = 'Loading ratings…';
        try {
            const params = new URLSearchParams({ arena: state.arena, category: state.category, sort: state.sort });
            if (state.license) params.set('license', state.license);
            if (state.maxPrice !== '') params.set('max_price', state.maxPrice);
            if (state.minContext !== '') params.set('min_context', state.minContext);
            const response = await fetch(`api/leaderboard.php?${params.toString()}`, {
                headers: { Accept: 'application/json' }
            });
            const text = await response.text();
            let data = null;
            try {
                data = text ? JSON.parse(text) : null;
            } catch (_) {
                data = null;
            }
            if (!response.ok || !data) {
                throw new Error((data && data.error) || `Request failed (HTTP ${response.status})`);
            }
            state.models = Array.isArray(data.models) ? data.models : [];
            state.stats = data.stats || null;
            state.filters = data.filters || null;
            renderStats(state.stats);
            render();
        } catch (error) {
            setStatusRow(`${error.message} Make sure the database is reachable.`, true);
            if (el.count) el.count.textContent = 'Unavailable';
        }
    };

    document.querySelectorAll('.page-tab[data-arena]').forEach((tab) => {
        tab.addEventListener('click', () => {
            document.querySelectorAll('.page-tab[data-arena]').forEach((other) => {
                other.classList.toggle('is-active', other === tab);
                other.setAttribute('aria-selected', other === tab ? 'true' : 'false');
            });
            state.arena = tab.dataset.arena || 'text';
            load();
        });
    });
    document.querySelectorAll('.page-tab[data-category]').forEach((tab) => {
        tab.addEventListener('click', () => {
            document.querySelectorAll('.page-tab[data-category]').forEach((other) => {
                other.classList.toggle('is-active', other === tab);
                other.setAttribute('aria-selected', other === tab ? 'true' : 'false');
            });
            state.category = tab.dataset.category || 'overall';
            load();
        });
    });
    const bindFilter = (id, key) => {
        const node = document.getElementById(id);
        if (!node) return;
        node.addEventListener('change', () => { state[key] = node.value; load(); });
    };
    bindFilter('filter-license', 'license');
    bindFilter('filter-price', 'maxPrice');
    bindFilter('filter-context', 'minContext');
    const ratingView = document.getElementById('rating-view');
    if (ratingView) {
        ratingView.addEventListener('change', () => { state.ratingView = ratingView.value; render(); });
    }
    const sortView = document.getElementById('sort-view');
    if (sortView) {
        sortView.addEventListener('change', () => { state.sort = sortView.value; load(); });
    }

    if (el.search) {
        el.search.addEventListener('input', () => {
            state.query = el.search.value;
            render();
        });
    }

    if (el.compareSelected) {
        el.compareSelected.addEventListener('click', compareSelectedModels);
    }

    if (el.selectAll) {
        el.selectAll.addEventListener('change', (e) => {
            const isChecked = e.target.checked;
            state.selectedModels.clear();
            document.querySelectorAll('#leaderboard-rows input[type="checkbox"]').forEach((checkbox) => {
                checkbox.checked = isChecked;
                const modelId = checkbox.dataset.modelId;
                if (isChecked) {
                    state.selectedModels.add(modelId);
                }
                const row = checkbox.closest('tr');
                if (row) {
                    row.classList.toggle('selected', isChecked);
                }
            });
            updateCompareButton();
        });
    }

    load();
})();

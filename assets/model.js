/* Model details page: fetch and display comprehensive model information */
(() => {
    'use strict';

    const shell = window.ArenaShell || {};
    const els = {};
    const state = {
        modelId: null,
        modelData: null
    };

    const $ = (id) => document.getElementById(id);

    const cacheElements = () => {
        [
            'model-title', 'model-subtitle', 'model-name', 'model-provider', 'model-avatar',
            'model-elo', 'model-battles', 'model-winrate', 'model-value', 'model-org', 'model-license',
            'model-params', 'model-context', 'model-release', 'model-wins', 'model-losses',
            'model-ties', 'model-total', 'model-rank', 'api-provider', 'api-status', 'model-price-in', 'model-price-out',
            'model-cost-blended', 'model-value-score', 'category-stats', 'recent-battles',
            'model-battle-btn', 'model-direct-btn', 'model-compare-btn'
        ].forEach((id) => {
            els[id.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = $(id);
        });
    };

    const showToast = (message, variant) => {
        if (typeof shell.showToast === 'function') shell.showToast(message, variant);
    };

    const formatNumber = (num) => {
        if (num === null || num === undefined) return '—';
        return Number(num).toLocaleString();
    };

    const formatPercent = (ratio) => {
        if (ratio === null || ratio === undefined || Number.isNaN(Number(ratio))) return '—';
        return `${Math.round(Number(ratio) * 100)}%`;
    };

    const formatContext = (context) => {
        if (!context) return '—';
        const num = Number(context);
        if (num >= 1000000) return `${(num / 1000000).toFixed(num % 1000000 === 0 ? 0 : 1)}M`;
        if (num >= 1000) return `${(num / 1000).toFixed(num % 1000 === 0 ? 0 : 1)}K`;
        return String(num);
    };

    const formatPrice = (num) => {
        if (num === null || num === undefined) return '—';
        const n = Number(num);
        if (!Number.isFinite(n)) return '—';
        if (n === 0) return '$0';
        if (n < 0.01) return `$${n.toFixed(4)}`;
        if (n < 1) return `$${n.toFixed(3)}`;
        return `$${n.toLocaleString(undefined, { maximumFractionDigits: 2 })}`;
    };

    // Blended cost per 1M tokens (input + output). Null when either price is
    // unpublished — we refuse to guess a number the data does not support.
    const blendedCost = (model) => {
        const input = model && model.input_price_per_1M;
        const output = model && model.output_price_per_1M;
        if (input === null || input === undefined || output === null || output === undefined) return null;
        const cost = Number(input) + Number(output);
        return Number.isFinite(cost) && cost > 0 ? cost : null;
    };

    // Value = Elo ÷ blended $/1M. Mirrors the leaderboard's "Best value" sort.
    const valueScore = (model) => {
        const cost = blendedCost(model);
        if (cost === null) return null;
        const rating = Number(model.elo_rating ?? model.rating);
        if (!Number.isFinite(rating)) return null;
        const score = rating / cost;
        return Number.isFinite(score) ? score : null;
    };

    const textCat = (slug) => {
        const labels = {
            overall: 'Overall', coding: 'Coding', math: 'Math', reasoning: 'Reasoning',
            knowledge: 'Knowledge', creative: 'Creative Writing', roleplay: 'Roleplay',
            hard: 'Hard Prompts', long_context: 'Long Context', multilingual: 'Multilingual'
        };
        return labels[slug] || slug;
    };

    const getModelInitials = (name) => {
        if (!name) return '?';
        return String(name)
            .split(/[\s/_-]+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part[0].toUpperCase())
            .join('');
    };

    const getModelIdFromUrl = () => {
        const params = new URLSearchParams(window.location.search);
        return params.get('id');
    };

    const formatWhen = (value) => {
        if (!value) return '';
        const date = new Date(String(value).includes('T') || String(value).includes('Z') ? value : String(value).replace(' ', 'T') + 'Z');
        if (Number.isNaN(date.getTime())) return '';
        const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000));
        if (seconds < 60) return 'just now';
        const minutes = Math.floor(seconds / 60);
        if (minutes < 60) return `${minutes}m ago`;
        const hours = Math.floor(minutes / 60);
        if (hours < 24) return `${hours}h ago`;
        const days = Math.floor(hours / 24);
        if (days < 30) return `${days}d ago`;
        return date.toLocaleDateString();
    };

    const updateModelOverview = (model) => {
        if (!model) return;

        document.title = `${model.name} — Arena`;
        if (els.modelTitle) els.modelTitle.textContent = model.name;
        if (els.modelSubtitle) els.modelSubtitle.textContent = `Detailed information about ${model.name}`;
        if (els.modelName) els.modelName.textContent = model.name;
        if (els.modelProvider) els.modelProvider.textContent = model.provider || 'Unknown';
        if (els.modelAvatar) els.modelAvatar.textContent = getModelInitials(model.name);
        if (els.modelElo) els.modelElo.textContent = formatNumber(model.elo_rating)
            + (model.bt_rating !== null && model.bt_rating !== undefined ? ` · BT ${formatNumber(model.bt_rating)}` : '');
        if (els.modelBattles) els.modelBattles.textContent = formatNumber(model.total_battles);
        if (els.modelWinrate) {
            els.modelWinrate.textContent = typeof model.win_rate === 'number'
                ? `${model.win_rate}%`
                : formatPercent(model.total_battles > 0 ? model.wins / model.total_battles : null);
        }
        if (els.modelValue) {
            const v = valueScore(model);
            els.modelValue.textContent = v !== null ? (v >= 1000 ? v.toFixed(0) : v.toFixed(1)) : '—';
        }
    };

    const updateTechnicalDetails = (model) => {
        if (!model) return;

        if (els.modelOrg) els.modelOrg.textContent = model.org || model.organization || '—';
        if (els.modelLicense) els.modelLicense.textContent = model.license || '—';
        if (els.modelParams) els.modelParams.textContent = model.params || '—';
        if (els.modelContext) els.modelContext.textContent = formatContext(model.context_length);
        if (els.modelRelease) els.modelRelease.textContent = model.release_date || '—';
    };

    const updatePerformanceDetails = (model) => {
        if (!model) return;

        if (els.modelWins) els.modelWins.textContent = formatNumber(model.wins);
        if (els.modelLosses) els.modelLosses.textContent = formatNumber(model.losses);
        if (els.modelTies) els.modelTies.textContent = formatNumber(model.ties);
        if (els.modelTotal) els.modelTotal.textContent = formatNumber(model.total_battles);
        if (els.modelRank) {
            els.modelRank.textContent = model.rank > 0
                ? `#${model.rank} of ${formatNumber(model.total_models)}`
                : 'Unranked';
        }
    };

    const updateApiDetails = (model) => {
        if (!model) return;

        if (els.apiProvider) els.apiProvider.textContent = model.provider || '—';
        if (els.apiStatus) {
            const isActive = Boolean(model.active);
            els.apiStatus.textContent = model.ready ? 'Ready' : (isActive ? 'Active (no key)' : 'Inactive');
            els.apiStatus.style.color = model.ready ? 'var(--success)' : 'var(--text-tertiary)';
        }
    };

    const escHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

    const updateCategoryStats = (categories) => {
        if (!els.categoryStats) return;

        if (!Array.isArray(categories) || categories.length === 0) {
            els.categoryStats.innerHTML = `
                <p class="loading-text">No rated battles yet. Overall votes and “both bad” verdicts are excluded from category standings.</p>
            `;
            return;
        }

        const order = ['overall', 'coding', 'math', 'reasoning', 'knowledge', 'creative', 'roleplay', 'hard', 'long_context', 'multilingual'];
        const sorted = [...categories].sort((a, b) => {
            const ia = order.indexOf(a.category);
            const ib = order.indexOf(b.category);
            return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
        });

        els.categoryStats.innerHTML = sorted.map((cat) => {
            const winRate = cat.battles > 0 ? cat.wins / cat.battles : 0;
            const barWidth = cat.battles > 0 ? `${(winRate * 100).toFixed(1)}%` : '0%';
            return `
                <div class="category-stat-row">
                    <div class="category-stat-header">
                        <span class="category-name">${escHtml(textCat(cat.category))}</span>
                        <span class="category-stats-text">${formatNumber(cat.wins)}W / ${formatNumber(cat.losses)}L / ${formatNumber(cat.ties)}T · ${formatNumber(cat.battles)} battles · Elo ${formatNumber(cat.rating)}</span>
                    </div>
                    <div class="category-bar">
                        <div class="category-bar-fill" style="width: ${barWidth}"></div>
                    </div>
                    <span class="category-winrate">${formatPercent(winRate)}</span>
                </div>
            `;
        }).join('');
    };

    const battleRow = (battle) => {
        const outcome = battle.both_bad ? 'both_bad' : battle.outcome;
        const badges = {
            win: { label: 'Win', color: 'var(--success)' },
            loss: { label: 'Loss', color: 'var(--danger, #c0392b)' },
            tie: { label: 'Tie', color: 'var(--text-secondary)' },
            both_bad: { label: 'Both bad', color: 'var(--text-tertiary)' }
        };
        const badge = badges[outcome] || badges.tie;
        const opponent = battle.model_a.id === state.modelId ? battle.model_b : battle.model_a;
        const vs = `vs ${opponent.name || 'Model'}`;
        const when = formatWhen(battle.voted_at || battle.timestamp);
        const detail = [
            textCat(battle.category),
            `${formatNumber(battle.turns)} turn${battle.turns === 1 ? '' : 's'}`,
            when
        ].filter(Boolean).join(' · ');

        return `
            <div class="battle-item">
                <div class="battle-item-main">
                    <span class="battle-outcome" style="color: ${escHtml(badge.color)}">${escHtml(badge.label)}</span>
                    <span class="battle-opponent">${escHtml(vs)}</span>
                </div>
                <p class="battle-prompt">${escHtml(battle.prompt)}</p>
                <p class="battle-meta">${escHtml(detail)}</p>
            </div>
        `;
    };

    const updateRecentBattles = (battles) => {
        if (!els.recentBattles) return;

        if (!Array.isArray(battles) || battles.length === 0) {
            els.recentBattles.innerHTML = `
                <div class="battle-placeholder">
                    <p>No battles recorded for this model yet.</p>
                    <a class="text-link" href="index.php">Start a new battle</a>
                </div>
            `;
            return;
        }

        els.recentBattles.innerHTML = battles.map(battleRow).join('');
    };

    const updatePricingDetails = (model) => {
        const cost = blendedCost(model);
        const value = valueScore(model);
        if (els.modelPriceIn) els.modelPriceIn.textContent = formatPrice(model.input_price_per_1M);
        if (els.modelPriceOut) els.modelPriceOut.textContent = formatPrice(model.output_price_per_1M);
        if (els.modelCostBlended) els.modelCostBlended.textContent = cost !== null ? formatPrice(cost) : '—';
        if (els.modelValueScore) els.modelValueScore.textContent = value !== null ? (value >= 1000 ? value.toFixed(0) : value.toFixed(1)) : '—';
    };

    const setupActionButtons = (model) => {
        if (!model) return;

        if (els.modelBattleBtn) {
            els.modelBattleBtn.addEventListener('click', () => {
                window.location.href = 'index.php';
            });
        }

        if (els.modelDirectBtn) {
            els.modelDirectBtn.addEventListener('click', () => {
                window.location.href = `direct.php?model=${encodeURIComponent(model.id)}`;
            });
        }

        if (els.modelCompareBtn) {
            els.modelCompareBtn.addEventListener('click', () => {
                // compare.php preselects side A and fills side B with the next ready model.
                window.location.href = `compare.php?a=${encodeURIComponent(model.id)}`;
            });
        }
    };

    const fetchModelData = async (modelId) => {
        try {
            const response = await fetch(`api/models.php?id=${encodeURIComponent(modelId)}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) {
                let message = `HTTP ${response.status}`;
                try {
                    const body = await response.json();
                    if (body && body.error) message = body.error;
                } catch (_) { /* keep the HTTP status message */ }
                throw new Error(message);
            }
            const data = await response.json();
            if (data.error) {
                throw new Error(data.error);
            }
            return data.model || data;
        } catch (error) {
            console.error('Failed to fetch model data:', error);
            showToast(`Failed to load model data: ${error.message}`, 'error');
            return null;
        }
    };

    const loadModel = async () => {
        const modelId = getModelIdFromUrl();
        if (!modelId) {
            if (els.modelTitle) els.modelTitle.textContent = 'No model selected';
            if (els.modelSubtitle) els.modelSubtitle.textContent = 'Pick a model from the leaderboard or search page.';
            showToast('No model ID specified', 'error');
            return;
        }

        state.modelId = Number(modelId);
        const model = await fetchModelData(modelId);

        if (!model) {
            if (els.modelTitle) els.modelTitle.textContent = 'Model not found';
            if (els.modelSubtitle) els.modelSubtitle.textContent = 'The requested model could not be loaded';
            return;
        }

        state.modelData = model;
        updateModelOverview(model);
        updateTechnicalDetails(model);
        updatePerformanceDetails(model);
        updateApiDetails(model);
        updatePricingDetails(model);
        updateCategoryStats(model.categories);
        updateRecentBattles(model.recent_battles);
        setupActionButtons(model);
    };

    const init = () => {
        cacheElements();
        loadModel();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

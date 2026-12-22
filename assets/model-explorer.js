/* Model Explorer: dependency-free SVG scatter of model rating vs cost.
   Data comes from api/models.php; with and context window are secondary. */
(() => {
    'use strict';

    const chart = document.getElementById('explorer-chart');
    const legend = document.getElementById('explorer-legend');
    const note = document.getElementById('explorer-note');
    const toggle = document.getElementById('explorer-toggle-log');
    if (!chart) return;

    let models = [];
    let logScale = false;

    const W = 720;
    const H = 460;
    const PAD = { top: 28, right: 24, bottom: 48, left: 56 };

    const typeColor = (type) => {
        switch (String(type || 'chat').toLowerCase()) {
            case 'agent': return '#8b5cf6';
            case 'chat': return '#5b5bd6';
            case 'image': return '#10b981';
            default: return '#3b82f6';
        }
    };

    const load = async () => {
        try {
            const res = await fetch('api/models.php', { headers: { Accept: 'application/json' } });
            const data = await res.json();
            models = Array.isArray(data && data.models) ? data.models : [];
        } catch (_) {
            models = [];
        }
        render();
    };

    const escHtml = (value) => String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');

    const renderLegend = () => {
        if (!legend) return;
        const types = [...new Set(models.map((m) => m.model_type || 'chat'))];
        legend.replaceChildren();
        types.forEach((t) => {
            const chip = document.createElement('span');
            chip.className = 'explorer-legend-item';
            const swatch = document.createElement('span');
            swatch.className = 'explorer-swatch';
            swatch.style.background = typeColor(t);
            chip.append(swatch, document.createTextNode(String(t)));
            legend.appendChild(chip);
        });
    };

    const render = () => {
        if (!note) return;
        if (!models.length) {
            note.textContent = 'No models available.';
            return;
        }
        renderLegend();

        const priced = models.filter((m) => m.input_price_per_1M !== null && m.input_price_per_1M !== undefined);
        const titled = models.filter((m) => m.elo_rating !== null && m.elo_rating !== undefined);
        if (!priced.length) {
            note.textContent = 'No models have price data yet — add prices to see the value chart.';
        } else {
            note.textContent = `Showing ${priced.length} priced models · hovering a dot reveals its name.`;
        }
        if (!titled.length) return;

        const xVals = priced.map((m) => m.input_price_per_1M);
        const yVals = titled.map((m) => m.elo_rating);
        const xMax = Math.max(...xVals);
        const yMin = Math.min(...yVals);
        const yMax = Math.max(...yVals);

        const xScale = (v) => {
            if (logScale && xMax > 0) {
                const l = Math.log10(Math.max(0.001, v));
                const lMax = Math.log10(Math.max(0.001, xMax));
                return PAD.left + (l / lMax) * (W - PAD.left - PAD.right);
            }
            return PAD.left + (v / xMax) * (W - PAD.left - PAD.right);
        };
        const yScale = (v) => H - PAD.bottom - ((v - yMin) / (yMax - yMin)) * (H - PAD.top - PAD.bottom);

        // Axis ticks.
        const ticksX = 5;
        const ticksY = 6;

        let svg = `<svg viewBox="0 0 ${W} ${H}" width="100%" role="presentation" class="explorer-svg">`;

        // Gridlines + labels (x).
        for (let i = 0; i <= ticksX; i += 1) {
            const frac = i / ticksX;
            const v = xMax * frac;
            const x = PAD.left + frac * (W - PAD.left - PAD.right);
            svg += `<line x1="${x}" y1="${PAD.top}" x2="${x}" y2="${H - PAD.bottom}" class="explorer-grid"/>`;
            const label = logScale ? (frac === 0 ? '0' : v.toFixed(xMax < 1 ? 2 : 0)) : v.toFixed(xMax < 1 ? 2 : 0);
            svg += `<text x="${x}" y="${H - PAD.bottom + 18}" class="explorer-axis">${label}</text>`;
        }
        // (y).
        for (let i = 0; i <= ticksY; i += 1) {
            const frac = i / ticksY;
            const v = yMin + (yMax - yMin) * frac;
            const y = H - PAD.bottom - frac * (H - PAD.top - PAD.bottom);
            svg += `<line x1="${PAD.left}" y1="${y}" x2="${W - PAD.right}" y2="${y}" class="explorer-grid"/>`;
            svg += `<text x="${PAD.left - 8}" y="${y + 4}" text-anchor="end" class="explorer-axis">${Math.round(v)}</text>`;
        }

        // Axes labels.
        svg += `<text x="${(W + PAD.left) / 2}" y="${H - 8}" text-anchor="middle" class="explorer-axis-title">Input price ($ / 1M tokens)</text>`;
        svg += `<text x="16" y="${(H + PAD.top) / 2}" text-anchor="middle" transform="rotate(-90 16 ${(H + PAD.top) / 2})" class="explorer-axis-title">Elo rating</text>`;

        // Points.
        models.forEach((m) => {
            if (m.input_price_per_1M === null || m.input_price_per_1M === undefined || m.elo_rating === null || m.elo_rating === undefined) {
                return;
            }
            const cx = xScale(m.input_price_per_1M);
            const cy = yScale(m.elo_rating);
            const r = 6;
            const safeName = escHtml(m.name || 'Model');
            svg += `<circle cx="${cx}" cy="${cy}" r="${r}" class="explorer-dot" fill="${escHtml(typeColor(m.model_type))}" data-name="${safeName}">`;
            svg += `<title>${safeName} — Elo ${escHtml(m.elo_rating)} — $${escHtml(m.input_price_per_1M)}/1M in</title>`;
            svg += `</circle>`;
        });

        svg += `</svg>`;
        chart.innerHTML = svg;
    };

    if (toggle) {
        toggle.addEventListener('click', () => {
            logScale = !logScale;
            toggle.setAttribute('aria-pressed', String(logScale));
            toggle.textContent = 'Log scale: ' + (logScale ? 'on' : 'off');
            render();
        });
    }

    load();
})();

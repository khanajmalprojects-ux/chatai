/* Community Rewards.
 *
 * Anonymous, device-based earnings share: each visitor gets a stable member id
 * in localStorage, and their activity (views, battles, votes, shares) earns
 * points toward a share of the monthly ad pool. This module:
 *
 *   1. makes sure a member id exists,
 *   2. reports a 'view' once per session,
 *   3. renders a small "Your share" widget in the sidebar (when present),
 *   4. exposes window.ArenaRewards.report() so other modules (e.g. the vote
 *      flow) can award points for deeper engagement.
 */
(() => {
    'use strict';

    const KEY = 'arena-member-id';
    const SESSION_VIEW = 'arena-reported-view';

    const memberId = () => {
        try {
            let id = localStorage.getItem(KEY);
            if (!id) {
                id = (crypto.randomUUID && crypto.randomUUID()) || 'm-' + Math.random().toString(36).slice(2) + Date.now().toString(36);
                localStorage.setItem(KEY, id);
            }
            return id;
        } catch (_) {
            return null;
        }
    };

    const api = async (path, init) => {
        try {
            const r = await fetch(path, init);
            return await r.json().catch(() => null);
        } catch (_) {
            return null;
        }
    };

    const report = (kind) => {
        const id = memberId();
        if (!id) return Promise.resolve(null);
        return api('api/rewards.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ action: 'record', member_id: id, kind })
        });
    };

    const centsToUsd = (cents) => (cents / 100).toFixed(2);

    /* Widget --------------------------------------------------------- */
    const renderWidget = (data) => {
        if (!data || !data.ok) return;
        const anchor = document.querySelector('.sidebar-scroll .history-section') || document.querySelector('.sidebar-scroll');
        if (!anchor) return;
        if (document.querySelector('.rewards-widget')) return;

        const widget = document.createElement('div');
        widget.className = 'rewards-widget';

        const title = document.createElement('div');
        title.className = 'rewards-widget-title';
        title.textContent = 'Community Rewards';

        const body = document.createElement('div');
        body.className = 'rewards-widget-body';

        const points = document.createElement('div');
        points.className = 'rewards-stat';
        const pointsLabel = document.createElement('span');
        pointsLabel.textContent = 'Your points';
        const pointsValue = document.createElement('strong');
        pointsValue.textContent = String(data.points ?? 0);
        points.append(pointsLabel, pointsValue);

        const share = document.createElement('div');
        share.className = 'rewards-stat';
        const shareLabel = document.createElement('span');
        shareLabel.textContent = data.estimate ? 'Est. share' : 'Pool not set';
        const shareValue = document.createElement('strong');
        shareValue.textContent = data.estimate ? '$' + centsToUsd(data.share_usd_cents || 0) : '—';
        share.append(shareLabel, shareValue);

        const note = document.createElement('p');
        note.className = 'rewards-note';
        note.textContent = data.estimate
            ? `Everyone earns from the ads we run. This is your share of this month's pool, by activity.`
            : 'A monthly ad pool is being configured. Your activity is already being tracked.';

        const shareBtn = document.createElement('button');
        shareBtn.type = 'button';
        shareBtn.className = 'button button-secondary';
        shareBtn.classList.add('rewards-share');
        shareBtn.textContent = 'Share & earn';
        shareBtn.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(location.href);
            } catch (_) { /* clipboard unavailable - still count */ }
            report('share');
            shareBtn.textContent = 'Copied — thanks! +2 pts';
            shareBtn.disabled = true;
        });

        body.append(points, share, note, shareBtn);
        widget.append(title, body);
        anchor.after(widget);
    };

    const refresh = async () => {
        const id = memberId();
        if (!id) return;
        const data = await api(`api/rewards.php?member_id=${encodeURIComponent(id)}&balance=1`);
        renderWidget(data);
    };

    const init = () => {
        // One view reward per tab session.
        try {
            if (!sessionStorage.getItem(SESSION_VIEW)) {
                sessionStorage.setItem(SESSION_VIEW, '1');
                report('view');
            }
        } catch (_) { /* sessionStorage unavailable - skip */ }
        refresh();
    };

    window.ArenaRewards = {
        memberId,
        report,
        refresh
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

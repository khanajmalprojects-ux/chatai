/* Notifications module.
 *
 * Two things, both built on native browser primitives so ad blockers cannot
 * interfere (a blocker strips injected <script>/<iframe> tags; it does not
 * and cannot touch the Notification API or the push service):
 *
 *   1. Local notifications - shown from the page when the user is not watching
 *      (hidden/backgrounded tab). No server involved.
 *   2. Web Push subscription - registers an endpoint ready for the server to
 *      send pushes to. This needs a VAPID public key configured in the page
 *      (window.arenaVapidPublic). Without it, subscription is skipped cleanly
 *      and local notifications still work.
 *
 * The module exposes window.ArenaNotify and, when a #notify-toggle button is
 * present, binds it as the user-facing permission control.
 */
(() => {
    'use strict';

    const STORAGE_KEY = 'arena-notify-permission';
    const VAPID_PUBLIC = window.arenaVapidPublic || '';

    const readStored = () => {
        try { return localStorage.getItem(STORAGE_KEY); } catch (_) { return null; }
    };
    const writeStored = (value) => {
        try { localStorage.setItem(STORAGE_KEY, value); } catch (_) { }
    };

    const supported = () => 'Notification' in window;
    const status = () => {
        if (!supported()) return 'unsupported';
        return Notification.permission;
    };

    const ensurePermission = async () => {
        if (!supported()) return 'unsupported';
        if (Notification.permission === 'granted') {
            writeStored('granted');
            return 'granted';
        }
        if (Notification.permission === 'denied') return 'denied';
        try {
            const permission = await Notification.requestPermission();
            writeStored(permission);
            return permission;
        } catch (_) {
            return 'denied';
        }
    };

    const notify = (title, opts) => {
        if (!supported() || Notification.permission !== 'granted') return false;
        try {
            // eslint-disable-next-line no-new
            new Notification(title, Object.assign({
                icon: 'assets/favicon.svg',
                badge: 'assets/favicon.svg'
            }, opts || {}));
            return true;
        } catch (_) {
            return false;
        }
    };

    const subscribeWebPush = async () => {
        if (!supported() || Notification.permission !== 'granted') return null;
        if (!('serviceWorker' in navigator) || !navigator.serviceWorker.controller) return null;
        if (!VAPID_PUBLIC) return null;
        try {
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: VAPID_PUBLIC
            });
            return sub.toJSON();
        } catch (_) {
            return null;
        }
    };

    /* Sidebar toggle ------------------------------------------------ */
    const bindToggle = () => {
        const btn = document.getElementById('notify-toggle');
        if (!btn) return;
        const label = btn.querySelector('.notify-label');
        const dot = btn.querySelector('.notify-dot');
        const refresh = () => {
            const st = status();
            btn.classList.toggle('is-on', st === 'granted');
            btn.classList.toggle('is-denied', st === 'denied');
            if (label) {
                label.textContent = st === 'granted' ? 'Notifications on'
                    : st === 'denied' ? 'Notifications blocked'
                    : 'Enable notifications';
            }
            if (dot) dot.hidden = st !== 'granted';
        };
        btn.addEventListener('click', async () => {
            const st = await ensurePermission();
            if (st === 'granted') await subscribeWebPush();
            refresh();
        });
        refresh();
    };

    window.ArenaNotify = {
        supported,
        status,
        ensurePermission,
        notify,
        subscribeWebPush,
        readStored
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindToggle);
    } else {
        bindToggle();
    }
})();

/* Shared battle page: markdown rendering + copy buttons. No mutations. */
(() => {
  'use strict';

  const render = () => {
    const R = window.ArenaResponse;
    if (!R || typeof R.renderMarkdown !== 'function') return;
    document.querySelectorAll('.share-turns .response-body[data-raw-text]').forEach((body) => {
      const text = body.getAttribute('data-raw-text') || '';
      if (!text) return;
      // Server-rendered media survives markdown: renderMarkdown replaces all
      // children, so park the figures and put them back on top afterwards.
      const media = body.querySelector('.response-media');
      if (media) media.remove();
      try {
        R.renderMarkdown(body, text);
        body.dataset.rawText = text;
      } catch (_) {
        /* Server-rendered escaped text stays readable. */
      }
      if (media) body.prepend(media);
    });
  };

  const wireCopy = () => {
    document.querySelectorAll('.share-turns .response-panel').forEach((panel) => {
      const btn = panel.querySelector('.copy-button');
      const body = panel.querySelector('.response-body');
      if (!btn || !body) return;
      btn.addEventListener('click', () => {
        const text = body.dataset.rawText || body.innerText || '';
        if (!text) return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(
            () => {
              if (window.ArenaShell && typeof window.ArenaShell.showToast === 'function') {
                window.ArenaShell.showToast('Response copied');
              }
            },
            () => {
              if (window.ArenaShell && typeof window.ArenaShell.showToast === 'function') {
                window.ArenaShell.showToast('Copy failed — select the text manually', 'error');
              }
            }
          );
        }
      });
    });
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => { render(); wireCopy(); }, { once: true });
  } else {
    render();
    wireCopy();
  }
})();

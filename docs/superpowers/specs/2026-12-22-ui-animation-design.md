## UI Animation Design — Subtle & Premium Micro-interactions

**Date:** 2026-12-22  
**Author:** Claude Code  
**Approach:** CSS-only micro-interactions (Approach 1 from brainstorming)

### Intent & Why
Add tasteful, performance-conscious micro-interactions to the chataiopensource.com battle/composer flow and high-traffic pages. The goal is a polished, premium feel without sacrificing speed or accessibility. This is a vanilla PHP/JS site with no build step, so all animations live in existing CSS.

### Goals
- Fade/slide entrance for battle cards on first render
- Smooth reveal on vote/result transition
- Theme-toggle icon morph
- Toast/notifications slide-in
- Honor `prefers-reduced-motion` automatically
- Keep CSS size increase < 2 KB

### Non-Goals
- No springy/bouncy motion
- No complex choreographed sequences
- No JS animation library dependency

### Constraints
- Must work on PHP root (`www.chataiopensource.com`) and Vercel frontend (`chataiopensource.com`)
- No new JavaScript runtime cost
- Must not break the existing `polish.css` pinned features (35 test assertions)
- All animations must be pure CSS — no `requestAnimationFrame`, no third-party libraries

### Approaches Considered
| Approach | CSS size | Runtime JS | Expressiveness | Recommendation |
|----------|----------|------------|----------------|----------------|
| 1. CSS-only micro-interactions | +1–2 KB | 0 | Medium | ✅ |
| 2. JS-driven (animate.css) | +27 KB | +27 KB | High | ❌ |
| 3. Polish existing only | 0 | 0 | Low | ❌ (doesn't add requested motion) |

### Design
**CSS additions in `assets/lumen-apply.css`:**

```css
/* --- Battle card entrance (staggered) --- */
@keyframes battle-fade-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
@keyframes battle-slide-in { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }

/* --- Vote button ripple --- */
@keyframes ripple { 0% { box-shadow: 0 0 0 0 rgba(0,0,0,0.24); } 100% { box-shadow: 0 0 6px 6px rgba(0,0,0,0.24); } }

/* --- Theme toggle morph --- */
@keyframes theme-morph { from { transform: scale(1); } 50% { transform: scale(0.9); } to { transform: scale(1); } }

/* --- Toast notification --- */
@keyframes toast-in { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: none; } }
@keyframes toast-out { from { opacity: 1; transform: translateY(0); } to { opacity: 0; transform: translateY(16px); } }

/* --- Reduced motion: disable all animations --- */
@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after {
    animation-duration: 0s !important;
    transition-duration: 0s !important;
    animation-iteration-count: 1 !important;
    transition-iteration-count: 1 !important;
    /* Remove keyframe-based animations */
  }
}

/* --- Applied classes --- */
.battle-card-enter { animation: battle-fade-in 120ms ease-out forwards; }
.battle-card-enter-active { animation: battle-slide-in 120ms ease-out forwards; }
.toast { animation: toast-in 150ms ease-out forwards; }
.toast.dismiss { animation: toast-out 150ms ease-in forwards; }
.ripple { position: relative; }
.ripple:active::after {
  content: ""; position: absolute; inset: 0; border-radius: 50%;
  background: rgba(255,255,255,0.3);
  animation: ripple 400ms ease-out;
}
```

**JS additions in `assets/app.js` (3 lines):**

```js
// 1. Honor prefers-reduced-motion on the <html> element
if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
  document.documentElement.classList.add('reduced-motion');
}

// 2. Battle card entrance (add class after DOMContentLoaded)
document.addEventListener('DOMContentLoaded', () => {
  requestAnimationFrame(() => {
    const cards = document.querySelectorAll('.battle-card');
    cards.forEach((card, i) => {
      setTimeout(() => card.classList.add('battle-card-enter'), i * 100);
    });
  });
});

// 3. Theme toggle morph (on toggle click)
document.querySelectorAll('.theme-toggle').forEach(btn => {
  btn.addEventListener('click', () => {
    btn.classList.add('theme-morph');
    setTimeout(() => btn.classList.remove('theme-morph'), 300);
  });
});
```

**JS additions in `assets/style-control.js` (1 line):**
- Already reads `localStorage['arena-theme']` — no change needed. The `reduced-motion` class on `<html>` is the only new hook.

### What's Left Out
- No `prefers-reduced-motion` override toggle (the design intentionally respects the user's system preference; if you need a UI toggle, that's a separate feature request)
- No battle-turn token-animation (the SSE streaming already works; we only add entrance effects)
- No page-transition SPA router (the PHP app uses `php -S` + `.htaccess`; a full-page fade would require a SPA rewrite — out of scope)

### Acceptance Criteria
- `php tests/run.php` passes (940 assertions, unchanged)
- `node tests/polish_css.js` passes (35 assertions, unchanged)
- No new dependencies, no new npm packages
- CSS diff ≤ 2 KB (verified after commit)
- `reduced-motion` media query works: open DevTools → Rendering → "Automatically simulate reduced motion" and animations disappear

/* Battle share page: Fork Prompt button.
 *
 * The shared battle page is read-only - no vote buttons, no feedback form.
 * The one interactive element is "Fork this prompt", which takes the prompt
 * from the first turn and starts a new battle with it pre-filled.
 */
(() => {
    'use strict';

    const forkBtn = document.getElementById('fork-prompt-btn');
    if (!forkBtn) return;

    // The first turn's prompt is rendered server-side in .turn-prompt p.
    // We read it from the DOM so the button works without a second request.
    const firstPrompt = document.querySelector('.battle-turns .battle-turn .turn-prompt p');
    if (!firstPrompt) return;

    forkBtn.addEventListener('click', () => {
        const prompt = firstPrompt.textContent.trim();
        if (!prompt) return;
        // Start a new battle with the prompt pre-filled. The battle page reads
        // ?prompt= and restores it into the composer.
        window.location.href = 'index.php?prompt=' + encodeURIComponent(prompt);
    });
})();
<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Side-by-Side — chataiopensource.com',
    'Compare two named models on the same prompt. Side-by-side preferences are saved but do not change Elo.',
    'page-battle',
    ['assets/response.js', 'assets/chatfx.js', 'assets/compare.js', 'assets/feedback.js', 'assets/style-control.js'],
    'compare'
);
arena_sidebar('compare');
?>
            <main class="page-content battle-page" id="main-content">
                <section class="battle-landing conversation-setup" id="compare-setup" aria-labelledby="compare-title">
                    <div class="eyebrow"><span></span> Named comparison</div>
                    <h1 id="compare-title">Side-by-Side</h1>
                    <p class="landing-copy">Choose two ready models and ask the same question. Names stay visible; your preference is recorded without affecting the blind-battle leaderboard.</p>

                    <form class="setup-card" id="compare-form">
                        <div class="picker-grid">
                            <label class="picker-field" for="model-a-select">
                                <span>Model A</span>
                                <select id="model-a-select"></select>
                            </label>
                            <button class="icon-button swap-button" id="swap-models" type="button" aria-label="Swap models">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-refresh"></use></svg>
                            </button>
                            <label class="picker-field" for="model-b-select">
                                <span>Model B</span>
                                <select id="model-b-select"></select>
                            </label>
                        </div>
                        <div class="composer-style">
                            <button class="style-toggle" id="style-toggle" type="button" aria-expanded="false" aria-controls="style-panel" hidden>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-sliders"></use></svg>
                                <span id="style-toggle-label">Style</span>
                            </button>
                            <div class="style-panel" id="style-panel" hidden>
                                <div class="style-row">
                                    <label class="sr-only" for="style-preset">Style preset</label>
                                    <div class="style-select">
                                        <select id="style-preset" aria-label="Style preset" aria-describedby="style-preset-hint"></select>
                                        <svg class="select-chevron" aria-hidden="true"><use href="assets/icons.svg#icon-chevron-down"></use></svg>
                                    </div>
                                    <p class="style-hint" id="style-preset-hint">Both models answer under the same style, so the comparison stays fair.</p>
                                </div>
                                <div class="style-row">
                                    <label class="style-label" for="style-prompt">Custom instruction</label>
                                    <textarea id="style-prompt" rows="2" maxlength="600" placeholder="Optional. Added to the preset, e.g. “Answer in French.”" aria-describedby="style-prompt-count"></textarea>
                                    <p class="style-hint" id="style-prompt-count">0 / 600</p>
                                </div>
                                <div class="style-row">
                                    <label class="style-label" for="style-temperature">Temperature</label>
                                    <input type="range" id="style-temperature" min="0" max="2" step="0.1" value="0.7" aria-describedby="style-temperature-value">
                                    <output class="style-value" id="style-temperature-value" for="style-temperature">0.7</output>
                                    <p class="style-hint">Low is focused and repeatable, high is looser and more inventive.</p>
                                </div>
                            </div>
                        </div>
                        <label class="sr-only" for="compare-input">Message for both models</label>
                        <textarea id="compare-input" rows="3" maxlength="8000" placeholder="Ask both models the same question…"></textarea>
                        <div class="setup-footer">
                            <span class="setup-meta" id="compare-ready">Loading ready models…</span>
                            <div class="composer-actions">
                                <span class="char-count" id="compare-char">0 / 8000</span>
                                <button class="button button-primary" id="compare-send" type="submit" disabled>Compare</button>
                            </div>
                        </div>
                    </form>
                    <div class="form-message" id="compare-message" role="alert" hidden></div>
                </section>

                <section class="battle-workspace" id="compare-workspace" aria-label="Side-by-side comparison" hidden>
                    <header class="battle-toolbar">
                        <div>
                            <span class="battle-kicker">Named comparison</span>
                            <h2><span id="compare-title-a">Model A</span> <span aria-hidden="true">×</span> <span id="compare-title-b">Model B</span></h2>
                        </div>
                        <div class="battle-toolbar-actions">
                            <span class="category-pill">Unranked</span>
                            <button class="button button-secondary" id="compare-new" type="button">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-plus"></use></svg>
                                New comparison
                            </button>
                        </div>
                    </header>

                    <div class="battle-notice" id="compare-status" role="status" aria-live="polite" hidden>
                        <span class="status-spinner" aria-hidden="true"></span>
                        <span id="compare-status-text">Both models are thinking…</span>
                    </div>

                    <div class="battle-turns" id="compare-turns"></div>

                    <section class="followup-section" id="compare-followup-section" aria-labelledby="compare-followup-title" hidden>
                        <div class="followup-heading">
                            <div>
                                <h2 id="compare-followup-title">Continue the comparison</h2>
                                <p>Follow-ups go to the same two models.</p>
                            </div>
                            <span id="compare-turn-count">Turn 1</span>
                        </div>
                        <form class="followup-composer" id="compare-followup-form">
                            <label class="sr-only" for="compare-followup-input">Follow-up message</label>
                            <textarea id="compare-followup-input" rows="2" maxlength="8000" placeholder="Ask a follow-up…"></textarea>
                            <button class="button button-primary" id="compare-followup-send" type="submit" disabled>
                                <span>Send</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up"></use></svg>
                            </button>
                        </form>
                    </section>

                    <section class="vote-panel" id="compare-vote-panel" aria-labelledby="compare-vote-title" hidden>
                        <div class="vote-heading">
                            <div>
                                <span class="vote-overline">Unranked preference</span>
                                <h2 id="compare-vote-title">Which response do you prefer?</h2>
                            </div>
                            <p>Saved for research. It does not update Elo.</p>
                            <p class="vote-consent">By voting you consent to your comparison being used to improve model rankings. No personal data is stored with your vote.</p>
                        </div>
                        <div class="vote-grid">
                            <button class="vote-button" type="button" data-vote="a" aria-keyshortcuts="1">
                                <span class="vote-choice">A</span>
                                <span class="vote-copy"><strong>A is better</strong> <small>Clearer and more helpful</small></span>
                                <span class="keyboard-hint">1</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                            <button class="vote-button" type="button" data-vote="tie" aria-keyshortcuts="2">
                                <span class="vote-choice"><svg aria-hidden="true"><use href="assets/icons.svg#icon-equal"></use></svg></span>
                                <span class="vote-copy"><strong>It’s a tie</strong> <small>Equally good responses</small></span>
                                <span class="keyboard-hint">2</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                            <button class="vote-button" type="button" data-vote="b" aria-keyshortcuts="3">
                                <span class="vote-choice">B</span>
                                <span class="vote-copy"><strong>B is better</strong> <small>Clearer and more helpful</small></span>
                                <span class="keyboard-hint">3</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                            <button class="vote-button vote-both-bad" type="button" data-vote="both_bad" aria-keyshortcuts="4">
                                <span class="vote-choice"><svg aria-hidden="true"><use href="assets/icons.svg#icon-alert"></use></svg></span>
                                <span class="vote-copy"><strong>Both are bad</strong> <small>Neither response is useful</small></span>
                                <span class="keyboard-hint">4</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                        </div>
                        <div class="form-message vote-message" id="compare-vote-message" role="alert" hidden></div>
                    </section>

                    <section class="vote-result" id="compare-result" aria-labelledby="compare-result-title" hidden>
                        <div class="result-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-check"></use></svg></div>
                        <div>
                            <span class="vote-overline">Preference saved</span>
                            <h2 id="compare-result-title">Thanks for the detailed comparison</h2>
                            <p id="compare-result-summary"></p>
                        </div>
                        <button class="button button-primary" id="compare-result-new" type="button">Start a new comparison</button>
                        <div class="feedback" id="compare-feedback" data-feedback-prefix="compare" hidden>
                            <button class="feedback-toggle" id="compare-feedback-toggle" type="button" aria-expanded="false" aria-controls="compare-feedback-panel">
                                <span id="compare-feedback-question">Why did you pick that one?</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-down"></use></svg>
                            </button>
                            <div class="feedback-panel" id="compare-feedback-panel" hidden>
                                <p class="feedback-hint">Optional. This never changes a model’s rating — it only helps us understand the votes.</p>
                                <div class="feedback-options" id="compare-feedback-options" role="group" aria-labelledby="compare-feedback-question"></div>
                                <div class="feedback-actions">
                                    <span class="feedback-status" id="compare-feedback-status" role="status"></span>
                                    <button class="button button-secondary" id="compare-feedback-save" type="button" disabled>Save</button>
                                </div>
                            </div>
                        </div>
                    </section>
                </section>
            </main>
<?php
arena_foot();

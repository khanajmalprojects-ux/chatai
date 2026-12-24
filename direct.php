<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Direct Chat — chataiopensource.com',
    'Talk directly to one named model. Direct chats are unranked and never affect the leaderboard.',
    'page-battle',
    ['assets/response.js', 'assets/chatfx.js', 'assets/direct.js', 'assets/style-control.js'],
    'direct'
);
arena_sidebar('direct');
?>
            <main class="page-content battle-page" id="main-content">
                <section class="battle-landing conversation-setup" id="direct-setup" aria-labelledby="direct-title">
                    <div class="eyebrow"><span></span> Named model</div>
                    <h1 id="direct-title">Direct Chat</h1>
                    <p class="landing-copy">Pick one ready model and have a normal multi-turn conversation, or choose <strong>Max</strong> to let the arena's router pick the strongest model per request. Use this when you already know which model you want.</p>

                    <form class="setup-card" id="direct-form">
                        <div class="picker-grid single-picker">
                            <label class="picker-field" for="direct-model-select">
                                <span>Model</span>
                                <select id="direct-model-select"></select>
                            </label>
                            <a class="button button-secondary" id="direct-compare-link" href="compare.php">Compare instead</a>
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
                                    <p class="style-hint" id="style-preset-hint">The style applies to every turn of this conversation.</p>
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
                        <label class="sr-only" for="direct-input">Message</label>
                        <textarea id="direct-input" rows="3" maxlength="8000" placeholder="Ask your chosen model anything…"></textarea>
                        <div class="setup-footer">
                            <span class="setup-meta" id="direct-ready">Loading ready models…</span>
                            <div class="composer-actions">
                                <span class="char-count" id="direct-char">0 / 8000</span>
                                <button class="button button-primary" id="direct-send" type="submit" disabled>Chat</button>
                            </div>
                        </div>
                    </form>
                    <div class="form-message" id="direct-message" role="alert" hidden></div>

                    <div class="starter-bento" id="direct-starters" aria-label="Starter prompts">
                        <button class="starter-card" type="button" data-prompt="Explain how HTTPS keeps a connection private, in plain words.">
                            <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-shield"></use></svg></span>
                            <span><strong>Explain a concept</strong> <small>Plain words, no jargon</small></span>
                        </button>
                        <button class="starter-card" type="button" data-prompt="Write a small JavaScript function that debounces another function.">
                            <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-code"></use></svg></span>
                            <span><strong>Write some code</strong> <small>With a short explanation</small></span>
                        </button>
                        <button class="starter-card" type="button" data-prompt="Draft a friendly follow-up email after a job interview.">
                            <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-message"></use></svg></span>
                            <span><strong>Draft a message</strong> <small>Ready to edit and send</small></span>
                        </button>
                        <button class="starter-card" type="button" data-prompt="Compare the pros and cons of SQLite and PostgreSQL in a table.">
                            <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-columns"></use></svg></span>
                            <span><strong>Compare options</strong> <small>Side-by-side table</small></span>
                        </button>
                    </div>
                </section>

                <section class="battle-workspace" id="direct-workspace" aria-label="Direct chat" hidden>
                    <header class="battle-toolbar">
                        <div>
                            <span class="battle-kicker">Direct chat</span>
                            <h2 id="direct-heading">Model</h2>
                        </div>
                        <div class="battle-toolbar-actions">
                            <span class="category-pill">Unranked</span>
                            <button class="button button-secondary" id="direct-new" type="button">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-plus"></use></svg>
                                New chat
                            </button>
                        </div>
                    </header>

                    <div class="battle-notice" id="direct-status" role="status" aria-live="polite" hidden>
                        <span class="status-spinner" aria-hidden="true"></span>
                        <span id="direct-status-text">The model is thinking…</span>
                    </div>

                    <div class="battle-turns" id="direct-turns"></div>

                    <section class="followup-section" aria-labelledby="direct-followup-title">
                        <div class="followup-heading">
                            <div>
                                <h2 id="direct-followup-title">Continue the chat</h2>
                                <p>Follow-ups stay with the same model.</p>
                            </div>
                            <span id="direct-turn-count">Turn 1</span>
                        </div>
                        <form class="followup-composer" id="direct-followup-form">
                            <label class="sr-only" for="direct-followup-input">Follow-up message</label>
                            <textarea id="direct-followup-input" rows="2" maxlength="8000" placeholder="Ask a follow-up…"></textarea>
                            <button class="button button-primary" id="direct-followup-send" type="submit" disabled>
                                <span>Send</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up"></use></svg>
                            </button>
                        </form>
                        <div class="form-message" id="direct-followup-message" role="alert" hidden></div>
                    </section>
                </section>
            </main>
<?php
arena_foot();

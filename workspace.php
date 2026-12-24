<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Workspace · chataiopensource.com',
    'Persistent multi-model chat workspace. Save a conversation, come back to it, and keep going.',
    'page-workspace',
    ['assets/app.js', 'assets/chatfx.js', 'assets/workspace.js'],
    'workspace',
    '',
    false
);
arena_sidebar('workspace');
?>
            <main class="page-content workspace-page" id="main-content">
                <div class="workspace-layout">
                    <aside class="threads-rail" aria-label="Your saved conversations">
                        <button class="button button-primary thread-new" id="thread-new" type="button">
                            <svg aria-hidden="true"><use href="assets/icons.svg#icon-edit"></use></svg>
                            <span>New thread</span>
                        </button>
                        <div class="thread-list" id="thread-list" aria-live="polite">
                            <p class="thread-empty" id="thread-empty">No saved threads yet.</p>
                        </div>
                    </aside>

                    <section class="workspace-main" aria-label="Workspace chat">
                        <header class="workspace-header">
                            <div class="workspace-title-wrap">
                                <h1 id="thread-title">New chat</h1>
                                <p class="workspace-subtitle" id="thread-subtitle">Chat with two models side by side. Conversations are saved automatically.</p>
                            </div>
                            <div class="workspace-models">
                                <label class="ws-model">
                                    <span>Model A</span>
                                    <select id="ws-model-a" aria-label="Model A"></select>
                                </label>
                                <label class="ws-model">
                                    <span>Model B</span>
                                    <select id="ws-model-b" aria-label="Model B"></select>
                                </label>
                            </div>
                        </header>

                        <div class="ws-timeline" id="ws-timeline" aria-live="polite">
                            <p class="ws-empty-state" id="ws-empty">
                                Pick two models and ask a question. Your conversation is saved so you can return to it any time.
                            </p>
                        </div>
                        <div class="starter-bento" id="ws-starters" aria-label="Starter prompts">
                            <button class="starter-card" type="button" data-prompt="Compare two ways to explain recursion to a beginner.">
                                <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-book"></use></svg></span>
                                <span><strong>Explain a concept</strong> <small>Compare two teaching styles</small></span>
                            </button>
                            <button class="starter-card" type="button" data-prompt="Write a Python function that retries a network request with backoff.">
                                <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-code"></use></svg></span>
                                <span><strong>Write some code</strong> <small>Implementation and review</small></span>
                            </button>
                            <button class="starter-card" type="button" data-prompt="Plan a three-day trip to Kyoto with a modest budget.">
                                <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-sparkles"></use></svg></span>
                                <span><strong>Plan something</strong> <small>Practical, step by step</small></span>
                            </button>
                            <button class="starter-card" type="button" data-prompt="Summarise the arguments for and against remote work in five bullets.">
                                <span class="starter-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-chat"></use></svg></span>
                                <span><strong>Summarise a debate</strong> <small>Balanced bullet points</small></span>
                            </button>
                        </div>
                        <button class="scroll-bottom-pill" id="ws-scroll-bottom" type="button" hidden>
                            <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-down"></use></svg>
                            <span>Scroll to bottom</span>
                        </button>

                        <form class="ws-composer" id="ws-form">
                            <label class="sr-only" for="ws-input">Message</label>
                            <textarea id="ws-input" name="message" rows="2" maxlength="8000" placeholder="Ask both models something…" autocomplete="off"></textarea>
                            <button class="button button-primary" id="ws-send" type="submit">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up-right"></use></svg>
                                <span>Send</span>
                            </button>
                        </form>
                        <div class="form-message" id="ws-message" role="alert" hidden></div>
                    </section>
                </div>
            </main>
<?php
arena_foot();

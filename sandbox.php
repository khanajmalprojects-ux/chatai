<?php
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Coding Sandbox · chataiopensource.com',
    'Two agents build a small project in a sandbox, side by side. Pick the better build.',
    'page-battle',
    ['assets/app.js', 'assets/sandbox.js'],
    'sandbox',
    '',
    false
);
arena_sidebar('sandbox');
?>
            <main class="page-content sandbox-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-code"></use></svg>Coding workspace</p>
                        <h1>Coding Sandbox</h1>
                        <p>Give a build prompt. Two agents each create a small web project in a sandbox — a virtual file tree, not your server — and you judge the better build. No external keys needed: demo agents build a sample project so the preview always works.</p>
                    </header>

                    <section class="sandbox-composer" aria-label="New build">
                        <form id="sandbox-form">
                            <label class="sr-only" for="sandbox-prompt">Build prompt</label>
                            <textarea id="sandbox-prompt" name="prompt" rows="4" maxlength="4000" placeholder="e.g. Build a small countdown timer page with a start/stop button…" autocomplete="off"></textarea>
                            <div class="sandbox-model-row">
                                <label class="sandbox-model">
                                    <span>Agent A</span>
                                    <select id="sandbox-model-a"></select>
                                </label>
                                <label class="sandbox-model">
                                    <span>Agent B</span>
                                    <select id="sandbox-model-b"></select>
                                </label>
                                <button class="button button-primary" id="sandbox-build" type="submit">
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up-right"></use></svg>
                                    Build
                                </button>
                            </div>
                            <p class="sandbox-hint" id="sandbox-hint">Demo agents are selected by default. Real agents use their sandbox tools to write files.</p>
                            <div class="form-message" id="sandbox-message" role="alert" hidden></div>
                        </form>
                    </section>

                    <section class="sandbox-workspace" id="sandbox-workspace" aria-label="Build result" hidden>
                        <div class="sandbox-grid">
                            <div class="sandbox-panel" data-side="a" aria-label="Agent A build">
                                <div class="sandbox-panel-head">
                                    <span class="anonymous-mark" id="sb-mark-a">A</span>
                                    <strong>Side A</strong>
                                    <span class="sb-synthetic-badge" hidden>Demo</span>
                                </div>
                                <div class="sb-files" id="sb-files-a"></div>
                                <iframe class="sb-preview" id="sb-preview-a" sandbox="allow-scripts" referrerpolicy="no-referrer" title="Preview of side A project"></iframe>
                            </div>
                            <div class="sandbox-panel" data-side="b" aria-label="Agent B build">
                                <div class="sandbox-panel-head">
                                    <span class="anonymous-mark" id="sb-mark-b">B</span>
                                    <strong>Side B</strong>
                                    <span class="sb-synthetic-badge" hidden>Demo</span>
                                </div>
                                <div class="sb-files" id="sb-files-b"></div>
                                <iframe class="sb-preview" id="sb-preview-b" sandbox="allow-scripts" referrerpolicy="no-referrer" title="Preview of side B project"></iframe>
                            </div>
                        </div>

                        <div class="sb-steps" id="sb-steps"></div>

                        <div class="sb-vote" id="sb-vote" hidden>
                            <p class="sb-vote-overline">Which build is better?</p>
                            <div class="sb-vote-actions">
                                <button class="button button-secondary" type="button" data-vote="a">A is better</button>
                                <button class="button button-secondary" type="button" data-vote="tie">It’s a tie</button>
                                <button class="button button-secondary" type="button" data-vote="b">B is better</button>
                            </div>
                            <p class="sb-reveal" id="sb-reveal" hidden></p>
                        </div>

                        <form class="sb-followup" id="sb-followup" hidden>
                            <label class="sr-only" for="sb-followup-input">Follow-up instruction</label>
                            <textarea id="sb-followup-input" rows="2" maxlength="4000" placeholder="Tell both agents what to change next…"></textarea>
                            <button class="button button-secondary" type="submit" id="sb-followup-send">Rebuild both</button>
                        </form>
                    </section>
                </div>
            </main>
<?php
arena_foot();

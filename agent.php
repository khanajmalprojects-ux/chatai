<?php
/**
 * Agent terminal — a Claude Code / Codex-style, client-side-rendered workbench.
 *
 * The page is a thin shell: a terminal window that is entirely rendered and
 * driven by assets/agent.js. That script streams an autonomous tool-using agent
 * from api/agent.php (SSE) and renders each step as a tool-call card, then the
 * final answer. Search, fetch, calculator and datetime tools are on by default;
 * sandbox file tools can be toggled on for actual project building.
 */
require_once __DIR__ . '/includes/shell.php';

arena_head(
    'Agent · chataiopensource.com',
    'A proactive, tool-using agent that solves problems in a terminal.',
    'page-agent',
    ['assets/app.js', 'assets/agent.js'],
    'agent'
);
arena_sidebar('agent');
?>
            <main class="agent-terminal" id="main-content">
                <div class="agent-window">

                    <section class="agent-banner" id="agent-banner">
                        <div class="agent-banner-top">
                            <span class="agent-banner-title">❯ agent <span class="agent-dot" aria-hidden="true"></span></span>
                            <div class="agent-settings">
                                <label class="agent-setting">
                                    <span>Steps</span>
                                    <select id="agent-steps" aria-label="Maximum agent steps">
                                        <option value="3">3</option>
                                        <option value="5" selected>5</option>
                                        <option value="8">8</option>
                                        <option value="12">12</option>
                                    </select>
                                </label>
                                <button type="button" class="agent-setting-toggle" id="agent-tools-toggle" aria-pressed="false" title="Toggle sandbox file tools">
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-code"></use></svg>
                                    <span id="agent-tools-label">Coding tools: off</span>
                                </button>
                                <button type="button" class="agent-setting-toggle" id="agent-clear" title="Clear conversation">
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-refresh"></use></svg>
                                    <span>New</span>
                                </button>
                            </div>
                        </div>
                        <div class="agent-banner-body">
                            <p class="agent-banner-lede">I'm a proactive agent. Give me a goal and I'll search, read, calculate — and build files when coding tools are on — then give you a complete answer.</p>
                            <div class="agent-examples" id="agent-examples">
                                <button type="button" class="agent-example" data-prompt="Research the current state of solid-state batteries for EVs and summarize the leading chemistries, automakers using them, and remaining limitations, with sources.">Research a topic with sources</button>
                                <button type="button" class="agent-example" data-prompt="A train leaves Paris at 09:15 heading to Lyon at 220 km/h, and another leaves Lyon at 09:45 heading to Paris at 180 km/h. Distance is 465 km. At what time do they meet and how far from Paris? Show your steps.">Solve a multi-step problem</button>
                                <button type="button" class="agent-example" data-prompt="Compare current pricing and feature tiers of three major cloud storage providers for a small team needing about 5 TB and strong security. Recommend one, with reasons and sources.">Compare and recommend</button>
                            </div>
                        </div>
                    </section>

                    <div class="agent-transcript" id="agent-transcript" aria-label="Conversation transcript" aria-live="polite" aria-atomic="false"></div>

                    <form class="agent-inputline" id="agent-form">
                        <span class="agent-caret" aria-hidden="true">❯</span>
                        <textarea class="agent-input" id="agent-input" rows="1"
                            placeholder="Ask the agent to solve a problem…  (/help)" autocomplete="off" spellcheck="false"></textarea>
                    </form>

                    <div class="agent-statusbar" aria-hidden="true">
                        <span class="agent-sb-left">❯ agent<span class="agent-sb-sep">·</span>chataiopensource.com</span>
                        <span class="agent-sb-right">
                            <span id="agent-sb-meta">model · steps</span>
                            <span class="agent-sb-sep">·</span>
                            <span id="agent-sb-clock">--:--</span>
                        </span>
                    </div>

                </div>
            </main>
<?php arena_foot(); ?>

<?php
declare(strict_types=1);

require_once __DIR__ . '/arena.php';

/**
 * The battle composer + workspace, shared by every arena page.
 *
 * LMArena runs the same blind two-model comparison in each arena and varies only
 * the framing, the starter prompts, and whether the turn carries attachments or
 * produces media. Duplicating ~180 lines of identical markup across eight pages
 * would guarantee they drift apart, so index.php and the seven arena pages all
 * render this one function.
 *
 * Everything arena-specific comes from arena_copy() below, so adding an arena
 * means adding a registry entry plus (optionally) a copy override - not a new
 * page template.
 */

if (!function_exists('arena_copy')) {
    /**
     * Per-arena copy, starter prompts, and capability flags.
     *
     * @return array{kicker:string,title:string,lede:string,placeholder:string,
     *               category:string,category_locked:bool,accept:string,
     *               attachment_label:string,category_choices:list<array{value:string,label:string}>,
     *               suggestions:list<array{icon:string,tone:string,title:string,sub:string,prompt:string}>,
     *               footnote:string}
     */
    function arena_copy(string $slug): array
    {
        // Categories offered per arena. code/webdev pin the prompt category so
        // their votes land in the right leaderboard slice automatically.
        $all = [
            ['value' => 'overall', 'label' => 'Auto'],
            ['value' => 'coding', 'label' => 'Coding'],
            ['value' => 'math', 'label' => 'Math'],
            ['value' => 'reasoning', 'label' => 'Reasoning'],
            ['value' => 'knowledge', 'label' => 'Knowledge'],
            ['value' => 'creative', 'label' => 'Creative writing'],
            ['value' => 'hard', 'label' => 'Hard prompts'],
            ['value' => 'long_context', 'label' => 'Long context'],
            ['value' => 'multilingual', 'label' => 'Multilingual'],
        ];

        $defaults = [
            'text' => [
                'kicker' => 'Text arena', 'title' => 'Ask anything',
                'lede' => 'Ask anything. Compare two anonymous models. Your vote shapes the open-source leaderboard.',
                'placeholder' => 'Ask two models the same question…',
                'category' => 'overall', 'category_locked' => false, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Your vote matters. Responses are processed by configured third-party model providers and may be inaccurate.',
            ],
            'code' => [
                'kicker' => 'Code arena', 'title' => 'Ship better code',
                'lede' => 'Describe a function, a bug, or a refactor. Two anonymous models write it; you pick the one that actually runs.',
                'placeholder' => 'Describe the code you want, or paste a snippet to fix…',
                'category' => 'coding', 'category_locked' => true, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Judge the code, not the explanation. Votes here feed the separate Code leaderboard.',
            ],
            'webdev' => [
                'kicker' => 'WebDev arena', 'title' => 'Build a working interface',
                'lede' => 'Describe a page or mini app. Two models produce self-contained HTML, CSS and JavaScript for you to compare.',
                'placeholder' => 'Describe the interface you want to build…',
                'category' => 'coding', 'category_locked' => true, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Ask for a single self-contained file so the results are directly comparable.',
            ],
            'vision' => [
                'kicker' => 'Vision arena', 'title' => 'Ask about a picture',
                'lede' => 'Attach an image and question it. Two anonymous vision models answer from the same picture.',
                'placeholder' => 'Attach an image, then ask a question about it…',
                'category' => 'overall', 'category_locked' => false,
                'accept' => 'image/png,image/jpeg,image/webp,image/gif',
                'attachment_label' => 'Attach image',
                'footnote' => 'Images are sent to whichever vision provider is answering. Do not attach anything sensitive.',
            ],
            'search' => [
                'kicker' => 'Search arena', 'title' => 'Answer, then prove it',
                'lede' => 'Both models answer your question from the same live web results, with sources you can open.',
                'placeholder' => 'Ask something that needs current facts…',
                'category' => 'knowledge', 'category_locked' => false, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Both sides see identical search results, so citations are directly comparable.',
            ],
            'image' => [
                'kicker' => 'Text-to-Image', 'title' => 'Describe a picture',
                'lede' => 'Write an image prompt. Two generators produce a picture each; judge composition, detail and prompt fidelity.',
                'placeholder' => 'Describe the image you want…',
                'category' => 'creative', 'category_locked' => false, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Without a media provider key this arena uses local placeholders so the flow still works.',
            ],
            'image-edit' => [
                'kicker' => 'Image Edit', 'title' => 'Attach and change something',
                'lede' => 'Attach one or more images and describe the edit. Two models return an edited version each.',
                'placeholder' => 'Attach an image, then describe the change…',
                'category' => 'creative', 'category_locked' => false,
                'accept' => 'image/png,image/jpeg,image/webp',
                'attachment_label' => 'Attach image',
                'footnote' => 'Without a media provider key this arena uses local placeholders so the flow still works.',
            ],
            'video' => [
                'kicker' => 'Text-to-Video', 'title' => 'Describe a shot',
                'lede' => 'Write a shot description, or attach a frame to animate. Two models return a clip each.',
                'placeholder' => 'Describe the video shot you want…',
                'category' => 'creative', 'category_locked' => false,
                'accept' => 'image/png,image/jpeg,image/webp',
                'attachment_label' => 'Attach first frame',
                'footnote' => 'Without a media provider key this arena uses local placeholders so the flow still works.',
            ],
            'copilot' => [
                'kicker' => 'Copilot arena', 'title' => 'Finish the line',
                'lede' => 'Give a short prompt or a partial snippet. Two models continue it as an inline coding assistant would.',
                'placeholder' => 'Start a function, a comment, or a docstring and let both models continue it…',
                'category' => 'coding', 'category_locked' => true, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Keep it short. This arena scores completion quality, not explanation.',
            ],
            'document' => [
                'kicker' => 'Document arena', 'title' => 'Ask about a long document',
                'lede' => 'Paste a long passage, then question it. Two models answer from the same text so retrieval quality is comparable.',
                'placeholder' => 'Paste the document, then ask your question…',
                'category' => 'long_context', 'category_locked' => true, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Vote on retrieval and grounding, not writing style. This arena accepts up to 60,000 characters.',
            ],
            'agents' => [
                'kicker' => 'Agent arena', 'title' => 'Watch agents work',
                'lede' => 'Give a goal. Two autonomous agents work it with tools — search, fetching, math — then answer. You judge the better agent.',
                'placeholder' => 'Give the agents a multi-step goal to work on…',
                'category' => 'overall', 'category_locked' => false, 'accept' => '',
                'attachment_label' => '',
                'footnote' => 'Each agent may use up-to-date web search to answer. Responses are processed by configured third-party providers and may be inaccurate.',
            ],
        ];

        $base = $defaults[$slug] ?? $defaults['text'];

        $suggestions = [
            'text' => [
                ['icon' => 'sparkles', 'tone' => 'lavender', 'title' => 'Explain simply', 'sub' => 'Make a complex idea approachable', 'prompt' => 'Explain why the sky appears blue using an analogy a ten-year-old would enjoy.'],
                ['icon' => 'code', 'tone' => 'blue', 'title' => 'Build something', 'sub' => 'Solve a practical coding problem', 'prompt' => 'Write a Python function that efficiently groups anagrams while preserving the original word order. Include tests and briefly explain the time complexity.'],
                ['icon' => 'pen', 'tone' => 'peach', 'title' => 'Start a story', 'sub' => 'Explore an unusual premise', 'prompt' => 'Give me three thoughtful opening paragraphs for a short story about a city where memories are traded like currency.'],
                ['icon' => 'bug', 'tone' => 'green', 'title' => 'Review some code', 'sub' => 'Find errors and improve the result', 'prompt' => 'Find the bug in this SQL query and explain the fix: SELECT users.name, COUNT(orders.id) FROM users JOIN orders ON users.email = orders.customer GROUP BY users.name ORDER BY COUNT DESC LIMIT 10;'],
            ],
            'code' => [
                ['icon' => 'code', 'tone' => 'blue', 'title' => 'Fix a race condition', 'sub' => 'Concurrency debugging', 'prompt' => 'This Go code drops messages under load. Find the race, explain it, and show the fix:\n\nfunc (w *Worker) Handle(ctx context.Context, m Msg) {\n    go func() { w.results <- m.Result }()\n    select {\n    case w.results <- m.Result:\n    default:\n    }\n}'],
                ['icon' => 'bug', 'tone' => 'green', 'title' => 'Explain a crash', 'sub' => 'Read a stack trace', 'prompt' => 'Explain what causes this error and how to fix it properly:\n\nTypeError: Cannot read properties of null (reading \'map\')\n    at renderChart (chart.js:142:31)\n    at updateDashboard (app.js:88:12)'],
                ['icon' => 'code', 'tone' => 'lavender', 'title' => 'Write a CLI', 'sub' => 'Argument parsing to exit code', 'prompt' => 'Write a Rust CLI that takes `--input <path>`, `--format json|csv`, and `--dry-run`. Validate input, handle missing files gracefully, and return meaningful exit codes.'],
                ['icon' => 'code', 'tone' => 'peach', 'title' => 'Refactor for tests', 'sub' => 'Make it unit-testable', 'prompt' => 'Refactor this so it can be unit-tested without touching the network or the filesystem. Keep the public API identical and show the tests.\n\nclass PriceClient {\n  async get(url) { const r = await fetch(url); return (await r.json()).price; }\n}'],
            ],
            'webdev' => [
                ['icon' => 'columns', 'tone' => 'lavender', 'title' => 'Pricing table', 'sub' => 'Three tiers, responsive', 'prompt' => 'Build a single self-contained HTML file with a three-tier pricing table. Include a monthly/annual toggle that animates, and make it fully responsive down to 360px.'],
                ['icon' => 'columns', 'tone' => 'blue', 'title' => 'Kanban board', 'sub' => 'Drag and drop columns', 'prompt' => 'Build a self-contained HTML kanban board with drag-and-drop cards across four columns, add-card buttons, and localStorage persistence. No external libraries.'],
                ['icon' => 'code', 'tone' => 'green', 'title' => 'Markdown preview', 'sub' => 'Two-pane live editor', 'prompt' => 'Build a self-contained two-pane markdown editor with live preview. No external libraries - write the parser yourself. Include a debounce and a word count.'],
                ['icon' => 'sparkles', 'tone' => 'peach', 'title' => 'Loading skeleton', 'sub' => 'Shimmer and states', 'prompt' => 'Build a self-contained component that shows a shimmering loading skeleton, then swaps to a success state with a retry button on failure. Include empty and error states.'],
            ],
            'vision' => [
                ['icon' => 'sparkles', 'tone' => 'lavender', 'title' => 'What is in this photo?', 'sub' => 'Basic scene description', 'prompt' => 'Describe everything visible in this image, including any text you can read.'],
                ['icon' => 'code', 'tone' => 'blue', 'title' => 'Transcribe this', 'sub' => 'Read the exact text', 'prompt' => 'Transcribe all text in this image exactly as it appears, preserving line breaks and layout.'],
                ['icon' => 'bug', 'tone' => 'green', 'title' => 'What is wrong here?', 'sub' => 'Spot the error in a screenshot', 'prompt' => 'This is a screenshot of an error. Identify what is wrong and give the specific fix.'],
                ['icon' => 'pen', 'tone' => 'peach', 'title' => 'Write a caption', 'sub' => 'Alt text and social copy', 'prompt' => 'Write a concise alt text for this image, then three distinct social captions of different tones.'],
            ],
            'search' => [
                ['icon' => 'search', 'tone' => 'lavender', 'title' => 'Today’s news', 'sub' => 'Needs live sources', 'prompt' => 'What are the most significant technology news stories in the past 24 hours? Cite your sources.'],
                ['icon' => 'chart', 'tone' => 'blue', 'title' => 'Current numbers', 'sub' => 'Look up a statistic', 'prompt' => 'What is the current global population, and how has the growth rate changed over the last five decades? Cite sources.'],
                ['icon' => 'code', 'tone' => 'green', 'title' => 'Recent release notes', 'sub' => 'Version-specific facts', 'prompt' => 'Summarise the most recent major release of the Python programming language, focusing on new features and removals. Cite sources.'],
                ['icon' => 'sparkles', 'tone' => 'peach', 'title' => 'Compare products', 'sub' => 'Current pricing', 'prompt' => 'Compare the current pricing tiers of three major vector database providers. Cite sources and note the date of the information.'],
            ],
            'image' => [
                ['icon' => 'sparkles', 'tone' => 'lavender', 'title' => 'Cinematic still', 'sub' => 'Lighting and lens', 'prompt' => 'A lone lighthouse on a basalt cliff during a storm at dusk, dramatic volumetric light through rain, 35mm, shallow depth of field, muted teal and amber palette.'],
                ['icon' => 'pen', 'tone' => 'peach', 'title' => 'Studio portrait', 'sub' => 'Soft light, plain backdrop', 'prompt' => 'Studio portrait of an elderly bookbinder with deep wrinkles and ink-stained fingers, soft window light, plain warm grey backdrop, 85mm portrait lens, high detail skin texture.'],
                ['icon' => 'columns', 'tone' => 'blue', 'title' => 'Isometric room', 'sub' => 'Clean vector look', 'prompt' => 'Isometric cutaway of a cosy attic workshop, warm wood and brass tools, soft ambient light, clean vector illustration style, muted pastel palette.'],
                ['icon' => 'code', 'tone' => 'green', 'title' => 'Product shot', 'sub' => 'Studio lighting on white', 'prompt' => 'Product photograph of a matte black ceramic espresso cup on a pale grey seamless backdrop, single soft key light from the left, subtle contact shadow, ultra sharp.'],
            ],
            'image-edit' => [
                ['icon' => 'pen', 'tone' => 'lavender', 'title' => 'Change the weather', 'sub' => 'Keep everything else', 'prompt' => 'Replace the sky with a dramatic sunset. Keep the buildings, their proportions, and the camera angle exactly as they are.'],
                ['icon' => 'sparkles', 'tone' => 'blue', 'title' => 'Remove an object', 'sub' => 'Clean the background', 'prompt' => 'Remove the car in the foreground and fill the gap naturally so it is not obvious anything was there.'],
                ['icon' => 'columns', 'tone' => 'green', 'title' => 'Relight the scene', 'sub' => 'Change mood only', 'prompt' => 'Relight this as golden hour. Preserve all geometry and materials; change only the lighting and colour temperature.'],
                ['icon' => 'code', 'tone' => 'peach', 'title' => 'Convert to a style', 'sub' => 'Watercolour look', 'prompt' => 'Convert this photograph into a loose watercolour painting while keeping the composition identical.'],
            ],
            'video' => [
                ['icon' => 'swords', 'tone' => 'lavender', 'title' => 'Slow dolly-in', 'sub' => 'Establishing shot', 'prompt' => 'A slow dolly-in across a foggy pine forest at dawn, volumetric light rays through the mist, gentle camera movement, cinematic.'],
                ['icon' => 'pen', 'tone' => 'peach', 'title' => 'Timelapse', 'sub' => 'Fast natural change', 'prompt' => 'Timelapse of clouds racing across a wide desert canyon at sunset, fast-moving shadows, locked-off camera.'],
                ['icon' => 'sparkles', 'tone' => 'blue', 'title' => 'Macro shot', 'sub' => 'Shallow depth of field', 'prompt' => 'Extreme macro shot of a dewdrop on a spider web, refracting rainbow light, very shallow depth of field, slow focus pull.'],
                ['icon' => 'code', 'tone' => 'green', 'title' => 'City traffic', 'sub' => 'Night, long exposure', 'prompt' => 'Aerial night view of a city intersection with long-exposure light trails from traffic, wet asphalt reflections, slow forward drift.'],
            ],
            'copilot' => [
                ['icon' => 'code', 'tone' => 'blue', 'title' => 'Complete a function', 'sub' => 'Python type hints', 'prompt' => 'def chunk(items: list[dict], size: int) -> Iterator[list[dict]]:'],
                ['icon' => 'code', 'tone' => 'green', 'title' => 'Write the docstring', 'sub' => 'Google-style args', 'prompt' => '"""Return a new dict with keys sorted case-insensitively.\n\n    Args:\n'],
                ['icon' => 'code', 'tone' => 'lavender', 'title' => 'Finish a SQL query', 'sub' => 'Joins and grouping', 'prompt' => 'SELECT c.country, COUNT(*) AS orders\nFROM orders o\n'],
                ['icon' => 'code', 'tone' => 'peach', 'title' => 'React component', 'sub' => 'Typed props, no styling', 'prompt' => 'export function Badge({ tone, children }: { tone: \'ok\' | \'warn\'; children: React.ReactNode }) {'],
            ],
            // These prompts are sized to the composer's 4,000-character cap
            // (~600 words). Promising "a 6-page licence" the user cannot
            // actually paste is a worse starting point than a realistic one.
            'agents' => [
                ['icon' => 'search', 'tone' => 'lavender', 'title' => 'Research a topic', 'sub' => 'Use live web search', 'prompt' => 'Research the current state of solid-state batteries for EVs: the leading chemistries being commercialised in 2026, which automakers are using them, and the main remaining limitations. Cite your sources and give a concise, balanced summary.'],
                ['icon' => 'chart', 'tone' => 'blue', 'title' => 'Compare and decide', 'sub' => 'Reason with live facts', 'prompt' => 'Compare the current pricing and feature tiers of three major cloud storage providers for a small team that needs about 5 TB and strong security. Recommend one, with reasons and sources.'],
                ['icon' => 'code', 'tone' => 'green', 'title' => 'Solve a task', 'sub' => 'Combine tools', 'prompt' => 'A train leaves Paris at 09:15 heading to Lyon at 220 km/h, and another leaves Lyon at 09:45 heading to Paris at 180 km/h. The distance is 465 km. At what time do they meet, and how far from Paris? Use your calculator, and show the steps.'],
                ['icon' => 'sparkles', 'tone' => 'peach', 'title' => 'Fact-check a claim', 'sub' => 'Verify with sources', 'prompt' => 'Check whether the claim "the Great Wall of China is visible from space with the naked eye" is true. Find trustworthy sources, state the verdict, and explain the nuance.'],
            ],
            'document' => [
                ['icon' => 'book', 'tone' => 'lavender', 'title' => 'Summarise a clause set', 'sub' => 'Dense text, short answer', 'prompt' => 'Summarise the obligations imposed on the customer below, the liability cap, and the termination conditions, then flag anything unusual. Quote the clause number for each point.\n\n1. Scope. The Provider grants a non-exclusive right to use the Service.\n2. Fees. Fees are due within 30 days of invoice; late amounts accrue interest at 1.5% monthly.\n3. Liability. Aggregate liability is capped at fees paid in the preceding 12 months.\n4. Termination. Either party may terminate for material breach not cured within 15 days.'],
                ['icon' => 'search', 'tone' => 'blue', 'title' => 'Find every fee', 'sub' => 'Quote it verbatim', 'prompt' => 'Find every clause below that imposes a monetary fee, and quote each one verbatim with its clause number. Do not paraphrase.\n\n[Paste the text of the relevant sections]'],
                ['icon' => 'scale', 'tone' => 'green', 'title' => 'Compare two revisions', 'sub' => 'Track what changed', 'prompt' => 'Compare the two data-retention policies below. List substantive changes only, and say whether any change is unfavourable to the data subject.\n\nREVISION A: Data is retained for 24 months after account closure, then deleted within a further 90 days.\n\nREVISION B: Data is retained for 36 months after account closure, then deleted within a further 30 days. Aggregate anonymised statistics may be retained indefinitely.'],
                ['icon' => 'chart', 'tone' => 'peach', 'title' => 'Answer with evidence', 'sub' => 'Quote the supporting sentence', 'prompt' => 'Using only the text below, answer: what is the stated purpose of the data collected, and what is the retention period? Quote the sentence that supports each answer, and say so plainly if the text does not specify one.\n\n[Paste the policy text]'],
            ],
        ];

        $base['suggestions'] = $suggestions[$slug] ?? $suggestions['text'];
        $base['category_choices'] = $all;
        return $base;
    }
}

if (!function_exists('arena_page_script')) {
    /**
     * Arena pages need the same client modules as the text battle plus the
     * media/citation rendering, so they all share one script list.
     *
     * @return list<string>
     */
    function arena_page_script(): array
    {
        return ['assets/app.js', 'assets/feedback.js', 'assets/style-control.js', 'assets/script.js', 'assets/arena-switch.js'];
    }
}

if (!function_exists('arena_skill_toolbar')) {
    /**
     * The one-main-page skill picker. A chip row lists every skill arena, and a
     * JSON payload carries every arena's copy so the client can swap the
     * composer in place without a reload. Every arena page renders the same
     * toolbar, so any arena URL can act as home.
     */
    function arena_skill_toolbar(string $activeSlug): void
    {
        $short = [
            'text' => 'Text', 'code' => 'Code', 'webdev' => 'WebDev',
            'copilot' => 'Copilot', 'vision' => 'Vision', 'search' => 'Search',
            'document' => 'Document', 'image' => 'Image', 'image-edit' => 'Image Edit',
            'video' => 'Video', 'agents' => 'Agents',
        ];
        $copies = [];
        foreach (array_column(arena_registry(), 'slug') as $slug) {
            $copy = arena_copy($slug);
            $copy['maxLen'] = prompt_limit_for_arena($slug);
            $copies[$slug] = $copy;
        }
        $json = json_encode(
            $copies,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
        );

        echo '<nav class="skill-chips" aria-label="Choose a skill">' . "\n";
        foreach (arena_registry() as $arena) {
            $slug = $arena['slug'];
            $label = $short[$slug] ?? $arena['label'];
            $active = $slug === $activeSlug;
            printf(
                "<button type=\"button\" class=\"skill-chip%s\" data-arena=\"%s\" aria-pressed=\"%s\">" .
                "<svg aria-hidden=\"true\"><use href=\"assets/icons.svg#icon-%s\"></use></svg>" .
                "<span>%s</span></button>\n",
                $active ? ' is-active' : '',
                arena_escape($slug),
                $active ? 'true' : 'false',
                arena_escape($arena['icon']),
                arena_escape($label)
            );
        }
        echo "</nav>\n";
        echo '<script type="application/json" id="arena-copies">' . $json . "</script>\n";
    }
}

if (!function_exists('arena_battle_page')) {
    /**
     * Render the composer + battle workspace for one arena.
     */
    function arena_battle_page(string $slug): void
    {
        $arena = arena_get($slug) ?? arena_get('text');
        $slug = (string) $arena['slug'];
        $copy = arena_copy($slug);
        // One source of truth with the server cap (see prompt_limit_for_arena):
        // the composer cannot accept more than api/chat.php will keep.
        $promptMax = prompt_limit_for_arena($slug);
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        arena_skill_toolbar($slug);
        ?>
            <main class="page-content battle-page" id="main-content" data-arena="<?= $e($slug) ?>">
                <section class="battle-landing" id="battle-landing" aria-labelledby="landing-title">
                    <div class="eyebrow"><span></span> Community-powered evaluation</div>
                    <h1 id="landing-title"><?= $e($copy['title']) ?></h1>
                    <p class="landing-copy"><?= $e($copy['lede']) ?></p>

                    <form class="prompt-composer" id="prompt-form">
                        <div class="composer-topline">
                            <label class="category-select<?= $copy['category_locked'] ? ' is-locked' : '' ?>" for="category-select">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-sliders"></use></svg>
                                <select id="category-select" name="category" aria-label="Prompt category"<?= $copy['category_locked'] ? ' disabled' : '' ?>>
                                    <?php foreach ($copy['category_choices'] as $choice): ?>
                                        <option value="<?= $e($choice['value']) ?>"<?= $choice['value'] === $copy['category'] ? ' selected' : '' ?>><?= $e($choice['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <svg class="select-chevron" aria-hidden="true"><use href="assets/icons.svg#icon-chevron-down"></use></svg>
                            </label>
                            <?php if ($copy['category_locked']): ?>
                                <input type="hidden" id="category-locked" value="<?= $e($copy['category']) ?>">
                            <?php endif; ?>
                            <button class="style-toggle" id="style-toggle" type="button" aria-expanded="false" aria-controls="style-panel" hidden>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-sliders"></use></svg>
                                <span id="style-toggle-label">Style</span>
                            </button>
                            <span class="composer-privacy">Anonymous by default</span>
                        </div>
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
                        <?php if ($copy['accept'] !== ''): ?>
                            <div class="attachment-bar" id="attachment-bar" hidden>
                                <ul class="attachment-list" id="attachment-list" aria-label="Attached files"></ul>
                                <label class="attachment-button" for="attachment-input">
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-plus"></use></svg>
                                    <span><?= $e($copy['attachment_label']) ?></span>
                                </label>
                                <input id="attachment-input" type="file" accept="<?= $e($copy['accept']) ?>" multiple hidden>
                            </div>
                        <?php endif; ?>
                        <label class="sr-only" for="prompt-input">Message</label>
                        <textarea id="prompt-input" name="prompt" rows="3" maxlength="<?= $promptMax ?>" placeholder="<?= $e($copy['placeholder']) ?>" autocomplete="off"></textarea>
                        <div class="composer-footer">
                            <p class="composer-hint"><kbd>Ctrl</kbd><span>+</span><kbd>Enter</kbd><span>to send</span></p>
                            <div class="composer-actions">
                                <span class="char-count" id="char-count" data-max="<?= $promptMax ?>">0 / <?= $promptMax ?></span>
                                <button class="send-button" id="send-btn" type="submit" aria-label="Send prompt" disabled>
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up"></use></svg>
                                </button>
                            </div>
                        </div>
                    </form>
                    <div class="practice-toggle-row">
                        <button type="button" class="practice-toggle" id="practice-toggle" aria-pressed="false">
                            <svg aria-hidden="true"><use href="assets/icons.svg#icon-sparkles"></use></svg>
                            <span>Practice offline</span>
                        </button>
                        <p class="practice-toggle-hint" id="practice-hint" role="status" aria-live="polite" hidden>Local demo replies — nothing is recorded and votes are off.</p>
                    </div>
                    <div class="form-message" id="form-message" role="alert" hidden></div>

                    <section class="suggestions" aria-labelledby="suggestions-title">
                        <div class="suggestions-heading">
                            <h2 id="suggestions-title">Try something</h2>
                            <span>Curated prompts</span>
                        </div>
                        <div class="suggestion-grid">
                            <?php foreach ($copy['suggestions'] as $s): ?>
                                <button class="suggestion-card" type="button" data-prompt="<?= $e($s['prompt']) ?>">
                                    <span class="suggestion-icon <?= $e($s['tone']) ?>"><svg aria-hidden="true"><use href="assets/icons.svg#icon-<?= $e($s['icon']) ?>"></use></svg></span>
                                    <span><strong><?= $e($s['title']) ?></strong><small><?= $e($s['sub']) ?></small></span>
                                    <svg class="suggestion-arrow" aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up-right"></use></svg>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <div class="landing-footnote">
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-shield"></use></svg>
                        <p><strong>Your vote matters.</strong> <?= $e($copy['footnote']) ?></p>
                    </div>
                </section>

                <section class="meta-arena" id="meta-arena" aria-labelledby="meta-arena-title">
                    <div class="meta-arena-heading">
                        <div>
                            <h2 id="meta-arena-title">Live arena</h2>
                            <p>Recent battles across every arena, happening right now.</p>
                        </div>
                        <span class="meta-arena-live"><span class="live-dot" aria-hidden="true"></span>Live</span>
                    </div>
                    <div class="meta-arena-feed" id="meta-arena-feed">
                        <p class="meta-arena-empty">Loading recent battles…</p>
                    </div>
                </section>

                <section class="battle-workspace" id="battle-workspace" aria-label="Current battle" hidden>
                    <header class="battle-toolbar">
                        <div>
                            <span class="battle-kicker" id="battle-kicker"><?= $e($copy['kicker']) ?></span>
                            <h1 id="battle-title">Anonymous battle</h1>
                        </div>
                        <div class="battle-toolbar-actions">
                            <span class="category-pill" id="battle-category"><?= $e(ucfirst($copy['category'])) ?></span>
                            <span class="practice-badge" id="practice-badge" hidden>Practice</span>
                            <button class="button button-secondary" id="new-battle-btn" type="button">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-plus"></use></svg>
                                New battle
                            </button>
                        </div>
                    </header>

                    <div class="battle-notice" role="status" aria-live="polite" id="battle-status" hidden>
                        <span class="status-spinner" aria-hidden="true"></span>
                        <span id="battle-status-text">Two models are thinking…</span>
                    </div>

                    <div class="battle-turns" id="battle-turns"></div>

                    <section class="followup-section" id="followup-section" aria-labelledby="followup-title">
                        <div class="followup-heading">
                            <div>
                                <h2 id="followup-title">Continue the conversation</h2>
                                <p>Ask a follow-up before casting your final vote.</p>
                            </div>
                            <span id="turn-count">Turn 1</span>
                        </div>
                        <form class="followup-composer" id="followup-form">
                            <label class="sr-only" for="followup-input">Follow-up message</label>
                            <textarea id="followup-input" rows="2" maxlength="<?= $promptMax ?>" placeholder="Ask a follow-up…"></textarea>
                            <button class="button button-primary" id="followup-send" type="submit" disabled>
                                <span>Send</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-arrow-up"></use></svg>
                            </button>
                        </form>
                    </section>

                    <section class="vote-panel" id="vote-panel" aria-labelledby="vote-title" hidden>
                        <div class="vote-heading">
                            <div>
                                <span class="vote-overline">Final vote</span>
                                <h2 id="vote-title">Which response was better?</h2>
                            </div>
                            <p>Vote anonymously. Model identities will be revealed afterward.</p>
                        </div>
                        <div class="vote-grid">
                            <button class="vote-button" type="button" data-vote="a">
                                <span class="vote-choice">A</span>
                                <span><strong>A is better</strong><small>Clearer and more helpful</small></span>
                                <span class="keyboard-hint">1</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                            <button class="vote-button" type="button" data-vote="tie">
                                <span class="vote-choice"><svg aria-hidden="true"><use href="assets/icons.svg#icon-equal"></use></svg></span>
                                <span><strong>It’s a tie</strong><small>Both responses are equally good</small></span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                            <button class="vote-button" type="button" data-vote="b">
                                <span class="vote-choice">B</span>
                                <span><strong>B is better</strong><small>Clearer and more helpful</small></span>
                                <span class="keyboard-hint">3</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                            <button class="vote-button vote-both-bad" type="button" data-vote="both_bad">
                                <span class="vote-choice"><svg aria-hidden="true"><use href="assets/icons.svg#icon-alert"></use></svg></span>
                                <span><strong>Both are bad</strong><small>Neither response is useful</small></span>
                                <span class="keyboard-hint">4</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-right"></use></svg>
                            </button>
                        </div>
                        <div class="form-message vote-message" id="vote-message" role="alert" hidden></div>
                    </section>

                    <section class="vote-result" id="vote-result" aria-labelledby="result-title" hidden>
                        <div class="result-icon"><svg aria-hidden="true"><use href="assets/icons.svg#icon-check"></use></svg></div>
                        <div>
                            <span class="vote-overline">Vote recorded</span>
                            <h2 id="result-title">Thanks for shaping the leaderboard</h2>
                            <p id="result-summary"></p>
                        </div>
                        <div class="rating-results" id="rating-results"></div>
                        <div class="result-actions">
                            <button class="button button-primary" id="result-new-battle" type="button">Start a new battle</button>
                            <span class="result-share" id="result-share" hidden>
                                <a class="button button-secondary" id="result-share-link" href="#">Share this battle</a>
                                <button class="button button-secondary" id="result-share-copy" type="button">Copy link</button>
                            </span>
                        </div>
                        <div class="feedback" id="feedback" hidden>
                            <button class="feedback-toggle" id="feedback-toggle" type="button" aria-expanded="false" aria-controls="feedback-panel">
                                <span id="feedback-question">Why did you pick that one?</span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-down"></use></svg>
                            </button>
                            <div class="feedback-panel" id="feedback-panel" hidden>
                                <p class="feedback-hint">Optional. This never changes a model’s rating — it only helps us understand the votes.</p>
                                <div class="feedback-options" id="feedback-options" role="group" aria-labelledby="feedback-question"></div>
                                <div class="feedback-actions">
                                    <span class="feedback-status" id="feedback-status" role="status"></span>
                                    <button class="button button-secondary" id="feedback-save" type="button" disabled>Save</button>
                                </div>
                            </div>
                        </div>
                    </section>
                </section>
            </main>
        <?php
    }
}

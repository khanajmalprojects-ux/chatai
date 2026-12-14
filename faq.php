<?php
/**
 * FAQ — the questions people actually ask about the arena.
 *
 * Content lives in $faq so the markup below stays presentational. The list is
 * rendered server-side rather than fetched, so the page works with JavaScript
 * disabled and the questions are in the HTML for search engines.
 */
require_once __DIR__ . '/includes/shell.php';

$pageTitle = 'FAQ · chataiopensource.com';
$pageDescription = 'How anonymous model comparison, voting, ratings and style controls work.';

/** @var array<int,array{group:string,items:array<int,array{q:string,a:string}>}> */
$faq = [
    [
        'group' => 'Basics',
        'items' => [
            [
                'q' => 'What is this?',
                'a' => 'A public, anonymous way to compare language models. You send one prompt, two models answer it, you pick the better answer, and that vote feeds a public rating table. Neither model knows which one it is while you are deciding, and neither model knows it is competing.',
            ],
            [
                'q' => 'Why are the models anonymous?',
                'a' => 'Because a name changes your judgement. If you knew you were reading GPT versus Llama, part of your vote would be your prior opinion of the brand. Identities are revealed only after you have voted, so the rating reflects the answer you actually read.',
            ],
            [
                'q' => 'Do I need an account?',
                'a' => 'No. There is no sign-up and no login. Battles are anonymous from the start, and votes are not tied to an identity.',
            ],
            [
                'q' => 'Is it really free and open source?',
                'a' => 'Yes to both. The application is open source, and the ratings it produces are public. If you would rather run your own copy against your own models, the whole thing is a handful of PHP files and a SQLite file.',
            ],
        ],
    ],
    [
        'group' => 'Battles and voting',
        'items' => [
            [
                'q' => 'What can I do with a battle?',
                'a' => 'Keep talking to both models within the same battle. Each side keeps its own conversation history, so side A never sees what side B said. When you are satisfied, vote on the battle as a whole.',
            ],
            [
                'q' => 'Why are there four vote buttons?',
                'a' => 'A, tie, and B are the normal answers. "Both are bad" is the important one: a model that refuses, loops, ignores the prompt or fabricates sources is worse than useless, and a rating system that cannot express that will quietly reward confident nonsense. Choosing "both are bad" excludes the battle from the ratings entirely.',
            ],
            [
                'q' => 'Can I change my vote?',
                'a' => 'No. A vote is recorded once, when you press the button, and the models are revealed immediately afterwards. That is deliberate - a vote you can take back until the answer suits you is not a measurement.',
            ],
            [
                'q' => 'What is the difference between the other modes?',
                'a' => 'Side-by-Side lets you choose both models and shows you their names, but those battles do not count towards ratings. Direct Chat is a normal conversation with one model, also unrated. Only anonymous Battle mode is ranked, because that is the only setup where the comparison is unbiased.',
            ],
        ],
    ],
    [
        'group' => 'Style controls',
        'items' => [
            [
                'q' => 'What does the Style button do?',
                'a' => 'It sets how the models answer, independently of what you ask them. You can pick a preset such as Concise or Explain Like I\'m Five, add your own instruction, and set the temperature.',
            ],
            [
                'q' => 'Do both models get the same style?',
                'a' => 'Yes, always. Both sides of a battle run under identical settings, otherwise you would be comparing a carefully-written answer against a careless one and calling it a model difference.',
            ],
            [
                'q' => 'What does temperature actually change?',
                'a' => 'How much randomness the model is allowed when picking each next word. Low temperature gives focused, repeatable answers. High temperature gives looser, more inventive ones, and is more likely to wander off the point. It is worth setting explicitly when you care about consistency, such as for code.',
            ],
            [
                'q' => 'Does the style affect my vote?',
                'a' => 'It is recorded alongside the battle so a result can be reproduced later, but it never changes how a vote is counted. Style and rating are kept separate.',
            ],
        ],
    ],
    [
        'group' => 'Ratings',
        'items' => [
            [
                'q' => 'How are models rated?',
                'a' => 'With an Elo-style rating, the same system used in competitive chess. After each vote the winner gains points and the loser loses points, scaled by how close the two models were rated beforehand. A model that beats a much stronger model gains more than one that beats a weak one. Every model starts at 1000.',
            ],
            [
                'q' => 'Why do the ratings keep moving?',
                'a' => 'Every vote nudges the ratings, so a model with a lot of traffic settles towards its true strength while a quiet model drifts. Early rankings are noisy. A handful of votes is an anecdote, not a measurement.',
            ],
            [
                'q' => 'Does the "why did you pick that one" step matter?',
                'a' => 'It is optional and it never affects a rating. It exists so the dataset can record *why* a comparison went the way it did - more accurate, more helpful, cut off mid-sentence - which is what makes the votes useful for research rather than just for a ranking.',
            ],
            [
                'q' => 'Can I game the ratings?',
                'a' => 'It is worth being honest about this: the ratings are only as good as the votes behind them, and anyone can vote. What mitigates it is volume plus the anonymity of the models, and the fact that a model that wins by being confidently wrong stops winning once people notice. Treat a leaderboard as a rough signal, not a verdict.',
            ],
        ],
    ],
    [
        'group' => 'Running your own copy',
        'items' => [
            [
                'q' => 'What do I need to run it?',
                'a' => 'PHP 8 with cURL, and a SQLite database. There is no build step, no package manager and no framework. Load schema.sql into a fresh database, add API keys to .env, and serve the directory with any web server.',
            ],
            [
                'q' => 'Do I need API keys?',
                'a' => 'Only for the models you actually want to call. Three local demo models ship with the app and need no key at all, which is enough to exercise the whole battle, vote and rating flow before you spend anything.',
            ],
            [
                'q' => 'What happened to my data when I upgraded the schema?',
                'a' => 'Run php migrate.php. It applies only the migrations that have not run yet, records what it applied, and is safe to run repeatedly. Back up database.db first, as with any database change.',
            ],
        ],
    ],
];
?><?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/app.js'], 'faq', '', true); ?>
<?php arena_sidebar('faq'); ?>

<?php
$faqLd = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => []];
foreach ($faq as $section) {
    foreach ($section['items'] as $item) {
        $faqLd['mainEntity'][] = [
            '@type' => 'Question',
            'name' => $item['q'],
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['a']],
        ];
    }
}
?>
<script type="application/ld+json" nonce="<?= csp_nonce() ?>"><?= json_encode($faqLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>

<main class="page-content doc-page" id="main-content">
    <div class="page-width narrow">
        <header class="page-hero compact">
            <p class="page-eyebrow">FAQ</p>
            <h1>Frequently asked questions</h1>
            <p class="page-lede">Everything below is the short version. If something is still unclear, the <a href="how-it-works.php">how it works</a> page has the detail.</p>
        </header>

        <nav class="doc-toc" aria-label="On this page">
            <p class="doc-toc-label">On this page</p>
            <ul>
                <?php foreach ($faq as $section): ?>
                    <li>
                        <a href="#<?= arena_escape(strtolower(preg_replace('/[^a-z0-9]+/i', '-', $section['group']))) ?>"><?= arena_escape($section['group']) ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>

        <?php foreach ($faq as $section):
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $section['group'])); ?>
            <section class="doc-section" aria-labelledby="<?= arena_escape($slug) ?>">
                <h2 id="<?= arena_escape($slug) ?>"><?= arena_escape($section['group']) ?></h2>
                <div class="faq-list">
                    <?php foreach ($section['items'] as $item): ?>
                        <details class="faq-item">
                            <summary>
                                <span><?= arena_escape($item['q']) ?></span>
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-chevron-down"></use></svg>
                            </summary>
                            <div class="faq-answer"><p><?= arena_escape($item['a']) ?></p></div>
                        </details>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>

        <footer class="doc-footer">
            <p>Still stuck? <a href="how-it-works.php">Read how it works</a>, or <a href="about.php">about this project</a>.</p>
        </footer>
    </div>
</main>

<?php arena_foot(); ?>

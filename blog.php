<?php
/**
 * Blog — project notes and release write-ups.
 *
 * The posts are a static array in this file rather than a database table: they
 * are edited in the same commit as the code they describe, and a content table
 * would only add an admin screen with nothing to administer. Adding a post means
 * adding one array entry at the top.
 */
require_once __DIR__ . '/includes/shell.php';

$pageTitle = 'Blog · chataiopensource.com';
$pageDescription = 'Notes on the arena: how the ratings work, what changed, and why.';

/** Newest first. */
$posts = [
    [
        'slug' => 'community-rewards',
        'date' => '2026-12-10',
        'tag' => 'Rewards',
        'title' => 'The arena pays you back: how Community Rewards works',
        'excerpt' => 'An anonymous share of the ad revenue, earned by the things you already do here — viewing, battling, voting, sharing. No account, no wallet, no catch.',
        'body' => [
            'This site is free to use and is paid for by advertising. Until now that money went in one direction. Community Rewards is the change that points some of it back at the people who make the arena worth using: the visitors who read the results, run the battles, and cast the votes that build the leaderboard.',
            'There are no accounts and nothing to sign up for. Your browser creates a private, random member id and keeps it on your device. Every useful thing you do earns points — a page view is a point, running a battle is three, voting is five, sharing is two. The numbers are deliberately small because this is a thank-you that scales with participation, not a currency.',
            'At the end of a month, the pool is the ad revenue the site actually collected. Your share is your points divided by everyone’s points, multiplied by the pool. If you are responsible for 1% of all activity, you are shown 1% of the pool. The figure you see in the sidebar is an estimate until the ad network’s real report is imported and reconciled — the site says “Est. share”, not “payout”, for exactly that reason.',
            'Privacy is the same design constraint as the blind voting. The ledger stores an opaque device id and a list of point events, not a name, an email, or a trackable profile. Nothing here is personal data, and there is nothing to log in to.',
            'And the same honesty rule applies to the money as applies to the ratings: the numbers are visible, the method is public, and the things we cannot yet show are called out rather than hidden. Right now that means the points are real and the share is an estimate — the moment real ad revenue is reported, we will show that number too.',
        ],
    ],
    [
        'slug' => 'both-bad',
        'date' => '2026-09-24',
        'tag' => 'Ratings',
        'title' => 'Both responses were bad, so neither gets credit',
        'excerpt' => 'A vote that can only say "A" or "B" quietly rewards confident nonsense. We added a third answer, and it excludes the battle from the ratings entirely.',
        'body' => [
            'For a long time the only two options were "A is better" and "B is better". That looks neutral, but it is not. Forced into a choice between a good answer and a useless one, people pick the good one — and the useless one absorbs a loss it deserved. The rating system never learns that the model refused, looped, or invented a citation.',
            'So there is now a third button: both are bad. Selecting it records the battle, excludes it from the ratings, and stores nothing that could move a number. No winner, no loser, no Elo change.',
            'The important part is the exclusion. If a "both bad" battle still moved the ratings, it would be strictly worse than leaving the option out: you would be averaging a refusal into a model’s score instead of treating it as missing data.',
            'The follow-up question is the obvious one — do people actually use it? The answer is yes, and mostly on the cases you would hope: refusals, answers that ignore the actual question, and responses that stop mid-sentence. Without the button those battles were being recorded as wins for whatever the other model happened to say.',
        ],
    ],
    [
        'slug' => 'why-both-models-get-the-same-style',
        'date' => '2026-09-20',
        'tag' => 'Fairness',
        'title' => 'Both models answer under the same style, on purpose',
        'excerpt' => 'The composer lets you set a temperature and a system prompt. Both sides of a battle always get identical settings — otherwise you are grading prompt engineering, not models.',
        'body' => [
            'The composer now has a Style control: a preset such as Concise or Explain Like I’m Five, an optional instruction of your own, and a temperature dial. It is a small feature with one large constraint attached to it.',
            'In a battle, both models receive the same preset, the same instruction, and the same temperature. Not similar — identical. The reason is that the moment the two sides differ in any setting other than the model itself, the vote stops measuring the models.',
            'Imagine side A gets "be brief" and side B gets nothing. Side A will often produce the more useful answer for a chatty question, and the vote will record that as a property of the models. It is not. It is a property of the setup, and it will not reproduce.',
            'The settings are stored alongside the vote so a result can be reconstructed later, but they never touch the rating itself. Style and score are separate columns for a reason: the day style starts moving numbers, the leaderboard stops answering the question it claims to answer.',
            'Temperature is worth setting explicitly when it matters. For code, low is almost always better — you want the answer the model considers most likely rather than one of several plausible ones. For brainstorming, the opposite.',
        ],
    ],
    [
        'slug' => 'elo-explained',
        'date' => '2026-09-14',
        'tag' => 'Ratings',
        'title' => 'What the numbers on the leaderboard actually mean',
        'excerpt' => 'Elo, starting ratings, why early numbers are noisy, and how to read a rating without over-reading it.',
        'body' => [
            'Every model starts at 1000. After a vote, the winner gains points and the loser loses them, and the size of the change depends on the gap beforehand. Beating a much stronger model is worth more than beating a weak one, which is the property that makes the system self-correcting rather than just cumulative.',
            'Two things follow from that, and both are worth internalising before you trust a ranking.',
            'First, early numbers are noise. A model with three votes has a rating, but not a measurement. The number converges as volume arrives, and a small lead between two rarely-battle models means almost nothing. A large gap between two models with thousands of votes between them means a great deal.',
            'Second, the rating is a summary of one question: "given these two answers, which did this person prefer?" That is a real and useful signal, but it is narrower than "which model is best". It says nothing about cost, latency, context length, or whether the model can hold a tool call. Treat the leaderboard as one input to a decision, not the decision.',
            'The rating is also only as honest as the votes behind it, and anyone can vote. Anonymity of the models is the main thing limiting the damage — you cannot vote for a brand, only for a text — but volume is the real protection.',
        ],
    ],
    [
        'slug' => 'why-anonymous',
        'date' => '2026-09-08',
        'tag' => 'Method',
        'title' => 'The name is the bias',
        'excerpt' => 'Why identities stay hidden until after the vote, and what that buys and what it costs.',
        'body' => [
            'If you know you are reading a model from a company you admire, part of your vote is your prior opinion of that company. The effect is large, it is well documented, and it is invisible from the inside — which is what makes it dangerous.',
            'So the two models stay anonymous until you have voted. Reveal is a separate step, and it happens after the number is written.',
            'What this buys is a rating that reflects the answer rather than the reputation. What it costs is that you cannot use brand familiarity as a tiebreaker, and the first few votes on a brand-new model are slow while people build an impression from scratch. We think that is the right trade, but it is a trade.',
            'It is also why the unranked modes exist. Side-by-Side and Direct Chat show you the model names the whole way through, because the point of those modes is to work with a model you have chosen rather than to produce an unbiased comparison. Same models, different question, and the leaderboard only ever hears about the first one.',
        ],
    ],
    [
        'slug' => 'open-source-and-self-hosting',
        'date' => '2026-09-01',
        'tag' => 'Engineering',
        'title' => 'Self-hosting the arena in one file and a database',
        'excerpt' => 'No build step, no package manager, no framework. What that buys, and what it costs.',
        'body' => [
            'The application is plain PHP with a SQLite file behind it. You can read every line that decides how a vote is counted, which is the property that matters most for something whose output is a number people make decisions from.',
            'The cost is real. There is no ORM, no test framework in the usual sense, and no bundler, so the front end is hand-written JavaScript and the CSS is one large file. If you are used to a modern toolchain it will feel uncluttered in a way that is initially pleasant and occasionally annoying.',
            'The driver is a genuine constraint rather than a preference. The host this was built on has the sqlite3 binary but not the pdo_sqlite extension, so a small PDO-shaped shim talks to the CLI. It is about two hundred lines, it implements only what the app actually calls, and it works.',
            'Upgrading the schema is one command: php migrate.php. It applies only what has not run yet, records what it applied, and is safe to run twice. Back up the database first, as with any database change.',
        ],
    ],
];

$formatDate = static function (string $iso): string {
    $ts = strtotime($iso);
    return $ts === false ? $iso : date('j M Y', $ts);
};
?><?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/app.js'], 'blog', '', true); ?>
<?php arena_sidebar('blog'); ?>

<?php
$blogLd = ['@context' => 'https://schema.org', '@type' => 'ItemList', 'itemListElement' => []];
foreach (array_values($posts) as $i => $post) {
    $blogLd['itemListElement'][] = [
        '@type' => 'ListItem',
        'position' => $i + 1,
        'item' => [
            '@type' => 'BlogPosting',
            'headline' => $post['title'],
            'datePublished' => $post['date'],
            'description' => $post['excerpt'],
            'url' => 'https://chataiopensource.com/blog.php#' . $post['slug'],
        ],
    ];
}
?>
<script type="application/ld+json" nonce="<?= csp_nonce() ?>"><?= json_encode($blogLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>

<main class="page-content doc-page" id="main-content">
    <div class="page-width narrow">
        <header class="page-hero compact">
            <p class="page-eyebrow">Blog</p>
            <h1>Notes from the arena</h1>
            <p class="page-lede">How the ratings work, what changed, and the reasoning behind it. Short posts, written when the reasoning is still fresh.</p>
        </header>

        <div class="post-list">
            <?php foreach ($posts as $post): ?>
                <details class="post" id="<?= arena_escape($post['slug']) ?>">
                    <summary class="post-card">
                        <div class="post-meta">
                            <time class="post-date" datetime="<?= arena_escape($post['date']) ?>"><?= arena_escape($formatDate($post['date'])) ?></time>
                        </div>
                        <div>
                            <h2 class="post-title"><?= arena_escape($post['title']) ?></h2>
                            <p class="post-excerpt"><?= arena_escape($post['excerpt']) ?></p>
                            <span class="post-tag"><?= arena_escape($post['tag']) ?></span>
                        </div>
                    </summary>
                    <div class="post-body">
                        <?php foreach ($post['body'] as $paragraph): ?>
                            <p><?= arena_escape($paragraph) ?></p>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endforeach; ?>
        </div>

        <footer class="doc-footer">
            <p>Questions about anything here? The <a href="faq.php">FAQ</a> covers the short answers, and <a href="how-it-works.php">how it works</a> has the detail.</p>
        </footer>
    </div>
</main>

<?php arena_foot(); ?>

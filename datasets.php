<?php
/**
 * Datasets — what the arena collects, and how to get it out.
 *
 * Unlike the FAQ and blog pages, this one reads the live database: the counts
 * and the category breakdown are the real numbers for this deployment, not
 * placeholder text. It degrades to zeroes when the database is unreachable, so
 * the page still renders.
 */
require_once __DIR__ . '/includes/shell.php';
// Safe to require from a page: the connection is lazy and only published for API
// requests, so a missing database leaves this file free to render zeroes.
require_once __DIR__ . '/includes/db.php';

$pageTitle = 'Datasets · chataiopensource.com';
$pageDescription = 'What the arena records, what it deliberately does not, and how to export it.';

/**
 * Whether the schema is actually there, as opposed to merely the file.
 *
 * db_is_ready() covers both the connection and the two tables the page reads, so
 * a database that predates the migration degrades the same way a missing one
 * does instead of throwing on the first query.
 */
$dbReady = db_is_ready();

/**
 * A single scalar, or null when the database is not available.
 *
 * The shim returns everything as strings, so these are cast rather than
 * compared.
 */
$count = static function (string $sql) use ($dbReady): int {
    if (!$dbReady) {
        return 0;
    }
    try {
        $row = db()->query($sql)->fetch();
        return $row === false ? 0 : (int) reset($row);
    } catch (Throwable) {
        return 0;
    }
};

$stats = [
    'battles'    => $count('SELECT COUNT(*) FROM votes'),
    'voted'      => $count('SELECT COUNT(*) FROM votes WHERE winner_id IS NOT NULL OR both_bad = 1'),
    'turns'      => $count('SELECT COUNT(*) FROM battle_turns'),
    'feedback'   => $count('SELECT COUNT(*) FROM vote_feedback'),
    'models'     => $count('SELECT COUNT(*) FROM models'),
    'categories' => $count('SELECT COUNT(*) FROM categories'),
];

/** Per-category vote counts, busiest first. Empty when there is no database. */
$byCategory = [];
if ($dbReady) {
    try {
        $rows = db()->query(
            "SELECT c.label AS label, c.slug AS slug, COUNT(v.id) AS total
               FROM categories c
               LEFT JOIN votes v ON v.category = c.slug
              GROUP BY c.slug
              ORDER BY total DESC, c.sort_order ASC"
        )->fetchAll();
        foreach ($rows as $row) {
            $byCategory[] = [
                'label' => (string) $row['label'],
                'slug'  => (string) $row['slug'],
                'total' => (int) $row['total'],
            ];
        }
    } catch (Throwable) {
        $byCategory = [];
    }
}

$maxCategory = 0;
foreach ($byCategory as $row) {
    $maxCategory = max($maxCategory, $row['total']);
}

/**
 * How each stored field may be used. The point of the page is as much the
 * "never" column as the "what" one.
 */
$fields = [
    ['Field', 'What it holds', 'Contains anything identifying you?'],
    ['prompt', 'The text you sent, cleaned and truncated.', 'No'],
    ['response_a / response_b', 'Both model replies, in full.', 'No'],
    ['model_a_id / model_b_id', 'Which models answered. Hidden from you until after you vote.', 'No'],
    ['winner_id', 'Which side you chose, or null for a tie.', 'No'],
    ['both_bad', '1 when you flagged both responses as unusable.', 'No'],
    ['category', 'The prompt category, from a fixed list.', 'No'],
    ['temperature / max_tokens', 'The sampling settings the battle ran under.', 'No'],
    ['style_preset / style_prompt', 'The style you chose. Your own words, so treat it as yours.', 'Yes, if you typed it'],
    ['client_ip', 'Your IP address at the time of the vote. Truncated to 45 characters.', 'Yes'],
    ['vote_feedback', 'Why you picked that side, from a fixed list of reasons.', 'No'],
];

$excluded = [
    'No accounts, no login, no email address.',
    // Kept precise on purpose. The application sets no cookies of its own, but
    // the read-only reference pages do carry a third-party ad tag, so claiming
    // "no third-party analytics" outright would be false. The scoping below is
    // checkable, and it is the part that actually matters: nothing third-party
    // ever runs where a model response or a vote is on screen.
    'The application sets no cookies of its own and runs no analytics. The reference pages (this one, blog, FAQ, About, leaderboard) load a third-party ad tag; the battle, comparison, direct chat, shared battle and admin pages load no third-party JavaScript at all.',
    'No prompt is shared with anyone for any purpose other than calling the two models.',
    'The model provider does receive your prompt and the conversation history, because that is what answering it requires.',
];
?><?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/app.js'], 'datasets', '', true); ?>
<?php arena_sidebar('datasets'); ?>

<main class="page-content doc-page" id="main-content">
    <div class="page-width narrow">
        <header class="page-hero compact">
            <p class="page-eyebrow">Datasets</p>
            <h1>What the arena records</h1>
            <p class="page-lede">Anonymous comparisons are only useful as data if you know exactly what was kept. Here is the full list, including the two fields that can contain something you wrote or something about you.</p>
        </header>

        <section class="doc-section" aria-labelledby="dataset-now">
            <h2 id="dataset-now">This deployment right now</h2>
            <div class="stats-grid">
                <div class="stat-card">
                    <span class="stat-value"><?= arena_escape((string) $stats['battles']) ?></span>
                    <span class="stat-label">Battles started</span>
                </div>
                <div class="stat-card">
                    <span class="stat-value"><?= arena_escape((string) $stats['voted']) ?></span>
                    <span class="stat-label">Votes recorded</span>
                </div>
                <div class="stat-card">
                    <span class="stat-value"><?= arena_escape((string) $stats['turns']) ?></span>
                    <span class="stat-label">Conversation turns</span>
                </div>
                <div class="stat-card">
                    <span class="stat-value"><?= arena_escape((string) $stats['models']) ?></span>
                    <span class="stat-label">Models competing</span>
                </div>
            </div>
            <p class="doc-note">
                <?php if ($dbReady): ?>
                    <strong><?= arena_escape((string) $stats['feedback']) ?></strong> feedback
                    reason<?= $stats['feedback'] === 1 ? '' : 's' ?> recorded across
                    <strong><?= arena_escape((string) $stats['categories']) ?></strong> prompt categories.
                <?php else: ?>
                    Counts are unavailable because the arena's database cannot be read right now.
                <?php endif; ?>
            </p>
        </section>

        <section class="doc-section" aria-labelledby="dataset-where">
            <h2 id="dataset-where">Where the battles went</h2>
            <?php if (!$dbReady): ?>
                <p class="doc-note">The database is not available, so there is nothing to break down. The rest of this page still describes exactly what a working arena stores.</p>
            <?php elseif ($maxCategory === 0): ?>
                <p class="doc-note">No votes recorded yet, so there is nothing to break down.</p>
            <?php else: ?>
                <ul class="bar-list">
                    <?php foreach ($byCategory as $row):
                        $pct = $maxCategory > 0 ? round(($row['total'] / $maxCategory) * 100) : 0; ?>
                        <li class="bar-row">
                            <span class="bar-label"><?= arena_escape($row['label']) ?></span>
                            <span class="bar-track">
                                <span class="bar-fill" style="width: <?= $pct ?>%"></span>
                            </span>
                            <span class="bar-value"><?= arena_escape((string) $row['total']) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="doc-section" aria-labelledby="dataset-fields">
            <h2 id="dataset-fields">Every field, one by one</h2>
            <div class="table-scroll">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th scope="col">Field</th>
                            <th scope="col">What it holds</th>
                            <th scope="col">Can identify you?</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($fields as [$name, $holds, $identifies]): ?>
                            <tr>
                                <th scope="row"><code><?= arena_escape($name) ?></code></th>
                                <td><?= arena_escape($holds) ?></td>
                                <td>
                                    <?php if ($identifies === 'No'): ?>
                                        <span class="pill pill-safe">No</span>
                                    <?php else: ?>
                                        <span class="pill pill-warn"><?= arena_escape($identifies) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="doc-section" aria-labelledby="dataset-not">
            <h2 id="dataset-not">What is never collected</h2>
            <ul class="doc-list">
                <?php foreach ($excluded as $item): ?>
                    <li><?= arena_escape($item) ?></li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section class="doc-section" aria-labelledby="dataset-export">
            <h2 id="dataset-export">Getting the data out</h2>
            <p>Everything lives in one SQLite file, so an export is a file copy. Stop the web server first, or copy the file and the <code>-wal</code> and <code>-shm</code> files beside it.</p>
            <pre class="code-block"><code># a consistent snapshot
sqlite3 database.db ".backup 'arena-snapshot.db'

# or the schema and rows as SQL
sqlite3 database.db .dump &gt; arena.sql

# just the votes
sqlite3 -header -csv database.db \
  "SELECT id, model_a_id, model_b_id, winner_id, both_bad, category, temperature, voted_at FROM votes"</code></pre>
            <p class="doc-note">To drop everything and start over, delete <code>database.db</code> and reload <code>schema.sql</code>. To upgrade an existing database instead, run <code>php migrate.php</code>.</p>
        </section>

        <footer class="doc-footer">
            <p>Questions about how any of this is used? The <a href="faq.php">FAQ</a> covers voting and ratings, and <a href="about.php">about</a> covers the project itself.</p>
        </footer>
    </div>
</main>

<?php arena_foot(); ?>

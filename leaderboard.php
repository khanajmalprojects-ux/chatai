<?php
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/monetize.php';

// Structured data (Schema.org) so search engines can understand the ratings
// page. ItemList of the top models with their Elo ratings; the actual roster is
// loaded client-side, so we emit a concise head-of-list here for crawlers.
$structuredData = [
    '@context' => 'https://schema.org',
    '@type' => 'ItemList',
    'name' => 'chataiopensource AI model leaderboard',
    'itemListElement' => [],
];
$serverRows = '';
try {
    require_once __DIR__ . '/includes/db.php';
    $pdo = get_db();
    $stmt = $pdo->query('SELECT name, provider, elo_rating FROM models WHERE active = 1 ORDER BY elo_rating DESC LIMIT 20');
    $topModels = $stmt === false ? [] : $stmt->fetchAll();
    foreach (array_values($topModels) as $i => $row) {
        $serverRows .= '<tr>'
            . '<td class="select-column"></td>'
            . '<td>' . ($i + 1) . '</td>'
            . '<td><span class="model-name">' . arena_escape((string) $row['name']) . '</span>'
            . '<span class="model-provider">' . arena_escape((string) ($row['provider'] ?? '')) . '</span></td>'
            . '<td class="numeric">' . number_format((float) $row['elo_rating'], 0) . '</td>'
            . '<td class="numeric">–</td>'
            . '<td class="numeric">–</td>'
            . '<td class="numeric">–</td>'
            . '<td class="numeric">–</td>'
            . '<td>–</td>'
            . '</tr>';
    }
    foreach (array_values($topModels) as $i => $row) {
        $structuredData['itemListElement'][] = [
            '@type' => 'ListItem',
            'position' => $i + 1,
            'item' => [
                '@type' => 'Product',
                'name' => (string) $row['name'],
                'brand' => ['@type' => 'Brand', 'name' => (string) ($row['provider'] ?? '')],
                'aggregateRating' => [
                    '@type' => 'AggregateRating',
                    'ratingValue' => (float) $row['elo_rating'],
                    'bestRating' => 3000,
                    'worstRating' => 100,
                ],
            ],
        ];
    }
} catch (Throwable $e) {
    // Leave the JSON-LD without items rather than failing the page.
    $structuredData['itemListElement'] = [];
}
arena_head(
    'Leaderboard · chataiopensource.com',
    'Community ratings for text models competing in the open-source chataiopensource.com.',
    'page-battle',
    ['assets/app.js', 'assets/leaderboard.js'],
    'leaderboard',
    '',
    true
);
arena_sidebar('leaderboard');
?>
            <script type="application/ld+json" nonce="<?= csp_nonce() ?>"><?= json_encode($structuredData, JSON_UNESCAPED_SLASHES) ?></script>
            <main class="page-content leaderboard-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-scale"></use></svg>Community evaluation</p>
                        <h1>Leaderboard</h1>
                        <p>Ratings are updated after every vote. Models stay anonymous until you decide, and “both bad” votes are excluded from the ratings.</p>
                    </header>

                    <div class="page-tabs" role="tablist" aria-label="Leaderboard arena">
                        <button class="page-tab is-active" type="button" role="tab" aria-selected="true" data-arena="text">Text</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="code">Coding</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="webdev">WebDev</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="copilot">Copilot</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="vision">Vision</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="search">Search</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="document">Document</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="image">Image</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="image-edit">Image Edit</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="video">Video</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-arena="agents">Agents</button>
                    </div>

                    <div class="page-tabs page-tabs-sub" role="tablist" aria-label="Leaderboard category">
                        <button class="page-tab is-active" type="button" role="tab" aria-selected="true" data-category="overall">Overall</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-category="coding">Coding</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-category="math">Math</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-category="reasoning">Reasoning</button>
                        <button class="page-tab" type="button" role="tab" aria-selected="false" data-category="creative">Creative</button>
                    </div>

                    <section class="stats-grid" aria-label="Leaderboard summary">
                        <div class="stat-card">
                            <div class="stat-card-header"><span>Models</span><svg aria-hidden="true"><use href="assets/icons.svg#icon-users"></use></svg></div>
                            <strong id="stat-models">—</strong>
                            <small id="stat-models-sub">loading…</small>
                        </div>
                        <div class="stat-card">
                            <div class="stat-card-header"><span>Battles</span><svg aria-hidden="true"><use href="assets/icons.svg#icon-swords"></use></svg></div>
                            <strong id="stat-battles">—</strong>
                            <small>decided votes</small>
                        </div>
                        <div class="stat-card">
                            <div class="stat-card-header"><span>Top rating</span><svg aria-hidden="true"><use href="assets/icons.svg#icon-trophy"></use></svg></div>
                            <strong id="stat-top">—</strong>
                            <small id="stat-top-sub">leader</small>
                        </div>
                        <div class="stat-card">
                            <div class="stat-card-header"><span>Avg. rating</span><svg aria-hidden="true"><use href="assets/icons.svg#icon-trending"></use></svg></div>
                            <strong id="stat-average">—</strong>
                            <small>across all models</small>
                        </div>
                    </section>

                    <?php if (monetize_donate_url() !== '' || monetize_upi_id() !== ''): ?>
                    <section class="content-section supporter-cta">
                        <h2><svg aria-hidden="true"><use href="assets/icons.svg#icon-heart"></use></svg>Keep the arena free</h2>
                        <p>The leaderboard is community-run and open source. A one-time gift keeps it online and ad-light.</p>
                        <div class="supporter-actions">
                            <?php if (monetize_donate_url() !== ''): ?>
                                <a class="button button-primary" href="<?= arena_escape(monetize_donate_url()) ?>" target="_blank" rel="noopener">Donate</a>
                            <?php endif; ?>
                            <?php if (monetize_upi_id() !== ''): ?>
                                <a class="button button-secondary" href="<?= arena_escape(monetize_upi_deep_link()) ?>" target="_blank" rel="noopener">Pay via UPI</a>
                            <?php endif; ?>
                        </div>
                    </section>
                    <?php endif; ?>

                    <section class="leaderboard-card" aria-label="Model ratings">
                        <div class="leaderboard-toolbar">
                            <label class="table-search" for="leaderboard-search">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-search"></use></svg>
                                <input id="leaderboard-search" type="search" placeholder="Filter models or organizations" autocomplete="off">
                            </label>
                            <div class="leaderboard-actions">
                                <button class="button button-secondary" id="compare-selected" type="button" disabled>
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-scale"></use></svg>
                                    Compare selected
                                </button>
                                <p class="leaderboard-meta"><span id="leaderboard-count">Loading ratings…</span></p>
                            </div>
                        </div>
                        <div class="leaderboard-filters">
                            <label class="filter-field" for="filter-license">License
                                <select id="filter-license">
                                    <option value="">All licenses</option>
                                    <option value="apache">Apache</option>
                                    <option value="mit">MIT</option>
                                    <option value="llama">Llama</option>
                                    <option value="proprietary">Proprietary</option>
                                    <option value="open">Open weights</option>
                                </select>
                            </label>
                            <label class="filter-field" for="filter-price">Max input $/1M
                                <select id="filter-price">
                                    <option value="">Any price</option>
                                    <option value="0">Free only</option>
                                    <option value="0.5">≤ $0.50</option>
                                    <option value="2">≤ $2.00</option>
                                    <option value="10">≤ $10.00</option>
                                </select>
                            </label>
                            <label class="filter-field" for="filter-context">Min context
                                <select id="filter-context">
                                    <option value="">Any context</option>
                                    <option value="32000">≥ 32k</option>
                                    <option value="128000">≥ 128k</option>
                                    <option value="1000000">≥ 1M</option>
                                </select>
                            </label>
                            <label class="filter-field" for="rating-view">Rating
                                <select id="rating-view">
                                    <option value="elo">Elo</option>
                                    <option value="bt">Bradley-Terry</option>
                                </select>
                            </label>
                            <label class="filter-field" for="sort-view">Sort
                                <select id="sort-view">
                                    <option value="elo">Top rated</option>
                                    <option value="value">Best value</option>
                                </select>
                            </label>
                        </div>
                        <div class="table-scroll">
                            <table class="data-table">
                                <caption class="sr-only">Model ratings, ordered from highest to lowest</caption>
                                <thead>
                                    <tr>
                                        <th scope="col" class="select-column"><input type="checkbox" id="select-all-models" aria-label="Select all models"></th>
                                        <th scope="col">#</th>
                                        <th scope="col">Model</th>
                                        <th scope="col" class="numeric">Rating</th>
                                        <th scope="col" class="numeric">Votes</th>
                                        <th scope="col" class="numeric">Battles</th>
                                        <th scope="col" class="numeric">Win rate</th>
                                        <th scope="col" class="numeric">Value</th>
                                        <th scope="col">Status</th>
                                    </tr>
                                </thead>
                                <tbody id="leaderboard-rows">
                                    <?= $serverRows !== '' ? $serverRows : '<tr><td colspan="9" class="table-empty">Loading ratings…</td></tr>' ?>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <p class="leaderboard-note">
                        <svg aria-hidden="true"><use href="assets/icons.svg#icon-info"></use></svg>
                        <span>New models start at 1000 Elo and need several battles before the ranking stabilises. Ratings are private to this deployment.</span>
                    </p>
                </div>
            </main>
<?php
arena_foot();

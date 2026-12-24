<?php
require_once __DIR__ . '/includes/shell.php';

// Server-render the model summary for crawlers (no JS) so model names and
// rankings are indexable. Mirrors api/models.php's single-model payload.
$serverModel = null;
$modelId = isset($_GET['id']) && ctype_digit((string) $_GET['id']) ? (int) $_GET['id'] : null;
if ($modelId !== null) {
    try {
        require_once __DIR__ . '/includes/db.php';
        $pdo = get_db();
        $stmt = $pdo->prepare(
            'SELECT id, name, provider, org, license, params, context_length, release_date,
                    elo_rating, bt_rating, wins, losses, ties,
                    input_price_per_1M, output_price_per_1M,
                    affiliate_url, sponsored
               FROM models WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $modelId]);
        $m = $stmt->fetch();
        if ($m !== false) {
            $total = (int) $m['wins'] + (int) $m['losses'] + (int) $m['ties'];
            $rank = 0;
            $totalModels = 0;
            foreach (($pdo->query('SELECT id FROM models ORDER BY elo_rating DESC, name ASC') ?: []) as $r) {
                $totalModels++;
                if ((int) $r['id'] === $modelId) {
                    $rank = $totalModels;
                }
            }
            $pIn = $m['input_price_per_1M'] !== null ? (float) $m['input_price_per_1M'] : null;
            $pOut = $m['output_price_per_1M'] !== null ? (float) $m['output_price_per_1M'] : null;
            $cost = ($pIn !== null && $pOut !== null) ? $pIn + $pOut : null;
            $elo = (float) $m['elo_rating'];
            $value = ($cost !== null && $cost > 0) ? $elo / $cost : null;

            $initials = '';
            foreach (preg_split('/[\s\/_\-]+/', (string) $m['name']) ?: [] as $part) {
                if ($part !== '' && strlen($initials) < 2) {
                    $initials .= strtoupper($part[0]);
                }
            }

            $serverModel = [
                'id' => $modelId,
                'name' => (string) $m['name'],
                'provider' => (string) $m['provider'],
                'org' => (string) ($m['org'] ?: $m['provider']),
                'license' => (string) ($m['license'] ?? ''),
                'params' => (string) ($m['params'] ?? ''),
                'context_length' => $m['context_length'] !== null ? (int) $m['context_length'] : null,
                'release_date' => (string) ($m['release_date'] ?? ''),
                'elo' => round($elo, 1),
                'bt' => $m['bt_rating'] !== null ? round((float) $m['bt_rating'], 1) : null,
                'battles' => $total,
                'win_rate' => $total > 0 ? round(((int) $m['wins'] / $total) * 100, 1) : 0.0,
                'value' => $value,
                'rank' => $rank,
                'total_models' => $totalModels,
                'price_in' => $pIn,
                'price_out' => $pOut,
                'initials' => $initials !== '' ? $initials : '?',
                'affiliate_url' => $m['affiliate_url'] !== null ? (string) $m['affiliate_url'] : '',
                'sponsored' => (int) $m['sponsored'] === 1,
            ];
        }
    } catch (Throwable $e) {
        $serverModel = null; // degrade to placeholders if the DB is unavailable
    }
}

$pageTitle = $serverModel !== null
    ? $serverModel['name'] . ' · Elo ' . number_format($serverModel['elo'], 0) . ' — chataiopensource.com'
    : 'Model Details — chataiopensource.com';
$pageDesc = $serverModel !== null
    ? $serverModel['provider'] . ' model "' . $serverModel['name'] . '" — Elo rating ' . number_format($serverModel['elo'], 0) . ', ' . number_format($serverModel['battles']) . ' battles on the chataiopensource.com arena.'
    : 'Detailed information about a specific AI model in the chataiopensource.com.';

arena_head(
    $pageTitle,
    $pageDesc,
    'page-battle',
    ['assets/model.js'],
    'model',
    '',
    true
);
arena_sidebar('model');

$jsonLd = null;
if ($serverModel !== null) {
    $jsonLd = [
        '@context' => 'https://schema.org',
        '@type' => 'Product',
        'name' => $serverModel['name'],
        'brand' => ['@type' => 'Brand', 'name' => $serverModel['provider']],
        'description' => $serverModel['name'] . ' is a ' . $serverModel['provider'] . ' AI model ranked on the chataiopensource.com arena.',
        'aggregateRating' => [
            '@type' => 'AggregateRating',
            'ratingValue' => $serverModel['elo'],
            'bestRating' => 3000,
            'worstRating' => 100,
            'ratingCount' => $serverModel['battles'],
        ],
    ];
}

$modelTitleTxt = $serverModel !== null ? $serverModel['name'] : 'Loading model…';
$modelSubTxt = $serverModel !== null ? 'Detailed information about ' . $serverModel['name'] : 'Detailed information and performance metrics';
$eloTxt = $serverModel !== null
    ? number_format($serverModel['elo'], 0) . ($serverModel['bt'] !== null ? ' · BT ' . number_format($serverModel['bt'], 0) : '')
    : '—';
$valueTxt = $serverModel !== null && $serverModel['value'] !== null
    ? ($serverModel['value'] >= 1000 ? number_format($serverModel['value'], 0) : number_format($serverModel['value'], 1))
    : '—';
?>
            <?php if ($jsonLd !== null): ?>
            <script type="application/ld+json" nonce="<?= csp_nonce() ?>"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES) ?></script>
            <?php endif; ?>
            <main class="page-content model-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-sparkles"></use></svg>Model profile</p>
                        <h1 id="model-title"><?= arena_escape($modelTitleTxt) ?></h1>
                        <p id="model-subtitle"><?= arena_escape($modelSubTxt) ?></p>
                    </header>

                    <section class="model-overview" aria-label="Model overview">
                        <div class="model-header-card">
                            <div class="model-identity-large">
                                <div class="model-avatar" id="model-avatar"><?= empty($serverModel) ? '?' : arena_escape($serverModel['initials']) ?></div>
                                <div>
                                    <h2 id="model-name"><?= empty($serverModel) ? 'Model Name' : arena_escape($serverModel['name']) ?></h2>
                                    <p id="model-provider"><?= empty($serverModel) ? 'Provider' : arena_escape($serverModel['provider']) ?></p>
                                </div>
                            </div>
                            <div class="model-quick-stats">
                                <div class="quick-stat">
                                    <span class="stat-label">Elo Rating</span>
                                    <strong id="model-elo"><?= arena_escape($eloTxt) ?></strong>
                                </div>
                                <div class="quick-stat">
                                    <span class="stat-label">Battles</span>
                                    <strong id="model-battles"><?= empty($serverModel) ? '—' : number_format($serverModel['battles']) ?></strong>
                                </div>
                                <div class="quick-stat">
                                    <span class="stat-label">Win Rate</span>
                                    <strong id="model-winrate"><?= empty($serverModel) ? '—' : number_format($serverModel['win_rate'], 1) . '%' ?></strong>
                                </div>
                                <div class="quick-stat">
                                    <span class="stat-label">Value</span>
                                    <strong id="model-value" class="value-dial" title="Elo rating per blended $/1M tokens (input + output)"><?= arena_escape($valueTxt) ?></strong>
                                </div>
                            </div>
                        </div>

                        <div class="model-actions">
                            <button class="button button-primary" id="model-battle-btn">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-swords"></use></svg>
                                Battle this model
                            </button>
                            <button class="button button-secondary" id="model-direct-btn">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-message"></use></svg>
                                Direct chat
                            </button>
                            <button class="button button-secondary" id="model-compare-btn">
                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-scale"></use></svg>
                                Compare
                            </button>
                            <?php if (!empty($serverModel['affiliate_url'])): ?>
                                <a class="button button-secondary" href="<?= arena_escape($serverModel['affiliate_url']) ?>" target="_blank" rel="noopener sponsored">
                                    <svg aria-hidden="true"><use href="assets/icons.svg#icon-external"></use></svg>
                                    Try on <?= arena_escape($serverModel['provider']) ?>
                                </a>
                            <?php endif; ?>
                            <?php if (!empty($serverModel['sponsored'])): ?>
                                <span class="sponsored-badge" title="Sponsored placement">Sponsored</span>
                            <?php endif; ?>
                        </div>
                    </section>

                    <section class="info-grid" aria-label="Model information">
                        <div class="info-card">
                            <h3><svg aria-hidden="true"><use href="assets/icons.svg#icon-info"></use></svg>Technical Details</h3>
                            <dl class="info-list" id="technical-details">
                                <dt>Organization</dt><dd id="model-org">—</dd>
                                <dt>License</dt><dd id="model-license">—</dd>
                                <dt>Parameters</dt><dd id="model-params">—</dd>
                                <dt>Context Length</dt><dd id="model-context">—</dd>
                                <dt>Release Date</dt><dd id="model-release">—</dd>
                            </dl>
                        </div>

                        <div class="info-card">
                            <h3><svg aria-hidden="true"><use href="assets/icons.svg#icon-chart"></use></svg>Performance</h3>
                            <dl class="info-list" id="performance-details">
                                <dt>Wins</dt><dd id="model-wins">—</dd>
                                <dt>Losses</dt><dd id="model-losses">—</dd>
                                <dt>Ties</dt><dd id="model-ties">—</dd>
                                <dt>Total Battles</dt><dd id="model-total">—</dd>
                                <dt>Rank</dt><dd id="model-rank">—</dd>
                            </dl>
                        </div>

                        <div class="info-card">
                            <h3><svg aria-hidden="true"><use href="assets/icons.svg#icon-trending"></use></svg>Pricing &amp; Value</h3>
                            <dl class="info-list" id="pricing-details">
                                <dt>Input $ / 1M tokens</dt><dd id="model-price-in">—</dd>
                                <dt>Output $ / 1M tokens</dt><dd id="model-price-out">—</dd>
                                <dt>Blended cost</dt><dd id="model-cost-blended">—</dd>
                                <dt>Value score</dt><dd id="model-value-score">—</dd>
                            </dl>
                            <p class="info-note">Value = Elo rating ÷ blended cost per 1M tokens. A higher score means more capability per dollar.</p>
                        </div>
                    </section>

                    <section class="category-performance" aria-label="Category performance">
                        <h3><svg aria-hidden="true"><use href="assets/icons.svg#icon-trophy"></use></svg>Performance by Category</h3>
                        <div class="category-stats" id="category-stats">
                            <p class="loading-text">Loading category performance…</p>
                        </div>
                    </section>

                    <section class="recent-battles" aria-label="Recent battles">
                        <div class="section-header">
                            <h3><svg aria-hidden="true"><use href="assets/icons.svg#icon-clock"></use></svg>Recent Battles</h3>
                            <a class="text-link" href="search.php">View all history</a>
                        </div>
                        <div class="battle-list" id="recent-battles">
                            <p class="loading-text">Loading recent battles…</p>
                        </div>
                    </section>
                </div>
            </main>
<?php
arena_foot();
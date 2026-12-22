<?php
require_once __DIR__ . '/includes/shell.php';

// Model listing page: every active model with ≥10 votes is indexable.
// Server-rendered so crawlers see the full list without JS.
require_once __DIR__ . '/includes/db.php';
$pdo = get_db();

$models = $pdo->query(
    'SELECT id, name, provider, org, license, params, context_length, release_date,
            elo_rating, bt_rating, wins, losses, ties,
            input_price_per_1M, output_price_per_1M
       FROM models
      WHERE active = 1
        AND (wins + losses + ties) >= 10
      ORDER BY elo_rating DESC, name ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'All Models — chataiopensource.com';
$pageDesc = 'Every AI model ranked on the chataiopensource.com arena, ordered by Elo rating. ' . count($models) . ' models with at least 10 battles.';

arena_head(
    $pageTitle,
    $pageDesc,
    'page-battle',
    [],
    'models',
    '',
    true
);
arena_sidebar('models');
?>
            <main class="page-content models-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-list"></use></svg>Model leaderboard</p>
                        <h1 id="models-title">All Models</h1>
                        <p id="models-subtitle"><?= count($models) ?> models ranked by Elo on the chataiopensource.com arena.</p>
                    </header>

                    <section class="models-list" aria-label="Model list">
                        <table class="models-table">
                            <thead>
                                <tr>
                                    <th>Model</th>
                                    <th>Provider</th>
                                    <th>Elo</th>
                                    <th>BT</th>
                                    <th>Battles</th>
                                    <th>Win rate</th>
                                    <th>License</th>
                                    <th>Context</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($models as $m): ?>
                                    <?php
                                    $total = (int) $m['wins'] + (int) $m['losses'] + (int) $m['ties'];
                                    $winRate = $total > 0 ? round(((int) $m['wins'] / $total) * 100, 1) : 0.0;
                                    $elo = (float) $m['elo_rating'];
                                    $bt = $m['bt_rating'] !== null ? round((float) $m['bt_rating'], 1) : null;
                                    $ctx = $m['context_length'] !== null ? number_format((int) $m['context_length']) : '—';
                                    $pIn = $m['input_price_per_1M'] !== null ? (float) $m['input_price_per_1M'] : null;
                                    $pOut = $m['output_price_per_1M'] !== null ? (float) $m['output_price_per_1M'] : null;
                                    $cost = ($pIn !== null && $pOut !== null) ? $pIn + $pOut : null;
                                    $value = ($cost !== null && $cost > 0) ? $elo / $cost : null;
                                    $valueTxt = $value !== null ? ($value >= 1000 ? number_format($value, 0) : number_format($value, 1)) : '—';
                                    ?>
                                    <tr>
                                        <td>
                                            <a href="model.php?id=<?= (int) $m['id'] ?>"><?= arena_escape((string) $m['name']) ?></a>
                                        </td>
                                        <td><?= arena_escape((string) ($m['org'] ?: $m['provider'])) ?></td>
                                        <td><?= number_format($elo, 0) ?></td>
                                        <td><?= $bt !== null ? number_format($bt, 0) : '—' ?></td>
                                        <td><?= number_format($total) ?></td>
                                        <td><?= number_format($winRate, 1) ?>%</td>
                                        <td><?= arena_escape((string) ($m['license'] ?? '—')) ?></td>
                                        <td><?= $ctx ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                </div>
            </main>
<?php
arena_foot();

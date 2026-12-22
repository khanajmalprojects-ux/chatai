<?php
require_once __DIR__ . '/includes/shell.php';

// Calculator: compare two models side by side on Elo, BT rating, battles,
// win rate, price per 1M tokens, and value score. Server-rendered so crawlers
// see the form and results without JS.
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

$modelA = null;
$modelB = null;
$idA = isset($_GET['a']) && ctype_digit((string) $_GET['a']) ? (int) $_GET['a'] : null;
$idB = isset($_GET['b']) && ctype_digit((string) $_GET['b']) ? (int) $_GET['b'] : null;
if ($idA !== null) {
    foreach ($models as $m) {
        if ((int) $m['id'] === $idA) { $modelA = $m; break; }
    }
}
if ($idB !== null) {
    foreach ($models as $m) {
        if ((int) $m['id'] === $idB) { $modelB = $m; break; }
    }
}

$pageTitle = 'Model Calculator — chataiopensource.com';
$pageDesc = 'Compare two AI models on Elo rating, Bradley-Terry score, battles, win rate, price per 1M tokens, and value score on the chataiopensource.com arena.';

arena_head(
    $pageTitle,
    $pageDesc,
    'page-battle',
    [],
    'calculator',
    '',
    true
);
arena_sidebar('calculator');
?>
            <main class="page-content calculator-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-calculator"></use></svg>Model calculator</p>
                        <h1 id="calc-title">Model Calculator</h1>
                        <p id="calc-subtitle">Compare two ranked models on Elo, Bradley-Terry score, battles, win rate, price per 1M tokens, and value score.</p>
                    </header>

                    <section class="calc-setup" aria-label="Model comparison calculator">
                        <form class="calc-form" id="calc-form">
                            <div class="calc-picker-grid">
                                <label class="calc-picker-field" for="calc-model-a">
                                    <span>Model A</span>
                                    <select id="calc-model-a" name="a">
                                        <option value="">Choose a model…</option>
                                        <?php foreach ($models as $m): ?>
                                            <option value="<?= (int) $m['id'] ?>"<?= $modelA !== null && (int) $m['id'] === (int) $modelA['id'] ? ' selected' : '' ?>><?= arena_escape((string) $m['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label class="calc-picker-field" for="calc-model-b">
                                    <span>Model B</span>
                                    <select id="calc-model-b" name="b">
                                        <option value="">Choose a model…</option>
                                        <?php foreach ($models as $m): ?>
                                            <option value="<?= (int) $m['id'] ?>"<?= $modelB !== null && (int) $m['id'] === (int) $modelB['id'] ? ' selected' : '' ?>><?= arena_escape((string) $m['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                            </div>
                            <div class="calc-actions">
                                <button class="button button-primary" type="submit">Compare</button>
                            </div>
                        </form>
                    </section>

                    <?php if ($modelA !== null || $modelB !== null): ?>
                    <section class="calc-results" aria-label="Comparison results">
                        <h2 id="calc-results-title">Comparison Results</h2>
                        <table class="calc-table">
                            <thead>
                                <tr>
                                    <th>Metric</th>
                                    <th><?= $modelA !== null ? arena_escape((string) $modelA['name']) : 'Model A' ?></th>
                                    <th><?= $modelB !== null ? arena_escape((string) $modelB['name']) : 'Model B' ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $stat = function (array $m): array {
                                    $total = (int) $m['wins'] + (int) $m['losses'] + (int) $m['ties'];
                                    $winRate = $total > 0 ? round(((int) $m['wins'] / $total) * 100, 1) : 0.0;
                                    $elo = (float) $m['elo_rating'];
                                    $bt = $m['bt_rating'] !== null ? round((float) $m['bt_rating'], 1) : null;
                                    $pIn = $m['input_price_per_1M'] !== null ? (float) $m['input_price_per_1M'] : null;
                                    $pOut = $m['output_price_per_1M'] !== null ? (float) $m['output_price_per_1M'] : null;
                                    $cost = ($pIn !== null && $pOut !== null) ? $pIn + $pOut : null;
                                    $value = ($cost !== null && $cost > 0) ? $elo / $cost : null;
                                    return [
                                        'name' => (string) $m['name'],
                                        'provider' => (string) ($m['org'] ?: $m['provider']),
                                        'elo' => number_format($elo, 0),
                                        'bt' => $bt !== null ? number_format($bt, 0) : '—',
                                        'battles' => number_format($total),
                                        'win_rate' => number_format($winRate, 1) . '%',
                                        'price_in' => $pIn !== null ? '$' . number_format($pIn, 2) : '—',
                                        'price_out' => $pOut !== null ? '$' . number_format($pOut, 2) : '—',
                                        'cost' => $cost !== null ? '$' . number_format($cost, 2) : '—',
                                        'value' => $value !== null ? ($value >= 1000 ? number_format($value, 0) : number_format($value, 1)) : '—',
                                    ];
                                };
                                $a = $modelA !== null ? $stat($modelA) : null;
                                $b = $modelB !== null ? $stat($modelB) : null;
                                $rows = [
                                    ['label' => 'Provider', 'a' => $a !== null ? $a['provider'] : '—', 'b' => $b !== null ? $b['provider'] : '—'],
                                    ['label' => 'Elo Rating', 'a' => $a !== null ? $a['elo'] : '—', 'b' => $b !== null ? $b['elo'] : '—'],
                                    ['label' => 'Bradley-Terry', 'a' => $a !== null ? $a['bt'] : '—', 'b' => $b !== null ? $b['bt'] : '—'],
                                    ['label' => 'Battles', 'a' => $a !== null ? $a['battles'] : '—', 'b' => $b !== null ? $b['battles'] : '—'],
                                    ['label' => 'Win Rate', 'a' => $a !== null ? $a['win_rate'] : '—', 'b' => $b !== null ? $b['win_rate'] : '—'],
                                    ['label' => 'Input $ / 1M tokens', 'a' => $a !== null ? $a['price_in'] : '—', 'b' => $b !== null ? $b['price_out'] : '—'],
                                    ['label' => 'Output $ / 1M tokens', 'a' => $a !== null ? $a['price_out'] : '—', 'b' => $b !== null ? $b['price_out'] : '—'],
                                    ['label' => 'Blended Cost', 'a' => $a !== null ? $a['cost'] : '—', 'b' => $b !== null ? $b['cost'] : '—'],
                                    ['label' => 'Value Score', 'a' => $a !== null ? $a['value'] : '—', 'b' => $b !== null ? $b['value'] : '—'],
                                ];
                                foreach ($rows as $row): ?>
                                    <tr>
                                        <td><?= arena_escape($row['label']) ?></td>
                                        <td><?= arena_escape($row['a']) ?></td>
                                        <td><?= arena_escape($row['b']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </section>
                    <?php endif; ?>
                </div>
            </main>
<?php
arena_foot();

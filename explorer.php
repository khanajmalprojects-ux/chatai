<?php
/**
 * Model Explorer — a scatter view of the model roster plotting rating against
 * cost, surfacing the "which model is genuinely the best value" question that a
 * ranked table hides. Pure dependency-free SVG; data comes from api/models.php.
 */
require_once __DIR__ . '/includes/shell.php';
arena_head(
    'Model Explorer · chataiopensource.com',
    'Compare models by rating, cost, and context window.',
    'page-battle',
    ['assets/app.js', 'assets/model-explorer.js'],
    'models',
    '',
    true
);
arena_sidebar('models');
?>
            <main class="page-content explorer-page" id="main-content">
                <div class="page-width">
                    <header class="page-hero">
                        <p class="page-eyebrow"><svg aria-hidden="true"><use href="assets/icons.svg#icon-chart"></use></svg>Model space</p>
                        <h1>Model Explorer</h1>
                        <p>Each dot is a model. The x-axis is cost ($ per 1M input tokens), the y-axis is Elo rating — so the top-left corner is the best quality-per-dollar territory.</p>
                    </header>

                    <section class="explorer-card" aria-label="Model scatter plot">
                        <div class="explorer-toolbar">
                            <div class="explorer-legend" id="explorer-legend"></div>
                            <div class="explorer-actions">
                                <button class="button button-secondary" id="explorer-toggle-log" type="button" aria-pressed="false">Log scale: off</button>
                            </div>
                        </div>
                        <div class="explorer-chart" id="explorer-chart" role="img" aria-label="Scatter plot of model Elo rating versus input price"></div>
                        <p class="explorer-note" id="explorer-note">Loading models…</p>
                    </section>
                </div>
            </main>
<?php arena_foot();

<?php
/**
 * Supporters — hall of fame.
 *
 * Shows every supporter who opted into public attribution, plus a live
 * fund bar. The numbers are server-rendered so the page is fully readable
 * with JavaScript disabled; funding.js (when present) refreshes the bar
 * and the list every few seconds.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/funding.php';
require_once __DIR__ . '/includes/monetize.php';

$pageTitle = 'Supporters · chataiopensource.com';
$pageDescription = 'The people who keep chataiopensource running. Every gift goes straight back into hosting, model costs and development.';

$stats    = funding_stats();
$raisedRs = $stats['raised_paise'] / 100;
$spendUsd = $stats['spend_today_usd'];
$capUsd   = $stats['cap_usd'];
$calls    = $stats['calls_today'];
$count    = $stats['supporters_count'];

// Percent of the daily cap already spent, clamped to 0–100 for the bar.
$capPct = $capUsd > 0 ? min(100, round($spendUsd / $capUsd * 100)) : 0;

// Cap may be 0 (budget unset) — show the raw number, no bar.
$capLabel = $capUsd > 0 ? '$' . number_format($capUsd, 2) : 'no cap set';

try {
    $supporters = funding_supporters_public(200);
} catch (Throwable) {
    $supporters = [];
}

// Build a compact server-rendered list; the JS layer (if any) will hydrate
// and refresh from api/funding_stats.php without a full page reload.
?>
<?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/app.js', 'assets/funding.js'], 'supporters', '', false); ?>
<?php arena_sidebar('support'); ?>

<main class="page-content doc-page" id="main-content">
    <div class="page-width narrow">
        <header class="page-hero compact">
            <p class="page-eyebrow">Supporters</p>
            <h1>Who keeps the arena running</h1>
            <p class="page-lede">
                chataiopensource is free and open source. Every gift below covers
                hosting, model costs and development time directly. No ads, no
                auto-renewing subscriptions — just people who use it and want it to stay up.
                You can also donate $1 on the <a href="support.php">support page</a> to thank the
                developer and get 30 days of unlimited AI as a non-refundable thank-you gift.
            </p>
        </header>

        <section class="content-section fund-bar" id="fund-bar"
                 data-raised="<?= (int) $stats['raised_paise'] ?>"
                 data-spend="<?= round($spendUsd, 2) ?>"
                 data-cap="<?= $capUsd ?>"
                 data-calls="<?= (int) $calls ?>"
                 data-supporters="<?= (int) $count ?>">
            <div class="fund-bar-row">
                <div class="fund-bar-stat">
                    <span class="fund-bar-number" id="fund-raised">₹<?= number_format($raisedRs) ?></span>
                    <span class="fund-bar-label">total raised</span>
                </div>
                <div class="fund-bar-stat">
                    <span class="fund-bar-number" id="fund-spend">$<?= number_format($spendUsd, 2) ?></span>
                    <span class="fund-bar-label">spent today</span>
                </div>
                <div class="fund-bar-stat">
                    <span class="fund-bar-number" id="fund-calls"><?= number_format($calls) ?></span>
                    <span class="fund-bar-label">model calls today</span>
                </div>
                <div class="fund-bar-stat">
                    <span class="fund-bar-number" id="fund-supporters"><?= $count ?></span>
                    <span class="fund-bar-label">supporters</span>
                </div>
            </div>
            <?php if ($capUsd > 0): ?>
                <div class="fund-bar-track" role="progressbar"
                     aria-valuemin="0" aria-valuemax="100"
                     aria-valuenow="<?= $capPct ?>"
                     aria-label="Daily budget usage">
                    <div class="fund-bar-fill" id="fund-fill" style="width: <?= $capPct ?>%"></div>
                </div>
                <p class="fund-bar-cap">
                    <span id="fund-cap-label"><?= $capPct ?>%</span> of the $<?= number_format($capUsd, 2) ?> daily budget used
                </p>
            <?php endif; ?>
        </section>

        <?php if ($supporters !== []): ?>
            <section class="content-section">
                <h2>Latest supporters</h2>
                <ul class="supporter-list" id="supporter-list">
                    <?php foreach ($supporters as $s): ?>
                        <li class="supporter-item">
                            <span class="supporter-name"><?= arena_escape($s['display_name']) ?></span>
                            <span class="supporter-amount">₹<?= number_format($s['amount_paise'] / 100) ?></span>
                            <span class="supporter-date"><?= arena_escape((string) date('M j, Y', strtotime($s['created_at'] ?? 'now'))) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php else: ?>
            <section class="content-section">
                <h2>Be the first</h2>
                <p>
                    No public supporters yet. If chataiopensource saves you time
                    or money, a small gift keeps the lights on.
                </p>
            </section>
        <?php endif; ?>

        <div class="action-links">
            <a href="support.php" class="text-link">Ways to contribute</a>
            <span class="separator">·</span>
            <a href="index.php" class="text-link">Start a battle</a>
        </div>
    </div>
</main>

<style>
.fund-bar { display: grid; gap: 1rem; padding: 1.25rem; border: 1px solid var(--border, #333); border-radius: 10px; }
.fund-bar-row { display: flex; flex-wrap: wrap; gap: 1.5rem; }
.fund-bar-stat { display: flex; flex-direction: column; }
.fund-bar-number { font-size: 1.5rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.fund-bar-label { font-size: 0.75rem; opacity: 0.7; }
.fund-bar-track { height: 6px; background: var(--surface-2, #222); border-radius: 3px; overflow: hidden; }
.fund-bar-fill { height: 100%; background: var(--accent, #4f8ef7); border-radius: 3px; transition: width 0.4s ease; }
.fund-bar-cap { font-size: 0.75rem; opacity: 0.6; margin: 0.25rem 0 0; }
.supporter-list { list-style: none; padding: 0; margin: 0; display: grid; gap: 0.5rem; }
.supporter-item { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: 0.5rem 0; border-bottom: 1px solid var(--border, #33333340); }
.supporter-item:last-child { border-bottom: none; }
.supporter-name { font-weight: 600; }
.supporter-amount { font-variant-numeric: tabular-nums; opacity: 0.85; }
.supporter-date { font-size: 0.75rem; opacity: 0.55; }
</style>

<?php arena_foot(); ?>

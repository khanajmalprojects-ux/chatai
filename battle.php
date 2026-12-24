<?php
/**
 * A single shared battle, read-only.
 *
 * This is the page a share link points at: battle.php?id=42. It exists because
 * "which model actually won that one" is the question people want to paste into
 * a chat window, and because a leaderboard number on its own does not let
 * anyone check the work.
 *
 * Three rules, all deliberate:
 *
 * 1. Nothing here mutates. No vote buttons, no feedback form, no rating inputs.
 *    A link can be opened a thousand times without moving a single rating, so
 *    refreshing a shared page is free.
 *
 * 2. Identities stay hidden until the battle is voted - the same rule
 *    api/reveal.php enforces. A share link for a battle that is still in flight
 *    renders the conversation with the models masked, so a link cannot be used
 *    to smuggle a guess at the pairing out of the arena. This is the one
 *    invariant the whole product rests on, so it is enforced here rather than
 *    assumed.
 *
 * 3. client_ip is never rendered. datasets.php tells anyone reading it that the
 *    IP is stored, and this page must not be the place that publishes it.
 *
 * Markdown is rendered by assets/response.js when it loads. The server sends
 * the same markup with the response escaped as plain text, so the page is fully
 * readable without JavaScript and cannot be used as an XSS vector through a
 * stored model response.
 */

require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/share.php';
require_once __DIR__ . '/includes/media.php';

$shareId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($shareId <= 0) {
    $shareId = 0;
}

$share = share_load_battle($shareId);
$battle = $share['battle'];
$found = $battle !== [];

/**
 * Usable <img> source or null. Outputs are provider https URLs, data:image
 * URLs, or our own content-addressed uploads/ files - anything else (notably
 * javascript: or file:) is refused rather than rendered.
 */
$shareMediaSrc = static function (string $url): ?string {
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (str_starts_with($url, 'uploads/') && preg_match('#^uploads/[0-9a-f]{64}\.(jpg|png|webp|gif)$#', $url)) {
        return $url;
    }
    if ((str_starts_with($url, 'data:image/') || str_starts_with($url, 'data:video/')) && strpos($url, ';base64,') !== false && strlen($url) < 1500000) {
        return $url;
    }
    return validate_url($url);
};
$shareIsVideo = static function (string $url): bool {
    return str_starts_with($url, 'data:video/') || (bool) preg_match('/\.(mp4|webm|mov)([?#]|$)/i', $url);
};

$shareOutputs = $found ? media_outputs_for_battle($shareId) : ['a' => [], 'b' => []];
$shareCitations = $found ? media_fetch_citations($shareId) : ['a' => [], 'b' => []];
$shareArenaLabel = $found ? (arena_get((string) ($battle['arena_slug'] ?? 'text'))['label'] ?? 'Text Arena') : '';

$identityA = share_identity_for($share['model_a'], 'A', $share['voted']);
$identityB = share_identity_for($share['model_b'], 'B', $share['voted']);

$verdictText = share_verdict($battle, $share['voted']);

$preset = style_preset((string) ($battle['style_preset'] ?? 'default'));
$stylePresetLabel = $preset['label'] ?? 'Default';
$stylePrompt = trim((string) ($battle['style_prompt'] ?? ''));
$categoryLabel = ucwords(str_replace('_', ' ', (string) ($battle['category'] ?? 'overall')));
$temperature = $battle['temperature'] ?? null;
$votedAt = (string) ($battle['voted_at'] ?? '');
$turnCount = count($share['turns']);

$pageTitle = $found
    ? ($share['voted'] ? 'Battle #' . $shareId : 'Battle #' . $shareId . ' · in progress') . ' · chataiopensource.com'
    : 'Battle not found · chataiopensource.com';
$pageDescription = $found && $share['voted']
    ? 'A shared chataiopensource.com battle: two anonymous models, the prompt, both answers, and who won.'
    : 'A shared chataiopensource.com battle.';

?><?php arena_head($pageTitle, $pageDescription, 'page-battle', ['assets/response.js', 'assets/share.js', 'assets/battle-share.js'], 'battle-share'); ?>
<?php
/*
 * A shared battle is one person's conversation. Keeping it out of search indexes
 * is the cheap half of not publishing someone's prompt text to a crawler.
 */
?>
<?php arena_sidebar('battle'); ?>
<?php if (!$found): ?>
    <main class="page-content" id="main-content">
        <div class="page-width narrow">
            <header class="page-hero compact">
                <p class="page-eyebrow">Shared battle</p>
                <h2>No battle at that address</h2>
                <p class="page-lede">
                    <?php if ($shareId <= 0): ?>
                        This link is missing its battle number. A shared battle looks like <code>battle.php?id=42</code>.
                    <?php elseif (!$share['dbAvailable']): ?>
                        The arena's database cannot be read right now, so this link cannot be resolved.
                    <?php else: ?>
                        Battle #<?= arena_escape((string) $shareId) ?> is not in this arena. The number may have been mistyped, or it may belong to a different deployment.
                    <?php endif; ?>
                </p>
            </header>
            <p><a class="button button-primary" href="index.php">Start a new battle</a></p>
        </div>
    </main>
<?php else: ?>
    <main class="page-content doc-page" id="main-content">
        <div class="page-width">
            <header class="share-header">
                <div>
                    <p class="page-eyebrow">Shared battle #<?= arena_escape((string) $shareId) ?></p>
                    <h1><?= $verdictText !== '' ? arena_escape($verdictText) : 'This battle is still open' ?></h1>
                    <p class="page-lede">
                        <?= $turnCount === 1 ? 'One exchange.' : arena_escape((string) $turnCount) . ' exchanges.' ?>
                        <?= $share['voted'] ? 'Both models are named below, because the vote is in.' : 'The models stay anonymous until the vote is cast.' ?>
                    </p>
                </div>
                <div class="share-meta">
                    <?php if ($shareArenaLabel !== '' && $shareArenaLabel !== 'Text Arena'): ?>
                        <span class="category-pill"><?= arena_escape($shareArenaLabel) ?></span>
                    <?php endif; ?>
                    <span class="category-pill"><?= arena_escape($categoryLabel) ?></span>
                    <?php if ($temperature !== null && $temperature !== ''): ?>
                        <span class="share-meta-item">Temperature <?= arena_escape(rtrim(rtrim(number_format((float) $temperature, 2, '.', ''), '0'), '.')) ?></span>
                    <?php endif; ?>
                    <span class="share-meta-item">Style: <?= arena_escape($stylePresetLabel) ?></span>
                    <?php if ($votedAt !== ''): ?>
                        <span class="share-meta-item">Voted <?= arena_escape($votedAt) ?></span>
                    <?php endif; ?>
                </div>
            </header>

            <?php if (!$share['voted']): ?>
                <p class="doc-note">
                    This battle has not been voted yet, so it is shown exactly as the arena shows it: two
                    anonymous answers. Share it again once the vote is in and the names appear.
                </p>
            <?php endif; ?>

            <div class="battle-turns share-turns">
                <?php foreach ($share['turns'] as $turn):
                    $turnNumber = (int) ($turn['turn_index'] ?? 0);
                    $promptText = (string) ($turn['prompt'] ?? '');
                    $promptInputs = [];
                    foreach (media_prompt_inputs($shareId, $turnNumber) as $input) {
                        $src = $shareMediaSrc($input['url']);
                        if ($src !== null) {
                            $promptInputs[] = $src;
                        }
                    }
                    $sides = [
                        'A' => ['text' => (string) ($turn['response_a'] ?? ''), 'error' => (string) ($turn['error_a'] ?? ''), 'ident' => $identityA],
                        'B' => ['text' => (string) ($turn['response_b'] ?? ''), 'error' => (string) ($turn['error_b'] ?? ''), 'ident' => $identityB],
                    ];
                    ?>
                    <section class="battle-turn" data-turn="<?= $turnNumber ?>">
                        <div class="turn-prompt">
                            <div class="turn-prompt-header">
                                <strong>Prompt</strong>
                                <span><?= $turnNumber <= 1 ? 'First message' : 'Follow-up ' . $turnNumber ?></span>
                            </div>
                            <?php if ($promptInputs !== []): ?>
                                <div class="response-media">
                                    <?php foreach ($promptInputs as $src): ?>
                                        <figure class="response-image"><img src="<?= arena_escape($src) ?>" alt="Attached image" loading="lazy"></figure>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($promptText !== ''): ?>
                                <p><?= nl2br(arena_escape($promptText)) ?></p>
                            <?php else: ?>
                                <p class="text-muted">(empty)</p>
                            <?php endif; ?>
                        </div>

                        <div class="response-grid">
                            <?php foreach ($sides as $side => $info):
                                $ident = $info['ident'];
                                $hasText = trim($info['text']) !== '';
                                $sideKey = strtolower($side);
                                $sideOutputs = [];
                                foreach (($shareOutputs[$sideKey] ?? []) as $output) {
                                    if ((int) ($output['turn_index'] ?? 0) !== $turnNumber) {
                                        continue;
                                    }
                                    $src = $shareMediaSrc((string) ($output['url'] ?? ''));
                                    if ($src !== null) {
                                        $sideOutputs[] = $src;
                                    }
                                }
                                $hasMedia = $sideOutputs !== [];
                                $isWinner = $share['voted']
                                    && (int) ($battle['both_bad'] ?? 0) !== 1
                                    && ($battle['winner_id'] ?? null) !== null
                                    && (string) $battle['winner_id'] === (string) $battle['model_' . strtolower($side) . '_id'];
                                ?>
                                <article class="response-panel<?= $isWinner ? ' is-selected' : '' ?><?= $share['voted'] && !$isWinner && (int) ($battle['both_bad'] ?? 0) !== 1 ? ' is-muted' : '' ?>" data-side="<?= arena_escape(strtolower($side)) ?>">
                                    <header class="response-panel-header">
                                        <div class="model-identity">
                                            <span class="anonymous-mark"><?= arena_escape($ident['mark']) ?></span>
                                            <div class="model-identity-text">
                                                <strong><?= arena_escape($ident['name']) ?></strong>
                                                <span><?= arena_escape($ident['subtitle']) ?></span>
                                            </div>
                                        </div>
                                        <div class="panel-actions">
                                            <?php if ($isWinner): ?>
                                                <span class="pill pill-safe">Winner</span>
                                            <?php endif; ?>
                                            <button class="copy-button" type="button" aria-label="Copy response <?= arena_escape($side) ?>">
                                                <svg aria-hidden="true"><use href="assets/icons.svg#icon-copy"></use></svg>
                                            </button>
                                        </div>
                                    </header>
                                    <?php if ($info['error'] !== ''): ?>
                                        <div class="response-body"><p class="response-error"><?= arena_escape($info['error']) ?></p></div>
                                    <?php elseif (!$hasText && !$hasMedia): ?>
                                        <div class="response-body"><p class="text-muted">No response was recorded for this side.</p></div>
                                    <?php else: ?>
                                        <div class="response-body" data-raw-text="<?= arena_escape($info['text']) ?>"><?php if ($hasMedia): ?><div class="response-media"><?php foreach ($sideOutputs as $index => $src): ?><?php if ($shareIsVideo($src)): ?><figure class="response-image"><video src="<?= arena_escape($src) ?>" controls preload="metadata" aria-label="Generated video <?= $index + 1 ?>"></video></figure><?php else: ?><figure class="response-image"><img src="<?= arena_escape($src) ?>" alt="Generated image <?= $index + 1 ?>" loading="lazy"></figure><?php endif; ?><?php endforeach; ?></div><?php endif; ?><?= arena_escape($info['text']) ?></div>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>

            <?php $allCitations = $shareCitations['a'] ?? []; ?>
            <?php if ($allCitations !== []): ?>
                <details class="citations share-citations">
                    <summary>Sources (<?= count($allCitations) ?>)</summary>
                    <ol>
                        <?php foreach ($allCitations as $index => $cite): ?>
                            <li>
                                <a href="<?= arena_escape(validate_url($cite['url']) ?? '#') ?>" target="_blank" rel="noopener noreferrer nofollow">[<?= $index + 1 ?>] <?= arena_escape(mb_substr($cite['title'] !== '' ? $cite['title'] : $cite['url'], 0, 90, 'UTF-8')) ?></a>
                                <?php if ($cite['snippet'] !== ''): ?>
                                    <p><?= arena_escape(mb_substr($cite['snippet'], 0, 280, 'UTF-8')) ?></p>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </details>
            <?php endif; ?>

            <?php if ($stylePrompt !== ''): ?>
                <details class="share-note">
                    <summary>Custom style used for this battle</summary>
                    <p><?= arena_escape($stylePrompt) ?></p>
                </details>
            <?php endif; ?>

            <?php if ($share['reasons'] !== []): ?>
                <section class="doc-section share-section">
                    <h2>Why the vote went that way</h2>
                    <ul class="pill-list">
                        <?php foreach ($share['reasons'] as $label): ?>
                            <li><span class="pill"><?= arena_escape($label) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="doc-note">Feedback never changes a model's rating. It exists so a vote can be read, not just counted.</p>
                </section>
            <?php endif; ?>

            <footer class="doc-footer">
                <p>
                    <a class="button button-primary" href="index.php">Run your own battle</a>
                    <a class="button button-secondary" href="leaderboard.php">See the leaderboard</a>
                    <?php if ($found && $share['voted'] && $promptText !== ''): ?>
                        <button class="button button-secondary" type="button" id="fork-prompt-btn">Fork this prompt</button>
                    <?php endif; ?>
                </p>
                <p class="text-muted">Read-only. Opening this page never casts a vote and never changes a rating.</p>
            </footer>
        </div>
    </main>
<?php endif; ?>
<?php arena_foot(); ?>

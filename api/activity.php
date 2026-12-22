<?php
/**
 * GET /api/activity.php
 *
 * Live meta-arena feed: the most recent battles across all arenas, with model
 * names, arena, a prompt excerpt, and whether each was voted on. Designed for
 * light polling by the homepage feed; it is cheap (a single indexed join over a
 * bounded recent window) and never reveals model identity for unvoted battles.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';

handle_cors();
require_method('GET');

$pdo = get_db();
$limit = isset($_GET['limit']) ? max(1, min(50, (int) $_GET['limit'])) : 20;

$stmt = $pdo->prepare(
    'SELECT v.id,
            v.arena_slug,
            v.category,
            v.prompt,
            v.voted_at,
            v.timestamp,
            v.both_bad,
            v.winner_id,
            v.model_a_id,
            v.model_b_id,
            ma.name AS name_a,
            ma.provider AS provider_a,
            ma.is_codename AS codename_a,
            ma.codename_label AS codename_label_a,
            mb.name AS name_b,
            mb.provider AS provider_b,
            mb.is_codename AS codename_b,
            mb.codename_label AS codename_label_b
       FROM votes v
       JOIN models ma ON ma.id = v.model_a_id
       JOIN models mb ON mb.id = v.model_b_id
      ORDER BY COALESCE(v.voted_at, v.timestamp) DESC
      LIMIT :limit'
);
$stmt->execute([':limit' => $limit]);
$rows = $stmt->fetchAll();

$items = [];
foreach ($rows as $row) {
    $voted = $row['voted_at'] !== null || $row['winner_id'] !== null || (int) $row['both_bad'] === 1;
    $items[] = [
        'battle_id' => (int) $row['id'],
        'arena' => (string) $row['arena_slug'],
        'category' => (string) $row['category'],
        'prompt' => truncate(clean_text((string) $row['prompt'], 600), 120),
        'voted' => $voted,
        'ts' => (string) ($voted ? $row['voted_at'] : $row['timestamp']),
        'model_a' => $voted ? [
            'id' => (int) $row['model_a_id'],
            'name' => model_display_name([
                'name' => $row['name_a'],
                'is_codename' => $row['codename_a'],
                'codename_label' => $row['codename_label_a'],
                'provider' => $row['provider_a'],
            ]),
        ] : [
            'id' => null,
            'name' => 'Anonymous A',
        ],
        'model_b' => $voted ? [
            'id' => (int) $row['model_b_id'],
            'name' => model_display_name([
                'name' => $row['name_b'],
                'is_codename' => $row['codename_b'],
                'codename_label' => $row['codename_label_b'],
                'provider' => $row['provider_b'],
            ]),
        ] : [
            'id' => null,
            'name' => 'Anonymous B',
        ],
    ];
}

json_response(['ok' => true, 'items' => $items]);

<?php
/**
 * Text arena - the default blind two-model comparison.
 *
 * The composer and workspace markup lives in includes/battle-page.php because
 * every arena renders the same comparison UI; this file only chooses the arena
 * and the page chrome. See code.php, vision.php, image.php and friends.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'chataiopensource.com — Blind AI model comparisons',
    'Compare anonymous AI responses and help build the open-source community leaderboard.',
    'page-battle',
    arena_page_script(),
    'battle',
    'text'
);
arena_sidebar('battle');
arena_battle_page('text');
arena_foot();

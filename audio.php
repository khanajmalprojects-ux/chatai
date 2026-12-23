<?php
/**
 * Audio Arena - Comparing responses to audio prompts.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Audio Arena — chataiopensource.com',
    'Compare anonymous models responding to audio prompts, judged by humans.',
    'page-battle',
    arena_page_script(),
    'battle',
    'audio'
);
arena_sidebar('audio');
arena_battle_page('audio');
arena_foot();

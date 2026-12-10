<?php
/**
 * Code Arena - Generating and fixing programming code.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Code Arena — chataiopensource.com',
    'Compare anonymous models writing and fixing code, judged by humans.',
    'page-battle',
    arena_page_script(),
    'battle',
    'code'
);
arena_sidebar('code');
arena_battle_page('code');
arena_foot();

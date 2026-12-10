<?php
/**
 * WebDev Arena - Building working web interfaces and mini apps.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'WebDev Arena — chataiopensource.com',
    'Two anonymous models build the same web interface. You pick the better one.',
    'page-battle',
    arena_page_script(),
    'battle',
    'webdev'
);
arena_sidebar('webdev');
arena_battle_page('webdev');
arena_foot();

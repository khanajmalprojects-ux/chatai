<?php
/**
 * Vision Arena - Understanding images supplied with the question.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Vision Arena — chataiopensource.com',
    'Attach an image and compare how two anonymous vision models answer.',
    'page-battle',
    arena_page_script(),
    'battle',
    'vision'
);
arena_sidebar('vision');
arena_battle_page('vision');
arena_foot();

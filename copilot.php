<?php
/**
 * Copilot Arena - Multi-turn pair programming: iterate on code together.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Copilot Arena — chataiopensource.com',
    'Two models continue your code the way an inline assistant would. You pick the better completion.',
    'page-battle',
    arena_page_script(),
    'battle',
    'copilot'
);
arena_sidebar('copilot');
arena_battle_page('copilot');
arena_foot();

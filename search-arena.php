<?php
/**
 * Search Arena - Answers grounded in real-time web search with citations.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Search Arena — chataiopensource.com',
    'Two models answer from identical live web results, with sources you can open.',
    'page-battle',
    arena_page_script(),
    'battle',
    'search'
);
arena_sidebar('search');
arena_battle_page('search');
arena_foot();

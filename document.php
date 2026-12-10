<?php
/**
 * Document Arena - Q&A over pasted documents and long context.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Document Arena — chataiopensource.com',
    'Paste a long passage and question it. Two models answer from the same text.',
    'page-battle',
    arena_page_script(),
    'battle',
    'document'
);
arena_sidebar('document');
arena_battle_page('document');
arena_foot();

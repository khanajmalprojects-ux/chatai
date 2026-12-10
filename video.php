<?php
/**
 * Text-to-Video - Generating video from text or from images.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Text-to-Video Arena — chataiopensource.com',
    'Two models turn your shot description into a clip. Judge motion and coherence.',
    'page-battle',
    arena_page_script(),
    'battle',
    'video'
);
arena_sidebar('video');
arena_battle_page('video');
arena_foot();

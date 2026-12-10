<?php
/**
 * Image Edit Arena - Single- and multi-image editing from instructions.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Image Edit Arena — chataiopensource.com',
    'Attach an image, describe the edit, and compare two anonymous models.',
    'page-battle',
    arena_page_script(),
    'battle',
    'image-edit'
);
arena_sidebar('image-edit');
arena_battle_page('image-edit');
arena_foot();

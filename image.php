<?php
/**
 * Text-to-Image - AI image generation from written instructions.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Text-to-Image Arena — chataiopensource.com',
    'Two image generators produce a picture from your prompt. Judge the result.',
    'page-battle',
    arena_page_script(),
    'battle',
    'image'
);
arena_sidebar('image');
arena_battle_page('image');
arena_foot();

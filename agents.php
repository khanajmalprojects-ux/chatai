<?php
/**
 * Agent Arena - two autonomous agents work the same goal, blind side-by-side,
 * each free to use tools (web search, URL fetch, calculator, datetime). Voters
 * pick the better agent; the winner climbs the Agent Arena leaderboard.
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file owns the URL, the page title, and the
 * sidebar highlight.
 *
 * Ad posture: this is a model-response page, so it renders ONLY the nap5k ad
 * tag (arena_head's unconditional tag) and never the 5gvci zone tag - the same
 * invariant as every other battle page. Do not add $ads=true here.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'Agent Arena — chataiopensource.com',
    'Compare autonomous agents that use tools to work a goal, judged by humans.',
    'page-battle',
    arena_page_script(),
    'battle',
    'agents'
);
arena_sidebar('agents');
arena_battle_page('agents');
arena_foot();

<?php
/**
 * Text arena - the default blind two-model comparison.
 *
 * The composer and workspace markup lives in includes/battle-page.php because
 * every arena renders the same comparison UI; this file only chooses the arena
 * and the page chrome. See code.php, vision.php, image.php and friends.
 */
require_once __DIR__ . '/includes/shell.php';

// Serve a compact Markdown representation when an agent asks for it.
if (agent_accepts_markdown()) {
    $siteRoot = rtrim((string) env('CHATAIOPS_SITE_URL', 'https://chataiopensource.com'), '/');
    $md = "# chataiopensource.com\n\n"
        . "chataiopensource.com is a self-hosted, open-source platform for comparing AI models through blind, anonymous battles. Ask a prompt, two anonymous models answer side by side, vote for the better answer, and the vote updates a public Elo leaderboard.\n\n"
        . "## Key pages\n\n"
        . "- [Battle](" . $siteRoot . "/index.php): blind two-model comparison\n"
        . "- [Leaderboard](" . $siteRoot . "/leaderboard.php): community Elo ratings\n"
        . "- [Model explorer](" . $siteRoot . "/explorer.php): Elo vs. usage chart\n"
        . "- [All models](" . $siteRoot . "/models.php): model directory\n"
        . "- [Direct chat](" . $siteRoot . "/direct.php): chat with one named model\n"
        . "- [Compare](" . $siteRoot . "/compare.php): side-by-side named comparison\n"
        . "- [How it works](" . $siteRoot . "/how-it-works.php): methodology overview\n"
        . "- [FAQ](" . $siteRoot . "/faq.php): common questions\n"
        . "- [About](" . $siteRoot . "/about.php): project mission\n"
        . "- [Contact](" . $siteRoot . "/contact.php): contact details\n"
        . "- [Privacy](" . $siteRoot . "/privacy.php) and [Terms](" . $siteRoot . "/terms.php)\n\n"
        . "## Machine-readable resources\n\n"
        . "- [llms.txt](" . $siteRoot . "/llms.txt)\n"
        . "- [MCP server card](" . $siteRoot . "/.well-known/mcp/server-card.json)\n"
        . "- [Sitemap](" . $siteRoot . "/sitemap.xml)\n";
    arena_send_markdown($md);
}

require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    'chataiopensource.com — Blind AI model comparisons',
    'Compare anonymous AI responses and help build the open-source community leaderboard.',
    'page-battle',
    arena_page_script(),
    'battle',
    'text',
    false,
    null,
    null
);
arena_sidebar('battle');
arena_battle_page('text');
arena_foot();

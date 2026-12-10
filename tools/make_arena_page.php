<?php
/**
 * Generates a thin arena page. Every arena renders the same comparison UI via
 * includes/battle-page.php, so the page files exist to own their URL, their
 * <title>, and the sidebar highlight - nothing else.
 *
 *   php tools/make_arena_page.php <slug> <file> <sidebar-key> <nav-label> <title> <description>
 */
$root = dirname(__DIR__);
require_once $root . '/includes/arena.php';

$slug = $argv[1] ?? '';
$file = $argv[2] ?? '';
$navKey = $argv[3] ?? '';
$title = $argv[4] ?? '';
$description = $argv[5] ?? '';

$arena = arena_get($slug);
if ($arena === null) {
    fwrite(STDERR, "Unknown arena slug: {$slug}\n");
    exit(1);
}
if (!preg_match('/^[a-z][a-z0-9-]*$/', $file) || !preg_match('/^[a-z][a-z0-9-]*$/', $navKey)) {
    fwrite(STDERR, "Bad file/nav key.\n");
    exit(1);
}

$e = static fn (string $v): string => str_replace("'", "\\'", $v);
$body = <<<PHP
<?php
/**
 * {$arena['label']} - {$arena['description']}
 *
 * Thin wrapper: the comparison UI is shared with every other arena in
 * includes/battle-page.php. This file only owns the URL, the page title, and
 * which sidebar entry is highlighted.
 */
require_once __DIR__ . '/includes/shell.php';
require_once __DIR__ . '/includes/battle-page.php';

arena_head(
    '{$e($title)}',
    '{$e($description)}',
    'page-battle',
    arena_page_script(),
    'battle',
    '{$e($slug)}'
);
arena_sidebar('{$e($navKey)}');
arena_battle_page('{$e($slug)}');
arena_foot();

PHP;

file_put_contents($root . '/' . $file . '.php', $body);
echo "wrote {$file}.php\n";

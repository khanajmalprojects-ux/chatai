<?php
declare(strict_types=1);
/**
 * Dev-only static check: find calls to functions the project never defines.
 *
 * Strips comments and string literals first, then subtracts PHP's own builtin
 * + extension list, so what is left are genuinely missing helpers - the usual
 * symptom of half-finished work (a page calling a file that was never written).
 */
$root = dirname(__DIR__);
$files = [];
$skipPrefixes = ['vendor/', 'tests/', 'node_modules/', 'frontend/', '.git/', '.claude/', 'backups/'];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'php') {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        $skip = false;
        foreach ($skipPrefixes as $prefix) {
            if (str_starts_with($rel, $prefix)) {
                $skip = true;
                break;
            }
        }
        if (!$skip) {
            $files[] = $rel;
        }
    }
}
sort($files);

/** Remove comments and string bodies so prose and SQL never look like calls. */
function php_code_only(string $src): string
{
    // Drop script bodies: the JS inside them would otherwise be scanned as PHP
    // (getItem(, matchMedia( ...).
    $src = (string) preg_replace('#<script\b[^>]*>.*?</script>#is', '<script></script>', $src);
    $out = '';
    $len = strlen($src);
    for ($i = 0; $i < $len; $i++) {
        $c = $src[$i];
        $next = $i + 1 < $len ? $src[$i + 1] : '';
        if ($c === '/' && $next === '/') {
            while ($i < $len && $src[$i] !== "\n") { $i++; }
            $out .= "\n";
            continue;
        }
        if ($c === '#') {
            while ($i < $len && $src[$i] !== "\n") { $i++; }
            $out .= "\n";
            continue;
        }
        if ($c === '/' && $next === '*') {
            $end = strpos($src, '*/', $i + 2);
            $i = $end === false ? $len : $end + 1;
            $out .= ' ';
            continue;
        }
        if ($c === "'" || $c === '"') {
            $q = $c;
            $i++;
            while ($i < $len) {
                if ($src[$i] === '\\') { $i += 2; continue; }
                if ($src[$i] === $q) { break; }
                $i++;
            }
            $out .= '""';
            continue;
        }
        if ($c === '{' && $next === '$') {
            // heredoc
            $i += 2;
            while ($i < $len && !ctype_alpha($src[$i]) && $src[$i] !== '_') { $i++; }
            $label = '';
            while ($i < $len && (ctype_alnum($src[$i]) || $src[$i] === '_')) { $label .= $src[$i]; $i++; }
            $end = strpos($src, "\n" . $label, $i);
            $i = $end === false ? $len : $end + 1;
            $out .= '""';
            continue;
        }
        $out .= $c;
    }
    return $out;
}

$defined = [];
$raws = [];
// Pass 1: collect every definition first, so a call in an early-alphabet page
// resolves against a helper defined in a later includes/ file.
foreach ($files as $rel) {
    $raw = file_get_contents($root . '/' . $rel);
    $raws[$rel] = $raw;
    if (preg_match_all('/function\s+&?([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $raw, $m)) {
        foreach ($m[1] as $name) { $defined[strtolower($name)] = true; }
    }
}

$keywords = ['if', 'for', 'foreach', 'while', 'switch', 'return', 'echo', 'print',
    'array', 'isset', 'unset', 'empty', 'list', 'fn', 'match', 'and', 'or', 'not',
    'xor', 'new', 'function', 'use', 'catch', 'declare', 'include', 'include_once',
    'require', 'require_once', 'static', 'elseif', 'else', 'do', 'exit', 'die',
    'clone', 'yield', 'throw', 'global', 'int', 'float', 'string', 'bool', 'object',
    'self', 'parent', 'try', 'endif', 'endforeach', 'endwhile', 'public', 'private',
    'protected', 'abstract', 'final', 'const', 'var', 'default', 'insteadof', 'instanceof'];

$calls = [];
foreach ($raws as $rel => $raw) {
    $code = php_code_only($raw);
    $lines = explode("\n", $code);
    foreach ($lines as $n => $line) {
        if (preg_match('/function\s+[a-zA-Z_]/', $line)) { continue; }
        // Skip HTML/CSS-ish lines: the stripper leaves attribute text behind and
        // prose like "onclick(" reads as a call.
        if (str_contains($line, '<') || str_contains($line, '=>')) { continue; }
        if (preg_match_all('/(?<![\w$>\-:])([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $line, $m2, PREG_OFFSET_CAPTURE)) {
            foreach ($m2[1] as $hit) {
                [$name, $off] = $hit;
                $lower = strtolower($name);
                if (isset($defined[$lower]) || in_array($lower, $keywords, true)) { continue; }
                // `new Foo(` is a class instantiation, not a function call.
                $before = substr($line, max(0, $off - 5), $off === 0 ? 0 : ($off <= 4 ? $off : 5));
                if (preg_match('/\bnew\s+$/', $before)) { continue; }
                $calls[$name][] = $rel . ':' . ($n + 1);
            }
        }
    }
}

$builtin = array_change_key_case(array_flip(get_defined_functions()['internal']), CASE_LOWER);
$missing = [];
foreach ($calls as $name => $locs) {
    if (isset($builtin[strtolower($name)])) { continue; }
    if (class_exists($name) || interface_exists($name)) { continue; }
    $missing[$name] = $locs;
}
if ($missing === []) {
    echo "OK - no undefined function calls.\n";
    exit(0);
}
ksort($missing);
foreach ($missing as $name => $locs) {
    echo str_pad($name, 30) . count($locs) . '  ' . implode(', ', array_slice($locs, 0, 5)) . "\n";
}
echo "\n" . count($missing) . " undefined function(s).\n";
exit(1);

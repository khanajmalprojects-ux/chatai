<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

/**
 * chataiopensource - coding sandbox (virtual filesystem).
 *
 * The sandbox is a "Claude Code in the browser" workspace: an agent builds a
 * small project inside a *virtual* file tree stored in SQLite, rather than
 * touching the real filesystem (shared hosting cannot run a sandboxed shell,
 * and we should never let a remote model write real files anyway).
 *
 * A sandbox is keyed by a session id and a side ('a'/'b'), so two agents can
 * build the same feature in parallel without ever seeing each other's work.
 * All paths are validated here and never trusted from the model.
 */

if (!function_exists('sandbox_normalize_path')) {
    /**
     * Normalize an agent-supplied path to a safe, project-relative path, or
     * null when it is invalid/unsafe. Blocks traversal, null bytes, control
     * characters, oversized names, and empty paths.
     */
    function sandbox_normalize_path(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $p = str_replace('\\', '/', $raw);
        $p = trim($p);
        if ($p === '' || strlen($p) > 160 || strpos($p, "\0") !== false) {
            return null;
        }
        $p = preg_replace('#^\./+|^/+#', '', $p) ?? $p;
        $segments = explode('/', $p);
        $out = [];
        foreach ($segments as $seg) {
            $seg = trim($seg);
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                return null; // directory traversal is blocked
            }
            if (preg_match('/[\x00-\x1f\x7f]/', $seg) || strlen($seg) > 80) {
                return null;
            }
            $out[] = $seg;
        }
        if ($out === []) {
            return null;
        }
        return implode('/', $out);
    }
}

if (!function_exists('sandbox_project_count')) {
    function sandbox_project_count(string $session, string $side): int
    {
        return (int) (db_row(
            'SELECT COUNT(*) AS n FROM sandbox_files WHERE session_id = :s AND side = :d',
            [':s' => $session, ':d' => $side]
        )['n'] ?? 0);
    }
}

if (!function_exists('sandbox_read')) {
    /**
     * Read a file's content, or null when missing/invalid.
     */
    function sandbox_read(string $session, string $side, string $path): ?string
    {
        $path = sandbox_normalize_path($path);
        if ($path === null) {
            return null;
        }
        $row = db_row(
            'SELECT content FROM sandbox_files WHERE session_id = :s AND side = :d AND path = :p',
            [':s' => $session, ':d' => $side, ':p' => $path]
        );
        return $row === null ? null : (string) $row['content'];
    }
}

if (!function_exists('sandbox_write')) {
    /**
     * Upsert a file into the virtual project. Returns a normalised result the
     * agent can feed back to the model.
     *
     * @return array{ok:bool,output:string,error:?string}
     */
    function sandbox_write(string $session, string $side, string $path, string $content): array
    {
        $path = sandbox_normalize_path($path);
        if ($path === null) {
            return ['ok' => false, 'output' => '', 'error' => 'Path is invalid or unsafe.'];
        }
        if (strlen($content) > 50000) {
            return ['ok' => false, 'output' => '', 'error' => 'File too large (max 50KB).'];
        }
        if (sandbox_read($session, $side, $path) === null && sandbox_project_count($session, $side) >= 60) {
            return ['ok' => false, 'output' => '', 'error' => 'Project file limit reached (60 files).'];
        }
        $row = db_row(
            'SELECT id FROM sandbox_files WHERE session_id = :s AND side = :d AND path = :p',
            [':s' => $session, ':d' => $side, ':p' => $path]
        );
        if ($row !== null) {
            db_exec(
                'UPDATE sandbox_files SET content = :c, updated_at = CURRENT_TIMESTAMP WHERE id = :id',
                [':c' => $content, ':id' => (int) $row['id']]
            );
        } else {
            db_exec(
                'INSERT INTO sandbox_files (session_id, side, path, content) VALUES (:s, :d, :p, :c)',
                [':s' => $session, ':d' => $side, ':p' => $path, ':c' => $content]
            );
        }
        return ['ok' => true, 'output' => '', 'error' => null];
    }
}

if (!function_exists('sandbox_list_files')) {
    /**
     * @return list<array{path:string,size:int}>
     */
    function sandbox_list_files(string $session, string $side): array
    {
        $rows = db_all(
            'SELECT path, LENGTH(content) AS size FROM sandbox_files
              WHERE session_id = :s AND side = :d ORDER BY path ASC',
            [':s' => $session, ':d' => $side]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['path' => (string) $row['path'], 'size' => (int) $row['size']];
        }
        return $out;
    }
}

if (!function_exists('sandbox_search')) {
    /**
     * Case-insensitive grep across the virtual project. Returns `path:line: text`
     * hits as a single string for the agent.
     */
    function sandbox_search(string $session, string $side, string $query): string
    {
        $q = trim($query);
        if ($q === '') {
            return '';
        }
        $rows = db_all(
            'SELECT path, content FROM sandbox_files WHERE session_id = :s AND side = :d',
            [':s' => $session, ':d' => $side]
        );
        $hits = [];
        foreach ($rows as $row) {
            $lines = explode("\n", (string) $row['content']);
            foreach ($lines as $i => $line) {
                if (stripos($line, $q) !== false) {
                    $hits[] = sprintf(
                        '%s:%d: %s',
                        $row['path'],
                        $i + 1,
                        clean_text(trim($line), 120)
                    );
                }
            }
        }
        return implode("\n", $hits);
    }
}

if (!function_exists('sandbox_validate_content')) {
    /**
     * Lightweight, pure syntax sanity-checks on a written file. Never a
     * substitute for a real linter, but it catches the obvious unbalanced-tag
     * and unbalanced-brace mistakes an agent makes, which is what gives the
     * "verify your work" loop teeth.
     *
     * @return list<string>
     */
    function sandbox_validate_content(string $name, string $content): array
    {
        $issues = [];
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        if ($ext === 'js' || $ext === 'mjs') {
            foreach ([['(', ')'], ['[', ']'], ['{', '}']] as [$open, $close]) {
                $o = substr_count($content, $open);
                $c = substr_count($content, $close);
                if ($o !== $c) {
                    $issues[] = "unbalanced {$open}{$close} ({$o}/{$c})";
                }
            }
            if (preg_match('/\beval\s*\(/', $content)) {
                $issues[] = 'uses eval()';
            }
        } elseif ($ext === 'css') {
            $o = substr_count($content, '{');
            $c = substr_count($content, '}');
            if ($o !== $c) {
                $issues[] = "unbalanced braces ({$o}/{$c})";
            }
        } elseif ($ext === 'html' || $ext === 'htm') {
            foreach ([
                'html', 'body', 'head', 'div', 'span', 'p', 'section', 'header',
                'footer', 'main', 'aside', 'nav', 'ul', 'ol', 'li', 'table', 'form',
                'button', 'a', 'script', 'style', 'h1', 'h2', 'h3',
            ] as $tag) {
                $opens = preg_match_all('/<' . $tag . '\b[^>]*>/i', $content, $m);
                $closes = preg_match_all('/<\/' . $tag . '>/i', $content, $m);
                if ($opens > $closes) {
                    $issues[] = '<' . $tag . '> opened but never closed';
                }
            }
        }
        return $issues;
    }
}

if (!function_exists('sandbox_validate_project')) {
    /**
     * Validate every file in a side's project. Returns a summary string for the
     * agent to see.
     */
    function sandbox_validate_project(string $session, string $side): string
    {
        $rows = db_all(
            'SELECT path, content FROM sandbox_files WHERE session_id = :s AND side = :d ORDER BY path ASC',
            [':s' => $session, ':d' => $side]
        );
        if ($rows === []) {
            return 'No files exist yet.';
        }
        $lines = [];
        foreach ($rows as $row) {
            $issues = sandbox_validate_content((string) $row['path'], (string) $row['content']);
            $lines[] = $row['path'] . ': ' . ($issues === []
                ? 'ok'
                : implode('; ', $issues));
        }
        return implode("\n", $lines);
    }
}

if (!function_exists('sandbox_project_summary')) {
    /**
     * A compact, human/agent-readable description of a side's project state:
     * the file inventory and the last validation result. This is the project's
     * "memory" - it is injected into the agent's system prompt on follow-up
     * builds so the agent knows what already exists before it changes anything.
     * It is the sandbox equivalent of a CLAUDE.md.
     */
    function sandbox_project_summary(string $session, string $side): string
    {
        $files = sandbox_list_files($session, $side);
        if ($files === []) {
            return 'The project is empty.';
        }
        $lines = ['Current project files (' . count($files) . '):'];
        foreach ($files as $f) {
            $lines[] = '  - ' . $f['path'] . ' (' . $f['size'] . ' B)';
        }
        $lines[] = 'Validation:';
        foreach (explode("\n", sandbox_validate_project($session, $side)) as $line) {
            if (trim($line) !== '') {
                $lines[] = '  ' . $line;
            }
        }
        return implode("\n", $lines);
    }
}

if (!function_exists('sandbox_is_local')) {
    /**
     * Is this model the on-device mock? Local demo agents cannot emit real tool
     * calls (they reply as a persona), so the sandbox fills their project with a
     * deterministic demo build instead, so the preview always renders.
     */
    function sandbox_is_local(array $model): bool
    {
        $provider = strtolower((string) ($model['provider'] ?? ''));
        $endpoint = strtolower((string) ($model['api_endpoint'] ?? ''));
        return $provider === 'local' || str_starts_with($endpoint, 'local://');
    }
}

if (!function_exists('sandbox_demo_build')) {
    /**
     * Deterministic sample project for local/demo agents (and as a fallback
     * when a real agent produces no files). Always returns a small, coherent,
     * runnable web project derived from the prompt.
     *
     * @param string $prompt
     * @return array{files:list<array{0:string,1:string}>,steps:list<array<string,mixed>>}
     */
    function sandbox_demo_build(string $prompt): array
    {
        $slug = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', trim($prompt)));
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'app';
        }
        if (strlen($slug) > 30) {
            $slug = substr($slug, 0, 30);
        }
        $title = htmlspecialchars((string) trim($prompt), ENT_QUOTES, 'UTF-8');
        if (mb_strlen($title) > 14) {
            $title = mb_substr($title, 0, 14) . '…';
        }
        $accent = ['#6a5ae0', '#0e9f6e', '#d97706'][crc32($prompt) % 3];

        $html = "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n"
            . "  <meta charset=\"UTF-8\">\n"
            . "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n"
            . "  <title>{$title}</title>\n"
            . "  <link rel=\"stylesheet\" href=\"style.css\">\n"
            . "</head>\n<body>\n"
            . "  <main class=\"card\">\n"
            . "    <h1>{$title}</h1>\n"
            . "    <p>Built for your prompt in a sandbox.</p>\n"
            . "    <button id=\"go\" type=\"button\">Click me</button>\n"
            . "    <output id=\"out\"></output>\n"
            . "  </main>\n"
            . "  <script src=\"app.js\"></script>\n"
            . "</body>\n</html>\n";
        $css = ":root { --accent: {$accent}; }\n"
            . "body { font-family: system-ui, sans-serif; background: #f5f4fa; display: grid; place-items: center; min-height: 100vh; margin: 0; }\n"
            . ".card { background: #fff; border: 1px solid #e5e3ee; border-radius: 14px; padding: 28px; max-width: 420px; box-shadow: 0 10px 30px rgba(30,25,60,.08); }\n"
            . "h1 { color: var(--accent); margin-top: 0; }\n"
            . "button { background: var(--accent); color: #fff; border: 0; padding: 10px 18px; border-radius: 8px; cursor: pointer; font-size: 16px; }\n"
            . "output { display: block; margin-top: 14px; color: #444; font-family: ui-monospace, monospace; }\n";
        $js = "const btn = document.getElementById('go');\n"
            . "const out = document.getElementById('out');\n"
            . "let clicks = 0;\n"
            . "btn.addEventListener('click', () => {\n"
            . "  clicks += 1;\n"
            . "  out.textContent = 'Clicked ' + clicks + (clicks === 1 ? ' time' : ' times');\n"
            . "});\n";

        $files = [
            ['index.html', $html],
            ['style.css', $css],
            ['app.js', $js],
        ];
        $steps = [];
        foreach ($files as [$path, $content]) {
            $steps[] = [
                'tool' => 'sb_write_file',
                'args' => (string) json_encode(['path' => $path], JSON_UNESCAPED_SLASHES),
                'ok' => true,
                'output' => "Wrote {$path} (" . strlen($content) . ' bytes).',
            ];
        }
        $steps[] = [
            'tool' => 'sb_validate',
            'args' => '{"path":"index.html"}',
            'ok' => true,
            'output' => 'Validation passed: index.html ok, style.css ok, app.js ok.',
        ];
        return ['files' => $files, 'steps' => $steps, 'synthetic' => true];
    }
}

if (!function_exists('sandbox_agent_system_prompt')) {
    function sandbox_agent_system_prompt(): string
    {
        return 'You are an AI pair-programmer working in a sandboxed coding workspace. '
            . 'Build a tiny, self-contained web project (HTML/CSS/JS) that satisfies the user\'s prompt. '
            . 'Use your sandbox tools to create files at the project root. Start with index.html, '
            . 'then add style.css and app.js as needed. Keep the project small and runnable. '
            . 'Use sb_list_dir to inspect your progress and sb_validate to check your work. '
            . 'When the project is complete, reply with a short summary of what you built '
            . 'and the file list.';
    }
}

if (!function_exists('sandbox_new_session')) {
    function sandbox_new_session(string $prompt, ?int $modelA = null, ?int $modelB = null): string
    {
        $id = bin2hex(random_bytes(8));
        db_exec(
            'INSERT INTO sandbox_sessions (id, prompt, model_a_id, model_b_id) VALUES (:id, :p, :a, :b)',
            [':id' => $id, ':p' => clean_text($prompt, 6000), ':a' => $modelA, ':b' => $modelB]
        );
        return $id;
    }
}

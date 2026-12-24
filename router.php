<?php
/**
 * Router for the PHP built-in web server.
 *
 *   php -S localhost:8000 router.php
 *
 * The stock `php -S` (unlike Apache) ignores .htaccess entirely, so without
 * this file a dev server happily hands out /.env (every provider API key),
 * /database.db (every prompt and vote ever recorded), migration SQL, and the
 * test harness to anyone who asks. This router enforces the same denials as
 * .htaccess: dotfiles, database files and sidecars, server-side sources and
 * backups, the server-side directories, and anything in uploads/ that is not
 * a content-addressed image. Everything else falls through to the built-in
 * server (PHP executes, public assets are served).
 *
 * Production Apache keeps using .htaccess; this file is only for `php -S`.
 * It must stay dependency-free (no includes) so a broken library can never
 * take the hardening down with it.
 */

if (!function_exists('router_decide')) {
    /**
     * Route one request URI.
     *
     * Pure (no headers, no echo) so the regression suite can call it
     * directly; the cli-server block below performs the side effects.
     *
     * Besides the denials, this also turns missing files into a real 404
     * instead of letting the server fall through to the index page (this PHP
     * build serves index.php for unknown root paths with a 200, which would
     * make every typo'd URL look like the homepage to a crawler). API paths
     * get a JSON body because API clients cannot do anything with an HTML
     * page; everything else gets the branded 404.html from the block below.
     *
     * @param string $docroot Filesystem directory the URI maps to. Defaults
     *     to this file's directory; the suite passes a fixture directory.
     * @return array{bool,int,string} [handled, status, message]. handled=false
     *     means "let the built-in server serve it" (status is 200 then).
     */
    function router_decide(string $requestUri, string $docroot = ''): array
    {
        if ($docroot === '') {
            $docroot = __DIR__;
        }
        $uri = parse_url($requestUri, PHP_URL_PATH);
        $path = urldecode(is_string($uri) ? $uri : '/');

        // Never serve the router itself.
        if ($path === '/router.php') {
            return [true, 404, 'Not found.'];
        }

        // Server-side and development-only directories (mirrors the .htaccess
        // mod_rewrite rule). docs/, scripts/ and backups/ contain deploy notes,
        // server config and database dumps.
        // mcp-server is excluded from this deny: the public /mcp route below is
        // routed to it, and the handler enforces the JSON-RPC contract.
        if (preg_match('#^/(includes|migrations|tools|tests|storage|docs|scripts|backups|browser_shots|node_modules|vendor)(/|$)#', $path) === 1) {
            return [true, 404, 'Not found.'];
        }
        if (preg_match('#^/mcp-server(/.*)?$#', $path) === 1) {
            return [true, 404, 'Not found.'];
        }

        $base = basename($path);

        // Dotfiles (.env, .env.bak-*, .htaccess, .gitignore, ...).
        if ($base !== '' && $base[0] === '.') {
            return [true, 403, 'Forbidden.'];
        }

        // Dot-directories (.git, .claude, .superpowers, ...). Keep
        // /.well-known available for domain verification.
        if (preg_match('#(^|/)\.(?!well-known(/|$))#', $path) === 1) {
            return [true, 403, 'Forbidden.'];
        }

        // Database files and sidecars, including suffixed backups
        // (database.db.bak-20260925-keys). The ([.-]|$) tail matches both
        // "database.db" and "database.db-journal" / "x.db.bak-1".
        if (preg_match('#\.(db|db-journal|db-wal|db-shm|sqlite|sqlite3)([.-]|$)#i', $base) === 1) {
            return [true, 403, 'Forbidden.'];
        }

        // Raw server-side sources, logs and backups. .php is deliberately
        // absent: the public pages ARE .php files, so denying them would take
        // the site down.
        if (preg_match('#\.(sql|log|inc|bak|orig|rej|swp|ini|example|env|conf|tar|tgz|zip)([.-]|$)#i', $base) === 1) {
            return [true, 403, 'Forbidden.'];
        }

        // uploads/ is web-readable on purpose (api/upload.php URLs), but only
        // for the content-addressed images the uploader writes:
        // <sha256>.<ext>. Anything else 404s.
        if ($path === '/uploads' || str_starts_with($path, '/uploads/')) {
            if (preg_match('#^/uploads/[0-9a-f]{64}\.(jpg|png|webp|gif)$#', $path) !== 1) {
                return [true, 404, 'Not found.'];
            }
            return [false, 200, ''];
        }

        // Public page, API endpoint, or asset: the built-in server handles it,
        // but only when the file is actually there. An unknown path must 404
        // (see the docblock) rather than render the homepage with a 200.
        if ($path !== '/' && substr($path, -1) !== '/') {
            if (!is_file($docroot . $path)) {
                if ($path === '/api' || str_starts_with($path, '/api/')) {
                    return [true, 404, '{"ok":false,"error":"Not found."}'];
                }
                return [true, 404, 'Not found.'];
            }
            return [false, 200, ''];
        }

        // Directories (including /) fall through: the server serves index.php
        // where one exists and 404s where none does.
        return [false, 200, ''];
    }
}

if (!function_exists('router_cache_policy')) {
    /**
     * Client-caching policy for a public path.
     *
     * Pure (no headers, no echo) so the suite asserts it directly. Returns
     * [maxAgeSeconds, immutable] or null when the path must not be cached:
     * pages, APIs and error responses are dynamic, and caching any of them
     * serves one visitor's battles, votes or leaderboard to the next.
     *
     * Versioned-by-content paths (uploads/<sha256>.<ext>) are immutable, so
     * they cache for a year. Stylesheets and scripts change on deploy with no
     * filename fingerprint, so they get one hour plus revalidation - long
     * enough to make repeat page loads free, short enough that a deploy is
     * never stuck behind a stale week-old stylesheet.
     *
     * @return array{int,bool}|null
     */
    function router_cache_policy(string $requestUri): ?array
    {
        $uri = parse_url($requestUri, PHP_URL_PATH);
        $path = urldecode(is_string($uri) ? $uri : '/');
        if (preg_match('#^/uploads/[0-9a-f]{64}\.(jpg|png|webp|gif)$#', $path) === 1) {
            return [31536000, true];
        }
        if (preg_match('#\.(css|js|svg)$#i', $path) === 1) {
            return [3600, false];
        }
        if (preg_match('#\.(xml|txt)$#i', $path) === 1) {
            return [86400, false];
        }
        return null;
    }
}

if (!function_exists('router_is_fresh')) {
    /**
     * Pure conditional-request check for the cli-server block below.
     *
     * @param array<string,string> $requestHeaders Lower-cased header map.
     */
    function router_is_fresh(array $requestHeaders, string $etag, int $mtime): bool
    {
        $noneMatch = trim($requestHeaders['if-none-match'] ?? '');
        if ($noneMatch !== '' && trim($etag, '"') !== '' ) {
            foreach (explode(',', $noneMatch) as $candidate) {
                if (trim($candidate, " \t\"") === trim($etag, '"') || trim($candidate) === '*') {
                    return true;
                }
            }
        }
        $modifiedSince = trim($requestHeaders['if-modified-since'] ?? '');
        if ($modifiedSince !== '' && $mtime > 0) {
            $since = strtotime($modifiedSince);
            if ($since !== false && $mtime <= $since) {
                return true;
            }
        }
        return false;
    }
}

// The regression suite includes this file to reach router_decide(); only
// answer HTTP when actually running as the server router.
if (php_sapi_name() === 'cli-server') {
    // Dev/prod parity: the same hardening headers Apache sends (see the root
    // .htaccess) so header behaviour can be verified against the dev server.
    // Verified on this build that headers set here persist even when the
    // router returns false below.
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header('X-Frame-Options: SAMEORIGIN');
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
    }
    // Clean URL for the paid AI proxy: /v1/chat/completions -> api/proxy.php.
    $proxyPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $proxyPath = urldecode(is_string($proxyPath) ? $proxyPath : '/');
    if ($proxyPath === '/v1/chat/completions' || $proxyPath === '/v1/chat/completions/') {
        require __DIR__ . '/api/proxy.php';
        return true;
    }
    // MCP Streamable HTTP endpoint advertised by the server card at
    // /.well-known/mcp/server-card.json ("endpoint": ".../mcp"). The real
    // implementation lives in mcp-server/index.php, which the hardening rules
    // deliberately block from direct web access (it is a dev/CLI directory),
    // so route the public /mcp path to it instead. Only POST JSON-RPC is
    // meaningful; the handler itself rejects anything else.
    if ($proxyPath === '/mcp' || $proxyPath === '/mcp/') {
        require __DIR__ . '/mcp-server/index.php';
        return true;
    }
    [$handled, $status, $message] = router_decide($_SERVER['REQUEST_URI'] ?? '/');
    if (!$handled) {
        // Static assets are served here instead of falling through, for one
        // reason: headers set by the router are dropped when the built-in
        // server serves a static file itself (verified: no header set here
        // survives on a .js response, while the same headers do survive on a
        // .php response, which executes in-process). Serving the bytes here
        // keeps dev/prod parity for both the hardening headers and the cache
        // policy in .htaccess. Only GET/HEAD asset paths with a cache policy
        // take this path; everything else falls through untouched.
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $policy = ($method === 'GET' || $method === 'HEAD')
            ? router_cache_policy($_SERVER['REQUEST_URI'] ?? '/')
            : null;
        if ($policy !== null) {
            $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $file = __DIR__ . urldecode(is_string($uri) ? $uri : '/');
            if (is_file($file)) {
                $mime = [
                    'css' => 'text/css', 'js' => 'application/javascript',
                    'svg' => 'image/svg+xml', 'png' => 'image/png',
                    'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                    'webp' => 'image/webp', 'gif' => 'image/gif',
                    'xml' => 'application/xml', 'txt' => 'text/plain; charset=utf-8',
                    'html' => 'text/html; charset=utf-8', 'json' => 'application/json',
                    'ico' => 'image/x-icon',
                ][strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
                [$maxAge, $immutable] = $policy;
                $mtime = (int) filemtime($file);
                $etag = '"' . md5($file . ':' . $mtime . ':' . filesize($file)) . '"';
                header('X-Content-Type-Options: nosniff');
                header('Referrer-Policy: strict-origin-when-cross-origin');
                header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
                header('X-Frame-Options: SAMEORIGIN');
                header('Content-Type: ' . $mime);
                header('Cache-Control: public, max-age=' . $maxAge . ($immutable ? ', immutable' : ', must-revalidate'));
                header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
                header('ETag: ' . $etag);
                $reqHeaders = [];
                foreach ($_SERVER as $k => $v) {
                    if (str_starts_with($k, 'HTTP_') && is_string($v)) {
                        $reqHeaders[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
                    }
                }
                if (router_is_fresh($reqHeaders, $etag, $mtime)) {
                    http_response_code(304);
                    return true;
                }
                if ($method === 'GET') {
                    readfile($file);
                }
                return true;
            }
        }
        return false;
    }
    if ($handled) {
        http_response_code($status);
        if (str_starts_with($message, '{')) {
            header('Content-Type: application/json; charset=utf-8');
            echo $message, "\n";
            return true;
        }
        if ($status === 404) {
            $page = @file_get_contents(__DIR__ . '/404.html');
            if ($page !== false) {
                header('Content-Type: text/html; charset=utf-8');
                echo $page;
                return true;
            }
        }
        echo $message, "\n";
        return true;
    }
    return false;
}

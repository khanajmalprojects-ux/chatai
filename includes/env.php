<?php
declare(strict_types=1);

/**
 * chataiopensource - minimal .env loader (no Composer, no vlucas/phpdotenv).
 *
 * Parses KEY=VALUE lines, ignores comments and blank lines, and strips
 * surrounding quotes. Real environment variables win over the file, so
 * `CHATAIOPS_GROQ_API_KEY=x php -S ...` overrides .env.
 */

if (!function_exists('chataiopens_env_path')) {
    function chataiopens_env_path(): string
    {
        $override = getenv('CHATAIOPS_ENV_FILE');
        if (is_string($override) && $override !== '') {
            return $override;
        }
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env';
    }
}

if (!function_exists('chataiopens_env_parse_file')) {
    /**
     * @return array<string,string>
     */
    function chataiopens_env_parse_file(string $file): array
    {
        $out = [];
        if (!is_readable($file)) {
            return $out;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return $out;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            if ($key === '') {
                continue;
            }

            // Strip matching surrounding quotes; unescape the common sequences in double quotes.
            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last = $value[$len - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                    if ($first === '"') {
                        $value = str_replace(['\\"', '\\n', '\\t', '\\\\'], ['"', "\n", "\t", '\\'], $value);
                    }
                }
            }

            $out[$key] = $value;
        }

        return $out;
    }
}

if (!function_exists('chataiopens_env_load')) {
    function chataiopens_env_load(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;

        foreach (chataiopens_env_parse_file(chataiopens_env_path()) as $key => $value) {
            // Real environment variables win. Under a container, systemd or
            // FPM pool config the secrets are injected into the environment and
            // the on-disk .env may be a stale copy; blindly putenv()-ing the
            // file over the top would silently downgrade a correct deploy.
            if (getenv($key) !== false) {
                continue;
            }
            if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== '') {
                continue;
            }
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                continue;
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            if (!array_key_exists($key, $_SERVER)) {
                $_SERVER[$key] = $value;
            }
        }
    }
}

if (!function_exists('env')) {
    /** Read an environment variable, or $default when unset/empty. */
    function env(string $key, ?string $default = null): ?string
    {
        chataiopens_env_load();
        $value = getenv($key);
        if ($value === false || $value === '') {
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                $value = (string) $_ENV[$key];
            } else {
                return $default;
            }
        }
        return (string) $value;
    }
}

if (!function_exists('env_int')) {
    function env_int(string $key, int $default): int
    {
        $value = env($key);
        if ($value === null || !preg_match('/^-?\d+$/', $value)) {
            return $default;
        }
        return (int) $value;
    }
}

if (!function_exists('env_bool')) {
    function env_bool(string $key, bool $default = false): bool
    {
        $value = env($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }
}

chataiopens_env_load();

// Production default: never print PHP warnings/notices into a page or API
// response (they leak paths, SQL and config). Set CHATAIOPS_DEBUG=1 only while
// debugging locally; errors still go to the server error log.
if (!env_bool('CHATAIOPS_DEBUG', false)) {
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
}

// Never expose the PHP version in any response (pages, APIs, MCP, proxy).
if (!headers_sent()) {
    @header_remove('X-Powered-By');
}

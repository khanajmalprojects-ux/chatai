<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';

/**
 * chataiopensource - tiny file-backed application cache.
 *
 * Used to cache the expensive, deterministic leaderboard / standings
 * computations so we don't re-run full vote scans, bootstrap confidence
 * intervals, or Bradley-Terry fits on every page load. The cache is keyed by
 * a version string (data_version + model fingerprint) supplied by the caller,
 * so entries are invalidated in bulk the moment any rating-relevant state
 * changes.
 *
 * The cache is best-effort: if the directory can't be created or written, the
 * getters return null and the setters no-op, so the app degrades to the
 * uncached path rather than failing. Writes are atomic (write to a temp file,
 * then rename) so a concurrent reader never sees a torn file.
 */

if (!function_exists('cache_dir')) {
    function cache_dir(): string
    {
        $dir = env('CHATAIOPS_CACHE_DIR');
        if (is_string($dir) && $dir !== '') {
            return rtrim($dir, DIRECTORY_SEPARATOR);
        }
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'chataiopensource-cache';
    }
}

if (!function_exists('cache_file')) {
    /**
     * Deter the user-visible key's contents from the filename; the caller's
     * key already encodes the version so plain hashing is enough.
     */
    function cache_file(string $key): string
    {
        return cache_dir() . DIRECTORY_SEPARATOR . substr(hash('sha256', $key), 0, 40) . '.json';
    }
}

if (!function_exists('cache_get')) {
    /**
     * @return array<string,mixed>|null The cached payload, or null on a miss.
     */
    function cache_get(string $key): ?array
    {
        $file = cache_file($key);
        if (!is_readable($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }
}

if (!function_exists('cache_set')) {
    /**
     * @param array<string,mixed> $value
     */
    function cache_set(string $key, array $value): void
    {
        $dir = cache_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return; // fail-open: caching is optional, never fatal
        }
        $file = cache_file($key);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $payload = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if (!is_string($payload)) {
            return;
        }
        if (@file_put_contents($tmp, $payload, LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
    }
}

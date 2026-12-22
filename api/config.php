<?php
/**
 * GET /api/config.php
 *
 * Composer configuration: the style presets, the category list, and the limits
 * the client needs in order to validate before it submits.
 *
 * The page templates are deliberately pure HTML+JS and never load
 * includes/db.php, so this is how the composer learns what is available. It is
 * cacheable and cheap, and it fails soft: an unmigrated or missing database
 * yields empty lists rather than an error, because the composer is usable
 * without the style picker.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/style.php';
require_once __DIR__ . '/../includes/arena.php';
require_once __DIR__ . '/../includes/websearch.php';
require_once __DIR__ . '/../includes/media.php';

handle_cors();
require_method('GET');

$pdo = get_db();

// fetch_categories() is already defensive about a missing table, but a
// database that cannot be reached at all should still render the composer.
$categories = [];
try {
    $categories = fetch_categories();
} catch (Throwable) {
    $categories = [];
}

$presets = fetch_style_presets();

$arenas = [];
try {
    $arenas = array_map(
        static fn (array $a): array => [
            'slug' => (string) $a['slug'],
            'label' => (string) $a['label'],
            'modality' => (string) ($a['modality'] ?? 'text'),
            'description' => (string) ($a['description'] ?? ''),
        ],
        fetch_arenas()
    );
} catch (Throwable) {
    $arenas = [];
}

// The payload changes only when the database seeds, migrations or .env change,
// so it is ETag-cacheable: repeat page loads revalidate with a 304 instead of
// re-downloading it. Battles, votes and every other endpoint stay no-store via
// json_response() - only this static-ish document opts into caching, and only
// for an hour, so a deploy can never strand a client on stale limits for long.
$payload = [
    'ok'          => true,
    'arenas'      => $arenas,
    'search_provider' => websearch_active_provider(),
    'categories'  => array_map(
        static fn (array $c): array => [
            'slug' => (string) $c['slug'],
            'label' => (string) $c['label'],
        ],
        $categories
    ),
    'presets'     => array_map(
        static fn (array $p): array => [
            'slug'   => (string) $p['slug'],
            'label'  => (string) $p['label'],
            // The preset's own text is sent so the UI can preview it. It is
            // server-authored seed data, not user input.
            'prompt' => (string) $p['prompt'],
        ],
        $presets
    ),
    'limits'      => [
        'prompt_max'        => prompt_limit_for_arena('text'),
        'prompt_max_by_arena' => [
            'default'  => prompt_limit_for_arena('text'),
            'document' => prompt_limit_for_arena('document'),
        ],
        'style_prompt_max'  => (int) STYLE_PROMPT_MAX,
        'temperature_min'   => (float) STYLE_TEMPERATURE_MIN,
        'temperature_max'   => (float) STYLE_TEMPERATURE_MAX,
        'temperature_step'  => 0.1,
        'default_temperature' => llm_temperature(),
        'max_tokens'        => llm_max_tokens(),
        'upload_max_bytes'  => MEDIA_MAX_BYTES(),
        'upload_mimes'      => array_keys(media_allowed_mimes()),
    ],
    'has_style'   => $presets !== [],
];
$etag = '"' . md5(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '"';
$noneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($noneMatch !== '') {
    foreach (explode(',', $noneMatch) as $candidate) {
        if (trim($candidate, " \t\"") === trim($etag, '"') || trim($candidate) === '*') {
            http_response_code(304);
            header('ETag: ' . $etag);
            header('Cache-Control: public, max-age=3600, must-revalidate');
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: DENY');
            header('X-XSS-Protection: 0');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
            if ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
                header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
            }
            exit;
        }
    }
}
// json_response() forces no-store, which is right for battles and votes but
// wrong for this static-ish document, so the 200 is emitted here instead of
// delegating to it. Same body encoding, same content type, different cache.
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=3600, must-revalidate');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 0');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
if ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
    header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
}
echo json_encode(
    $payload,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
);
exit;

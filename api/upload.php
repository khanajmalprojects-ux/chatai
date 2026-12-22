<?php
/**
 * POST /api/upload.php   (multipart/form-data)
 *
 * Accepts the images the Vision / Image-Edit / Video composers attach, and
 * returns a media id the client sends back as `media_ids` when it posts the
 * prompt to api/chat.php. Nothing here is trusted: the type is sniffed from the
 * bytes with getimagesize() (never from the client's filename or Content-Type),
 * the size and dimensions are bounded, and the stored filename is a sha256 of
 * the content, so a hostile name or extension cannot reach the filesystem.
 *
 * Rows are written with battle_id = 0 ("orphan"). api/chat.php claims them
 * through media_claim_orphans(), which only ever moves rows still at 0 - so an
 * id belonging to somebody else's battle cannot be stolen by guessing it.
 */
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/media.php';

require_method('POST');
require_proxy();

if (!rate_limit('upload_' . client_ip(), 30, 300)) {
    json_response(['error' => 'Too many uploads. Please wait a moment.'], 429);
}

if (!function_exists('media_upload_limit_bytes')) {
    function media_upload_limit_bytes(): int
    {
        return MEDIA_MAX_BYTES();
    }
}

$fields = $_FILES['files'] ?? $_FILES['file'] ?? $_FILES['image'] ?? null;
if ($fields === null) {
    // When the whole request body exceeds post_max_size PHP discards the parsed
    // body entirely, so $_FILES comes back empty even though a file was sent.
    // Without this check that surfaces as "No file was uploaded.", which sends
    // the user off to re-pick a file that was never the problem.
    $sentBytes = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postLimit = ini_bytes((string) ini_get('post_max_size'));
    if ($sentBytes > 0 && $postLimit > 0 && $sentBytes > $postLimit) {
        json_response([
            'error' => 'Upload is too large (request limit ' . format_bytes($postLimit) . ').',
            'max_bytes' => media_upload_limit_bytes(),
        ], 413);
    }
    json_response(['error' => 'No file was uploaded.'], 400);
}

// Normalise the single-file and multi-file shapes PHP produces.
$list = [];
if (is_array($fields['name'] ?? null)) {
    foreach (array_keys($fields['name']) as $i) {
        $list[] = [
            'name' => $fields['name'][$i],
            'type' => $fields['type'][$i] ?? '',
            'tmp_name' => $fields['tmp_name'][$i] ?? '',
            'error' => $fields['error'][$i] ?? UPLOAD_ERR_NO_FILE,
            'size' => $fields['size'][$i] ?? 0,
        ];
    }
} else {
    $list[] = $fields;
}

if ($list === []) {
    json_response(['error' => 'No file was uploaded.'], 400);
}

// Matches the client's cap. Four is also what api/chat.php will forward, so
// rejecting here beats silently dropping the extras.
if (count($list) > 4) {
    json_response(['error' => 'Attach at most 4 images.'], 400);
}

$stored = [];
$errors = [];
foreach ($list as $file) {
    // Surface PHP's own failure reasons rather than a generic message; a silent
    // "upload failed" on a 12MB photo is the single most confusing thing here.
    $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
        // PHP rejected the body before we ever saw it. ini_get() hands back the
        // shorthand ("2M"), so parse it rather than casting - otherwise the user
        // is told their limit is "2 KB" for a 2 MB one.
        $iniLimit = ini_bytes((string) ini_get('upload_max_filesize'));
        $appLimit = media_upload_limit_bytes();
        // Whichever ceiling actually bit is the one to quote. post_max_size can
        // be the smaller of the pair for multi-file requests.
        $effective = $iniLimit > 0 ? min($iniLimit, $appLimit) : $appLimit;
        $errors[] = 'Image is too large (server limit ' . format_bytes($effective) . ').';
        continue;
    }
    if ($code === UPLOAD_ERR_PARTIAL) {
        $errors[] = 'Upload was interrupted. Try again.';
        continue;
    }
    try {
        $stored[] = media_store_upload($file, 0, 1);
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}

if ($stored === []) {
    json_response([
        'error' => $errors[0] ?? 'Upload failed. Try again.',
        'errors' => $errors,
    ], 400);
}

json_response([
    'ok' => true,
    // The composer uploads one file per request and reads `data.media` as a
    // single object; `media_all` covers the multi-file shape.
    'media' => $stored[0],
    'media_all' => $stored,
    'errors' => $errors,
    'max_bytes' => media_upload_limit_bytes(),
]);

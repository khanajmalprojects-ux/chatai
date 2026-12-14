<?php
declare(strict_types=1);

/**
 * chataiopensource - uploads and battle media (Vision / Image-Edit / Image).
 *
 * Uploaded inputs live on disk under uploads/ (content-addressed filename, no
 * user input in the path) and are referenced from battle_media. Providers can
 * never fetch localhost, so multimodal calls send base64 data URLs built from
 * the stored bytes; the on-disk file is what our own UI serves back.
 */

if (!function_exists('MEDIA_MAX_BYTES')) {
    /**
     * Server-side upload ceiling.
     *
     * The default is 8 MB because that is what the composer accepts
     * client-side; a smaller default here would reject an attachment the UI had
     * already promised to accept, which reads as a broken upload rather than a
     * policy. Clamped to 256 KB .. 8 MB so a typo in .env cannot disable the
     * limit or make it absurd.
     */
    function MEDIA_MAX_BYTES(): int
    {
        return max(256 * 1024, min(8 * 1024 * 1024, env_int('CHATAIOPS_MAX_UPLOAD_BYTES', 8 * 1024 * 1024)));
    }
}

if (!function_exists('media_allowed_mimes')) {
    /** @return array<string,string> mime => extension */
    function media_allowed_mimes(): array
    {
        return [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'application/pdf' => 'pdf',
            'text/plain' => 'txt',
            'text/markdown' => 'md',
            'text/javascript' => 'js',
            'application/javascript' => 'js',
            'text/typescript' => 'ts',
            'application/typescript' => 'ts',
            'text/html' => 'html',
            'application/x-python-code' => 'py',
            'text/x-python' => 'py',
            'audio/mpeg' => 'mp3',
            'audio/wav' => 'wav',
            'audio/x-wav' => 'wav',
            'audio/mp3' => 'mp3',
        ];
    }
}

if (!function_exists('media_upload_dir')) {
    function media_upload_dir(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads';
    }
}

if (!function_exists('media_sniff_mime')) {
    /**
     * Sniff the MIME of an upload from its bytes. Falls back to the extension
     * when finfo and getimagesize both come back empty (which happens for
     * text/* and application/pdf files that lack a header).
     */
    function media_sniff_mime(string $path): ?string
    {
        $finfo = @finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path);
        if (is_string($finfo) && $finfo !== '') {
            return $finfo;
        }
        $info = @getimagesize($path);
        if (is_array($info) && isset($info['mime'])) {
            return $info['mime'];
        }
        $ext = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $byExt = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
            'md' => 'text/markdown',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
        ];
        return $byExt[$ext] ?? null;
    }
}

if (!function_exists('media_validate_upload')) {
    /**
     * Validate an uploaded image by content, never by client-supplied name.
     *
     * @param array{tmp_name?:string,size?:int,error?:int} $file $_FILES entry.
     * @return array{ok:bool,error?:string,mime?:string,ext?:string,bytes?:int}
     */
    function media_validate_upload(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'error' => 'No file was uploaded.'];
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            return ['ok' => false, 'error' => 'Upload failed. Try again.'];
        }
        $bytes = (int) (filesize($tmp) ?: 0);
        if ($bytes <= 0 || $bytes > MEDIA_MAX_BYTES()) {
            return ['ok' => false, 'error' => 'Files must be under ' . (int) (MEDIA_MAX_BYTES() / 1024) . ' KB.'];
        }
        $allowed = media_allowed_mimes();
        $mime = media_sniff_mime($tmp);
        if ($mime === null || !isset($allowed[$mime])) {
            return ['ok' => false, 'error' => 'JPEG, PNG, WebP, GIF, PDF, TXT or MD only.'];
        }
        $skipImageChecks = in_array($mime, [
                'application/pdf',
                'text/plain',
                'text/markdown',
                'application/javascript',
                'text/typescript',
                'application/typescript',
                'text/html',
                'application/x-python-code',
                'text/x-python',
                'audio/mpeg',
                'audio/wav',
                'audio/x-wav',
                'audio/mp3',
            ], true);
        if (!$skipImageChecks) {
            $info = @getimagesize($tmp);
            if ($info === false || ($info[0] ?? 0) <= 0 || ($info[1] ?? 0) <= 0 || ($info[0] ?? 0) > 8000 || ($info[1] ?? 0) > 8000) {
                return ['ok' => false, 'error' => 'Image dimensions look invalid.'];
            }
        }
        return ['ok' => true, 'mime' => $mime, 'ext' => $allowed[$mime], 'bytes' => $bytes];
    }
}

if (!function_exists('media_store_upload')) {
    /**
     * Move a validated upload into uploads/ and record it as a prompt-side
     * input row. Returns the public URL our UI serves.
     *
     * @return array{id:int,url:string,mime:string}
     * @throws RuntimeException
     */
    function media_store_upload(array $file, int $battleId, int $turnIndex = 1): array
    {
        $check = media_validate_upload($file);
        if (!$check['ok']) {
            throw new RuntimeException($check['error'] ?? 'Invalid upload.');
        }
        $tmp = (string) $file['tmp_name'];
        $dir = media_upload_dir();
        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            throw new RuntimeException('Upload storage is unavailable.');
        }
        $sha = hash_file('sha256', $tmp);
        $name = $sha . '.' . $check['ext'];
        $dest = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($dest)) {
            // move_uploaded_file in production, rename in tests (no HTTP upload).
            $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dest) : rename($tmp, $dest);
            if (!$moved) {
                throw new RuntimeException('Could not store the upload.');
            }
        }
        @chmod($dest, 0644);
        $url = 'uploads/' . $name;
        $pdo = db();
        $stmt = $pdo->prepare(
            "INSERT INTO battle_media (battle_id, turn_index, side, url, mime, kind)
             VALUES (:battle_id, :turn_index, 'prompt', :url, :mime, 'input')"
        );
        $stmt->execute([
            ':battle_id' => $battleId,
            ':turn_index' => $turnIndex,
            ':url' => $url,
            ':mime' => $check['mime'],
        ]);
        return ['id' => (int) $pdo->lastInsertId(), 'url' => $url, 'mime' => (string) $check['mime']];
    }
}

if (!function_exists('media_prompt_inputs')) {
    /**
     * Uploaded input images for one turn, oldest first. Served to our UI as
     * URLs; sent to providers as data URLs via media_data_urls().
     *
     * @return list<array{id:int,url:string,mime:string}>
     */
    function media_prompt_inputs(int $battleId, int $turnIndex = 1): array
    {
        $stmt = db()->prepare(
            "SELECT id, url, mime FROM battle_media
              WHERE battle_id = :battle_id AND turn_index = :turn_index
                AND side = 'prompt' AND kind = 'input'
              ORDER BY id ASC"
        );
        $stmt->execute([':battle_id' => $battleId, ':turn_index' => $turnIndex]);
        $rows = $stmt === false ? [] : $stmt->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (int) $row['id'], 'url' => (string) $row['url'], 'mime' => (string) $row['mime']];
        }
        return $out;
    }
}

if (!function_exists('media_data_urls')) {
    /**
     * Base64 data URLs for provider calls (providers cannot fetch localhost).
     * Skips files that vanished; caps at 4 images per turn.
     *
     * @param list<array{id:int,url:string,mime:string}> $inputs
     * @return list<string>
     */
    function media_data_urls(array $inputs): array
    {
        $out = [];
        foreach (array_slice($inputs, 0, 4) as $input) {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . ltrim((string) $input['url'], '/');
            if (!is_file($path)) {
                continue;
            }
            $bytes = @file_get_contents($path);
            if (!is_string($bytes) || $bytes === '') {
                continue;
            }
            $mime = (string) ($input['mime'] ?? 'image/jpeg');
            $out[] = 'data:' . $mime . ';base64,' . base64_encode($bytes);
        }
        return $out;
    }
}

if (!function_exists('media_claim_orphans')) {
    /**
     * Attach orphan uploads (battle_id 0, from api/upload.php) to a battle
     * turn. Only orphans are claimable - ids already owned by another battle
     * are ignored, so one client can never steal another's uploads.
     *
     * @param list<int> $ids
     * @return list<array{id:int,url:string,mime:string}>
     */
    function media_claim_orphans(array $ids, int $battleId, int $turnIndex = 1): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === [] || $battleId <= 0) {
            return [];
        }
        $ids = array_slice($ids, 0, 4);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $pdo = db();
        $stmt = $pdo->prepare(
            "UPDATE battle_media SET battle_id = ?, turn_index = ?
              WHERE battle_id = 0 AND side = 'prompt' AND kind = 'input' AND id IN ({$placeholders})"
        );
        $stmt->execute([$battleId, $turnIndex, ...$ids]);
        return media_prompt_inputs($battleId, $turnIndex);
    }
}

if (!function_exists('media_attach_output')) {
    /**
     * Record a generated image/video URL (remote provider URL or data URL) as
     * a side output. Data URLs over 1.5MB are refused - the provider URL
     * should be stored instead, since votes rows carry the full history.
     *
     * @return array{id:int,url:string}|null Null when the URL is unusable.
     */
    function media_attach_output(int $battleId, int $turnIndex, string $side, string $url, string $mime = ''): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, 'data:')) {
            if (strlen($url) > 1500000) {
                return null;
            }
            if ($mime === '' && preg_match('#^data:(image/[a-z+]+)#', $url, $m)) {
                $mime = $m[1];
            }
        } elseif (validate_url($url) === null) {
            return null;
        }
        $side = $side === 'b' ? 'b' : 'a';
        $stmt = db()->prepare(
            "INSERT INTO battle_media (battle_id, turn_index, side, url, mime, kind)
             VALUES (:battle_id, :turn_index, :side, :url, :mime, 'output')"
        );
        $stmt->execute([
            ':battle_id' => $battleId,
            ':turn_index' => $turnIndex,
            ':side' => $side,
            ':url' => mb_substr($url, 0, 1500000, 'UTF-8'),
            ':mime' => mb_substr($mime !== '' ? $mime : 'image/png', 0, 64, 'UTF-8'),
        ]);
        return ['id' => (int) db()->lastInsertId(), 'url' => $url];
    }
}

if (!function_exists('media_outputs_for_battle')) {
    /**
     * Generated outputs for a battle, grouped by side then turn.
     *
     * @return array{a:list<array{url:string,mime:string,turn_index:int}>,b:list<array{url:string,mime:string,turn_index:int}>}
     */
    function media_outputs_for_battle(int $battleId): array
    {
        $stmt = db()->prepare(
            "SELECT side, url, mime, turn_index FROM battle_media
              WHERE battle_id = :battle_id AND kind = 'output'
              ORDER BY turn_index ASC, id ASC"
        );
        $stmt->execute([':battle_id' => $battleId]);
        $rows = $stmt === false ? [] : $stmt->fetchAll();
        $out = ['a' => [], 'b' => []];
        foreach ($rows as $row) {
            $side = $row['side'] === 'b' ? 'b' : 'a';
            $out[$side][] = [
                'url' => (string) $row['url'],
                'mime' => (string) $row['mime'],
                'turn_index' => (int) $row['turn_index'],
            ];
        }
        return $out;
    }
}

if (!function_exists('media_fetch_citations')) {
    /**
     * Stored citations for a battle, grouped by side.
     *
     * @return array{a:list<array{url:string,title:string,snippet:string}>,b:list<array{url:string,title:string,snippet:string}>}
     */
    function media_fetch_citations(int $battleId): array
    {
        $stmt = db()->prepare(
            'SELECT side, url, title, snippet FROM citations WHERE vote_id = :id ORDER BY turn_index ASC, id ASC'
        );
        $stmt->execute([':id' => $battleId]);
        $rows = $stmt === false ? [] : $stmt->fetchAll();
        $out = ['a' => [], 'b' => []];
        foreach ($rows as $row) {
            $side = $row['side'] === 'b' ? 'b' : 'a';
            $out[$side][] = [
                'url' => (string) $row['url'],
                'title' => (string) $row['title'],
                'snippet' => (string) $row['snippet'],
            ];
        }
        return $out;
    }
}

if (!function_exists('media_store_citations')) {
    /**
     * Store the same grounding sources for both sides (fairness: identical
     * evidence, like the identical system prompt).
     */
    function media_store_citations(int $battleId, int $turnIndex, array $results): void
    {
        if ($results === []) {
            return;
        }
        $pdo = db();
        $stmt = $pdo->prepare(
            'INSERT INTO citations (vote_id, turn_index, side, url, title, snippet)
             VALUES (:vote_id, :turn_index, :side, :url, :title, :snippet)'
        );
        foreach (['a', 'b'] as $side) {
            foreach ($results as $row) {
                $stmt->execute([
                    ':vote_id' => $battleId,
                    ':turn_index' => $turnIndex,
                    ':side' => $side,
                    ':url' => mb_substr((string) $row['url'], 0, 2000, 'UTF-8'),
                    ':title' => clean_text((string) ($row['title'] ?? ''), 200),
                    ':snippet' => clean_text((string) ($row['snippet'] ?? ''), 500),
                ]);
            }
        }
    }
}

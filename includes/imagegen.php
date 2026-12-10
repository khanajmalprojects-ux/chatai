<?php
declare(strict_types=1);

/**
 * chataiopensource - local image/video placeholders (LMArena parity).
 *
 * Real image/video generation needs paid provider keys. Like the text
 * `arena-*` mocks, these deterministic SVG placeholders let every image and
 * video arena battle run end-to-end today: two visibly different outputs per
 * model, votable, stored in battle_media. When a real media provider key is
 * configured, api/chat.php prefers it and only falls back here.
 */

if (!function_exists('imagegen_placeholder')) {
    /**
     * Deterministic SVG data URL. Seed varies per model+prompt+side so A and
     * B never look identical.
     *
     * $anonymous suppresses the visible model name. The name is still used for
     * the seed, deliberately: that is what makes the two columns look different,
     * and that difference is a legitimate signal. The name itself is not -
     * printing it inside the image told the voter which column was which model
     * before they had voted, which defeats the entire arena.
     */
    function imagegen_placeholder(string $modelName, string $prompt, string $side, string $arena = 'image', bool $anonymous = false): string
    {
        $seed = crc32($modelName . '|' . $prompt . '|' . $side . '|' . $arena);
        $hueA = $seed % 360;
        $hueB = ($hueA + 60 + ($seed % 80)) % 360;
        $label = mb_substr(trim($prompt) !== '' ? trim($prompt) : 'Untitled', 0, 60, 'UTF-8');
        $label = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="400">'
            . '<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1">'
            . '<stop offset="0" stop-color="hsl(' . $hueA . ',60%,55%)"/>'
            . '<stop offset="1" stop-color="hsl(' . $hueB . ',65%,40%)"/>'
            . '</linearGradient></defs>'
            . '<rect width="640" height="400" fill="url(#g)"/>'
            . '<circle cx="' . (80 + ($seed % 480)) . '" cy="' . (70 + (($seed >> 8) % 200)) . '" r="' . (30 + ($seed % 60)) . '" fill="rgba(255,255,255,.35)"/>'
            . '<text x="24" y="370" font-family="sans-serif" font-size="14" fill="rgba(255,255,255,.85)">' . $label . '</text>'
            . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}

if (!function_exists('imagegen_mock_result')) {
    /**
     * @param bool $anonymous Omit the model name from the note. The arena is
     *        blind until the vote, and naming the placeholder in the caption
     *        de-anonymised the column before the voter had decided anything.
     * @return array{ok:bool,text:string,error:?string,status:int,latency_ms:int,raw:string,images:list<string>}
     */
    function imagegen_mock_result(array $model, string $prompt, string $side, string $arena = 'image', bool $anonymous = false): array
    {
        $name = (string) ($model['name'] ?? 'Local model');
        $url = imagegen_placeholder($name, $prompt, $side, $arena, $anonymous);
        $noun = $arena === 'video' ? 'video' : 'image';
        return [
            'ok' => true,
            'text' => 'Generated ' . $noun . ' for: ' . mb_substr(trim($prompt), 0, 200, 'UTF-8'),
            'error' => null,
            'status' => 200,
            'latency_ms' => random_int(80, 250),
            'raw' => '',
            'images' => [$url],
        ];
    }
}

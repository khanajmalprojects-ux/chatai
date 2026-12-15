<?php
/**
 * Probe every configured live provider with a one-token request and report
 * which ones actually answer. Run from the project root:
 *   php tests/probe_providers.php
 */

require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/llm.php';

$pdo = db();
$stmt = $pdo->query(
    "SELECT id, name, provider, api_model_id, api_endpoint, api_key_env_var
     FROM models
     WHERE provider <> 'local'
     ORDER BY provider, name"
);

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$results = [];

foreach ($rows as $m) {
    $key = env((string) $m['api_key_env_var']);
    if ($key === null || $key === '') {
        $results[] = [$m, 'NO_KEY', null];
        continue;
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $m['api_endpoint'],
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'model'      => $m['api_model_id'],
            'messages'   => [['role' => 'user', 'content' => 'Say OK']],
            'max_tokens' => 8,
        ]),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    llm_apply_ca_bundle($ch);

    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0) {
        $results[] = [$m, 'CURL_ERR_' . $errno . ': ' . curl_error($ch), $code];
        continue;
    }
    if ($code !== 200) {
        $results[] = [$m, 'HTTP_' . $code . ': ' . substr((string) $body, 0, 160), $code];
        continue;
    }
    $json = json_decode((string) $body, true);
    if (!is_array($json)) {
        $results[] = [$m, 'BAD_JSON: ' . substr((string) $body, 0, 160), $code];
        continue;
    }
    $text = llm_extract_text($json);
    if ($text === '') {
        $results[] = [$m, 'NO_TEXT: ' . substr((string) $body, 0, 160), $code];
        continue;
    }
    $results[] = [$m, 'OK', trim(substr((string) $text, 0, 40))];
}

$ok = 0;
foreach ($results as [$m, $status, $detail]) {
    if ($status === 'OK') {
        $ok++;
        printf("  OK    %-36s %-12s %s\n", $m['name'], $m['provider'], $detail);
    } else {
        printf("  FAIL  %-36s %-12s %s\n", $m['name'], $m['provider'], $status);
    }
}
printf("\n%d/%d live models answered.\n", $ok, count($results));

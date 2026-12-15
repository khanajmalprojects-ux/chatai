<?php
require_once __DIR__ . '/../includes/env.php';

$ch = curl_init('https://openrouter.ai/api/v1/models');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
$d = json_decode((string) curl_exec($ch), true);

$free = array_filter($d['data'], static fn ($m) => str_ends_with($m['id'], ':free'));
foreach ($free as $m) {
    $arch = $m['architecture'] ?? [];
    $in = $arch['input_modalities'] ?? [];
    printf(
        "%-48s ctx=%-9s in=%-22s out=%s\n",
        $m['id'],
        (string) ($m['context_length'] ?? '?'),
        implode(',', $in),
        implode(',', $arch['output_modalities'] ?? [])
    );
}

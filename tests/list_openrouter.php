<?php
require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/db.php';

$pdo = db();
$stmt = $pdo->query("SELECT id, name, provider, api_endpoint, api_model_id FROM models WHERE provider = 'OpenRouter' ORDER BY name");
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
    printf("%-36s %-12s %-42s %s\n", $m['name'], $m['provider'], $m['api_endpoint'], $m['api_model_id']);
}

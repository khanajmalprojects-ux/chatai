<?php
declare(strict_types=1);

/**
 * CLI: manage api_keys rows (issue / revoke / list).
 *
 * This is an operator tool for the server's own provider keys. It never
 * prints a full key: issue prints only the prefix, and list masks everything.
 *
 * Usage:
 *   php tools/api_key_admin.php issue <prefix> <allowed_tools> <quota_usd_per_day> [--key <fullkey>]
 *   php tools/api_key_admin.php revoke <prefix>
 *   php tools/api_key_admin.php list
 *
 *   prefix        - the key prefix used to match incoming requests (e.g. gsk_)
 *   allowed_tools - comma-separated tool names (e.g. web_search,calculator)
 *   quota_usd_per_day - daily spend cap in USD; 0 = unlimited, -1 = blocked
 *   --key         - optional full key; its sha256 is stored as key_hash so the
 *                   row authenticates by hash rather than by prefix alone
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/api_keys.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$args = array_slice($_SERVER['argv'] ?? [], 1);
$cmd = $args[0] ?? '';

if ($cmd === 'issue') {
    $prefix = $args[1] ?? '';
    $tools = $args[2] ?? '';
    $quota = (float) ($args[3] ?? 0);
    $fullKey = '';
    foreach ($args as $i => $a) {
        if ($a === '--key' && isset($args[$i + 1])) {
            $fullKey = $args[$i + 1];
            break;
        }
    }
    if ($prefix === '' || $tools === '') {
        fwrite(STDERR, "Usage: php tools/api_key_admin.php issue <prefix> <allowed_tools> <quota_usd_per_day> [--key <fullkey>]\n");
        exit(2);
    }
    if (api_key_lookup($prefix) !== null) {
        fwrite(STDERR, "A key row already exists for prefix '{$prefix}'.\n");
        exit(2);
    }
    db_exec(
        'INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, key_hash, reset_day)
         VALUES (?, ?, ?, ?, ?)',
        [$prefix, $tools, $quota, $fullKey !== '' ? hash('sha256', $fullKey) : '', '']
    );
    $row = api_key_lookup($prefix);
    echo "Issued key row for prefix '{$prefix}' (id={$row['id']}, tools={$tools}, quota={$quota}).\n";
    echo "key_hash stored: " . ($row['key_hash'] !== '' ? 'yes' : 'no (prefix-only, transitional)') . "\n";
    exit(0);
}

if ($cmd === 'revoke') {
    $prefix = $args[1] ?? '';
    if ($prefix === '') {
        fwrite(STDERR, "Usage: php tools/api_key_admin.php revoke <prefix>\n");
        exit(2);
    }
    // Match by prefix directly: api_key_lookup() verifies the key_hash, which
    // requires the full key, but revocation is by prefix alone.
    $row = db_row('SELECT id, prefix FROM api_keys WHERE prefix = ?', [$prefix]);
    if ($row === null) {
        fwrite(STDERR, "No key row exists for prefix '{$prefix}'.\n");
        exit(2);
    }
    db_exec('DELETE FROM api_keys WHERE id = ?', [(int) $row['id']]);
    echo "Revoked key row for prefix '{$prefix}' (id={$row['id']}).\n";
    exit(0);
}

if ($cmd === 'list') {
    $rows = db_all('SELECT id, prefix, allowed_tools, quota_usd_per_day, spend_usd_today, key_hash, reset_day FROM api_keys ORDER BY id');
    if ($rows === []) {
        echo "No api_keys rows.\n";
        exit(0);
    }
    printf("  %-6s %-16s %-30s %-10s %-12s %-10s %s\n", 'ID', 'PREFIX', 'TOOLS', 'QUOTA', 'SPEND', 'RESET_DAY', 'HASH');
    foreach ($rows as $row) {
        $hash = (string) ($row['key_hash'] ?? '');
        printf("  %-6s %-16s %-30s %-10s %-12s %-10s %s\n",
            (int) $row['id'],
            (string) $row['prefix'],
            (string) $row['allowed_tools'],
            (float) $row['quota_usd_per_day'],
            (float) $row['spend_usd_today'],
            (string) $row['reset_day'],
            $hash === '' ? 'no' : 'yes');
    }
    exit(0);
}

fwrite(STDERR, "Unknown command: {$cmd}\n");
fwrite(STDERR, "Usage:\n");
fwrite(STDERR, "  php tools/api_key_admin.php issue <prefix> <allowed_tools> <quota_usd_per_day> [--key <fullkey>]\n");
fwrite(STDERR, "  php tools/api_key_admin.php revoke <prefix>\n");
fwrite(STDERR, "  php tools/api_key_admin.php list\n");
exit(2);

<?php
declare(strict_types=1);

/**
 * PHP half of migrations/20261223_seed_api_keys.sql.
 *
 * Seeds the api_keys table with one row per provider key env var in .env, so
 * the P1.2 quota / hash-verification machinery is live instead of inert.
 *
 * Why: includes/api_keys.php has been designed (sha256-of-full-key,
 * hash_equals, api_key_daily_reset, UTC daily rollover) but the table was
 * empty, so every provider call fell through to "BYOK" and no quota was ever
 * enforced. This migration creates one row per provider key with:
 *   * a 12-char prefix (the stored prefix, used to FIND the candidate row)
 *   * the sha256 of the full key (the actual VERIFICATION credential)
 *   * allowed_tools = '*' (chat + web_search + imagegen + video all allowed)
 *   * quota_usd_per_day = 0 (unlimited; the operator can tighten later)
 *   * reset_day = today's UTC day
 *
 * Idempotency: keyed on prefix. A re-run is a no-op if the prefix already
 * exists. A key that was rotated in .env after the first run is re-hashed.
 *
 * The full key is read from .env at migrate time and never written to the
 * database or the log. Only its sha256 hash is stored.
 *
 * Apply with: php migrate.php
 */

require_once __DIR__ . '/../includes/env.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/cost_guard.php';
require_once __DIR__ . '/../includes/api_keys.php';

/**
 * @return array<string,string> env var name => full key value (only non-empty)
 */
function seed_api_key_envs(): array
{
    $vars = [
        'CHATAIOPS_GROQ_API_KEY', 'CHATAIOPS_GROQ_API_KEY_2', 'CHATAIOPS_GROQ_API_KEY_EXTRA',
        'CHATAIOPS_OPENROUTER_API_KEY', 'CHATAIOPS_OPENROUTER_API_KEY_2', 'CHATAIOPS_OPENROUTER_API_KEY_3',
        'CHATAIOPS_GEMINI_API_KEY', 'CHATAIOPS_GEMINI_API_KEY_2',
        'CHATAIOPS_MISTRAL_API_KEY', 'CHATAIOPS_MISTRAL_API_KEY_2',
        'CHATAIOPS_COHERE_API_KEY', 'CHATAIOPS_COHERE_API_KEY_2',
        'CHATAIOPS_DEEPSEEK_API_KEY', 'CHATAIOPS_DEEPSEEK_V4_API_KEY',
        'CHATAIOPS_SAMBANOVA_API_KEY', 'CHATAIOPS_SAMBANOVA_API_KEY_2',
        'CHATAIOPS_TOGETHER_API_KEY', 'CHATAIOPS_FIREWORKS_API_KEY',
        'CHATAIOPS_CEREBRAS_API_KEY', 'CHATAIOPS_NVIDIA_API_KEY', 'CHATAIOPS_NVIDIA_SAFETY_API_KEY',
        'CHATAIOPS_AI21_API_KEY', 'CHATAIOPS_ANYSCALE_API_KEY', 'CHATAIOPS_XAI_API_KEY',
        'CHATAIOPS_HUGGINGFACE_API_KEY', 'CHATAIOPS_INCEPTION_API_KEY',
        'CHATAIOPS_CLOUDFLARE_API_KEY', 'CHATAIOPS_CLOUDFLARE_API_KEY_2', 'CHATAIOPS_CLOUDFLARE_API_KEY_3',
        'CHATAIOPS_KILO_API_KEY', 'CHATAIOPS_KIRA_API_KEY',
        'CHATAIOPS_UNIKEY_API_KEY', 'CHATAIOPS_UNIKEY_API_KEY_2',
        'CHATAIOPS_UNOROUTER_API_KEY', 'CHATAIOPS_UNOROUTER_API_KEY_2',
        'CHATAIOPS_TOKENHARBOR_API_KEY', 'CHATAIOPS_TOKENHARBOR_API_KEY_2',
        'CHATAIOPS_LLMGATEWAY_API_KEY', 'CHATAIOPS_XKIRO_API_KEY', 'CHATAIOPS_EXPERIENTIAL_API_KEY',
        'CHATAIOPS_DAHL_API_KEY', 'CHATAIOPS_APINEX_API_KEY', 'CHATAIOPS_KIOSAPI_API_KEY',
        'CHATAIOPS_TEAMOROUTER_API_KEY', 'CHATAIOPS_AGNES_API_KEY', 'CHATAIOPS_NARAROUTER_API_KEY',
        'CHATAIOPS_REQUESTY_API_KEY', 'CHATAIOPS_META_LLM_API_KEY', 'CHATAIOPS_CLICKUP_API_KEY',
        'CHATAIOPS_ASSEMBLYAI_API_KEY',
    ];
    $out = [];
    foreach ($vars as $var) {
        $val = (string) (env($var) ?? '');
        if ($val !== '') {
            $out[$var] = $val;
        }
    }
    return $out;
}

$pdo = get_db();
$envs = seed_api_key_envs();
$today = cost_guard_day();

// Fetch existing prefixes so we can skip already-seeded rows.
$existing = $pdo->query("SELECT prefix FROM api_keys")->fetchAll(PDO::FETCH_COLUMN);
$existing = array_map('strval', $existing);

$seeded = 0;
$skipped = 0;
foreach ($envs as $var => $fullKey) {
    // The prefix is the first 12 chars of the full key, upper-cased for
    // consistency. A Groq key (gsk_...) gets "GSK_" + 8 chars.
    $prefix = strtoupper(substr($fullKey, 0, 12));
    if (in_array($prefix, $existing, true)) {
        // Already present. Re-hash if the key has been rotated.
        $row = $pdo->prepare("SELECT key_hash, id FROM api_keys WHERE prefix = ?");
        $row->execute([$prefix]);
        $r = $row->fetch(PDO::FETCH_ASSOC);
        $newHash = hash('sha256', $fullKey);
        if ($r && ((string)($r['key_hash'] ?? '')) !== $newHash) {
            $pdo->prepare("UPDATE api_keys SET key_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$newHash, (int)($r['id'] ?? 0)]);
            $seeded++;
        } else {
            $skipped++;
        }
        continue;
    }
    $pdo->prepare(
        "INSERT INTO api_keys (prefix, allowed_tools, quota_usd_per_day, spend_usd_today, key_hash, reset_day)
         VALUES (?, '*', 0, 0, ?, ?)"
    )->execute([$prefix, hash('sha256', $fullKey), $today]);
    $existing[] = $prefix;
    $seeded++;
}

printf("[20261223_seed_api_keys] seeded=%d skipped=%d (total provider keys found in .env: %d)\n",
    $seeded, $skipped, count($envs));

return [];

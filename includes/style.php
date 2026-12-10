<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/helpers.php';
// Pure function definitions at include time, and it supplies llm_temperature() /
// llm_max_tokens() so the server-side defaults live in exactly one place.
require_once __DIR__ . '/llm.php';

/**
 * chataiopensource - composer style controls.
 *
 * LMArena's composer lets the user set a temperature and, optionally, a system
 * prompt ("style") before sending a prompt. This module owns the rules for
 * turning untrusted request data into the two things the rest of the app needs:
 *
 *   - a $style array for includes/llm.php (temperature / max_tokens), and
 *   - a system prompt string to prepend to the user's own.
 *
 * Two rules matter for the arena to stay fair:
 *
 *   1. In battle mode the resolved style is applied to *both* models. Comparing
 *      two models under different sampling settings would make the vote
 *      meaningless, so style is resolved once per request and shared.
 *   2. An unknown preset slug falls back to the default rather than erroring.
 *      The client is echoing back a value it may have cached from an older
 *      deploy; a stale slug should not fail an otherwise fine battle.
 */

/** Longest custom style prompt accepted, in characters. */
if (!defined('STYLE_PROMPT_MAX')) {
    define('STYLE_PROMPT_MAX', 600);
}

/** Bounds for the user-facing temperature dial. */
if (!defined('STYLE_TEMPERATURE_MIN')) {
    define('STYLE_TEMPERATURE_MIN', 0.0);
}
if (!defined('STYLE_TEMPERATURE_MAX')) {
    define('STYLE_TEMPERATURE_MAX', 2.0);
}

if (!function_exists('style_db')) {
    /**
     * The database handle, or null when the database is not available.
     *
     * The page templates deliberately do not load includes/db.php, because it
     * opens the connection at include time. Checking for the function is what
     * lets a page render the style picker (and quietly omit it) instead of
     * erroring on a missing connection.
     */
    function style_db(): ?object
    {
        if (!function_exists('db')) {
            return null;
        }
        try {
            return db();
        } catch (Throwable) {
            return null;
        }
    }
}

if (!function_exists('fetch_style_presets')) {
    /**
     * Every composer preset, in display order.
     *
     * Returns an empty list when the database is not migrated yet, so a page can
     * render without the style picker rather than erroring.
     *
     * @return list<array{slug:string,label:string,prompt:string}>
     */
    function fetch_style_presets(): array
    {
        $pdo = style_db();
        if ($pdo === null) {
            return [];
        }
        try {
            $stmt = $pdo->query('SELECT slug, label, prompt FROM style_presets ORDER BY sort_order, id');
        } catch (Throwable) {
            return [];
        }

        $presets = [];
        foreach ($stmt->fetchAll() as $row) {
            $presets[] = [
                'slug'   => (string) $row['slug'],
                'label'  => (string) $row['label'],
                'prompt' => (string) $row['prompt'],
            ];
        }
        return $presets;
    }
}

if (!function_exists('style_preset')) {
    /**
     * Look up one preset by slug.
     *
     * @return array{slug:string,label:string,prompt:string}|null
     */
    function style_preset(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if ($slug === '') {
            return null;
        }
        foreach (fetch_style_presets() as $preset) {
            if ($preset['slug'] === $slug) {
                return $preset;
            }
        }
        return null;
    }
}

if (!function_exists('style_parse_temperature')) {
    /**
     * Clamp a client-supplied temperature into the supported range.
     *
     * Returns null when the client did not ask for a specific value, which the
     * caller should treat as "use the server default" - that is different from
     * asking for 0.
     */
    function style_parse_temperature(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_scalar($value) || is_bool($value)) {
            return null;
        }
        // Check the float cases before casting to string: (string) NAN raises a
        // warning in PHP, so the is_nan()/is_infinite() guard has to come first.
        if (is_float($value) && (is_nan($value) || is_infinite($value))) {
            return null;
        }
        if (!is_numeric((string) $value)) {
            return null;
        }
        $float = (float) $value;
        if (is_nan($float) || is_infinite($float)) {
            return null;
        }
        return max(STYLE_TEMPERATURE_MIN, min(STYLE_TEMPERATURE_MAX, $float));
    }
}

if (!function_exists('style_resolve_system_prompt')) {
    /**
     * Combine the chosen preset with any free-text prompt the user typed.
     *
     * Both are sanitised and length-capped before they can become a system
     * message. Returns null when there is nothing to say, so the caller can pass
     * null through to the LLM layer and avoid sending an empty system message.
     */
    function style_resolve_system_prompt(mixed $presetSlug, mixed $customPrompt): ?string
    {
        $parts = [];

        $preset = is_scalar($presetSlug) ? style_preset((string) $presetSlug) : null;
        if ($preset !== null && trim($preset['prompt']) !== '') {
            $parts[] = trim($preset['prompt']);
        }

        if (is_scalar($customPrompt)) {
            $custom = clean_text((string) $customPrompt, STYLE_PROMPT_MAX);
            if ($custom !== '') {
                $parts[] = $custom;
            }
        }

        if ($parts === []) {
            return null;
        }
        // Preset first, then the user's own words, so an explicit instruction
        // from the user is the most recent thing the model reads.
        return clean_text(implode("\n\n", $parts), STYLE_PROMPT_MAX * 2);
    }
}

if (!function_exists('style_resolve')) {
    /**
     * Turn raw request data into the style a battle should run under.
     *
     * The result is passed to llm_call_pair()/llm_call_one() and stored on the
     * vote, so a battle can be reproduced later.
     *
     * @param array<string,mixed> $data Request body.
     * @return array{
     *     temperature: float,
     *     max_tokens: int,
     *     preset: string,
     *     prompt: string,
     *     system: ?string
     * }
     */
    function style_resolve(array $data): array
    {
        $presetSlug = is_scalar($data['style_preset'] ?? null)
            ? strtolower(trim((string) $data['style_preset']))
            : '';
        $preset = $presetSlug !== '' ? style_preset($presetSlug) : null;
        // An unrecognised slug is treated as "no preset chosen" rather than an
        // error: the client may be replaying a value from an older deploy.
        $presetSlug = $preset['slug'] ?? 'default';

        $system = style_resolve_system_prompt(
            $presetSlug,
            $data['style_prompt'] ?? null
        );

        $temperature = style_parse_temperature($data['temperature'] ?? null);
        $custom = is_scalar($data['style_prompt'] ?? null)
            ? clean_text((string) $data['style_prompt'], STYLE_PROMPT_MAX)
            : '';

        return [
            'temperature' => $temperature ?? llm_temperature(),
            'max_tokens'  => llm_max_tokens(),
            'preset'      => $presetSlug,
            // Stored sanitised, not raw: this value goes into the database and
            // into the admin UI, so it must not carry control characters or
            // unbounded length.
            'prompt'      => $custom,
            'system'      => $system,
        ];
    }
}

if (!function_exists('style_llm_args')) {
    /**
     * The $style array for includes/llm.php.
     *
     * Always concrete, never null: llm_build_payload() falls back to the
     * environment defaults for anything absent, and we want the value that was
     * actually stored on the battle to be the value that was actually sent.
     *
     * @param array{temperature?:float,max_tokens?:int} $style
     * @return array{temperature:float,max_tokens:int}
     */
    function style_llm_args(array $style): array
    {
        return [
            'temperature' => style_parse_temperature($style['temperature'] ?? null) ?? llm_temperature(),
            'max_tokens'  => max(16, min(8192, (int) ($style['max_tokens'] ?? llm_max_tokens()))),
        ];
    }
}

if (!function_exists('style_feedback_reasons')) {
    /**
     * The feedback reasons that make sense for a given outcome.
     *
     * @param string $outcome 'winner' | 'tie' | 'both_bad'
     * @return list<array{slug:string,label:string,applies_to:string}>
     */
    function style_feedback_reasons(string $outcome): array
    {
        // A both-bad vote is judged on why *both* failed; a tie and a normal win
        // are judged on the comparison itself.
        $wanted = match ($outcome) {
            'both_bad' => ['both'],
            'tie'      => ['either'],
            default    => ['winner', 'either'],
        };

        $pdo = style_db();
        if ($pdo === null) {
            return [];
        }
        try {
            $stmt = $pdo->query('SELECT slug, label, applies_to FROM vote_reasons ORDER BY sort_order, id');
        } catch (Throwable) {
            return [];
        }

        $reasons = [];
        foreach ($stmt->fetchAll() as $row) {
            if (!in_array((string) $row['applies_to'], $wanted, true)) {
                continue;
            }
            $reasons[] = [
                'slug'       => (string) $row['slug'],
                'label'      => (string) $row['label'],
                'applies_to' => (string) $row['applies_to'],
            ];
        }
        return $reasons;
    }
}

if (!function_exists('style_feedback_context')) {
    /**
     * Map a stored vote onto the feedback reason set it should be asked about.
     *
     * @param array<string,mixed> $battle Row from the votes table.
     */
    function style_feedback_context(array $battle): string
    {
        if ((int) ($battle['both_bad'] ?? 0) === 1) {
            return 'both_bad';
        }
        $winner = $battle['winner_id'] ?? null;
        if ($winner === null) {
            return 'tie';
        }
        return (int) $winner === (int) $battle['model_a_id'] ? 'winner_a' : 'winner_b';
    }
}

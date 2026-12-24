<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/cli_sqlite.php';
require_once __DIR__ . '/arena.php';
// For STYLE_PROMPT_MAX, used to cap the custom style prompt on insert. Safe to
// load here: style.php only defines functions and pulls in nothing that opens a
// database, so there is no circular-include problem.
require_once __DIR__ . '/style.php';
// migrate.php owns schema introspection (migrate_columns / PRAGMA table_info).
// It is required here rather than at each call site because the call sites are
// feature-gating on column presence, and a caller that forgot the require used to
// throw an Error that a `catch (Throwable)` silently swallowed - which turned
// "this database has no price column" into "prices do not exist", quietly
// disabling the price filter and every model metadata field gated behind it.
// migrate.php itself only defines functions and pulls in env.php + helpers.php,
// both already loaded above, so this cannot cycle.
require_once __DIR__ . '/migrate.php';

/**
 * chataiopensource - PDO/SQLite connection and model data access.
 *
 * One shared connection per request. On failure a RuntimeException is thrown;
 * the API entrypoints convert that into a JSON error and the page endpoints
 * render a notice, so callers never have to null-check the handle.
 *
 * The connection is lazy: including this file never touches the filesystem, so
 * page endpoints can safely require it and check db_is_ready() first.
 */

if (!function_exists('chataiopens_db_file')) {
    function chataiopens_db_file(): string
    {
        $path = env('CHATAIOPS_DB_PATH');
        if ($path === null || $path === '') {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database.db';
        }
        // Resolve relative paths against the project root.
        if ($path[0] !== DIRECTORY_SEPARATOR && !preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . $path;
        }
        return $path;
    }
}

if (!function_exists('db')) {
    /** @throws RuntimeException when the connection cannot be established */
    function db(): object
    {
        $pdo = $GLOBALS['chataiopens_db_connection'] ?? null;
        if ($pdo instanceof PDO || $pdo instanceof CliSqlite) {
            return $pdo;
        }

        $file = chataiopens_db_file();
        $dir = dirname($file);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new RuntimeException('Database directory is missing or not writable: ' . $dir);
        }
        if (!file_exists($file)) {
            throw new RuntimeException(
                'Database not found (' . basename($file) . '). Initialise it with: sqlite3 '
                . basename($file) . ' < schema.sql'
            );
        }

        $drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
        if (in_array('sqlite', $drivers, true)) {
            try {
                $pdo = new PDO('sqlite:' . $file, null, null, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                    PDO::ATTR_TIMEOUT            => 5,
                ]);
            } catch (PDOException) {
                throw new RuntimeException('Could not open the SQLite database. Is the pdo_sqlite extension installed?');
            }
            $pdo->exec('PRAGMA foreign_keys = ON');
            // Shared hosting often sits on NFS, where WAL sidecars (-wal/-shm)
            // can lock or vanish mid-request. CHATAIOPS_DB_JOURNAL=delete opts
            // back into rollback-journal mode: slightly slower under write
            // concurrency, but immune to sidecar weirdness. Anything else
            // falls back to WAL.
            $journal = strtolower(trim((string) (env('CHATAIOPS_DB_JOURNAL', 'wal') ?? 'wal')));
            $desiredMode = $journal === 'delete' ? 'DELETE' : 'WAL';
            $pdo->exec('PRAGMA journal_mode = ' . $desiredMode);
            $effective = strtoupper((string) ($pdo->query('PRAGMA journal_mode')->fetchColumn() ?: ''));
            if ($desiredMode === 'WAL' && $effective !== 'WAL') {
                // The filesystem refused WAL (NFS, some shared-hosting overlays).
                // Fall back to the delete (rollback) journal and record why.
                $pdo->exec('PRAGMA journal_mode = DELETE');
                $effective = strtoupper((string) ($pdo->query('PRAGMA journal_mode')->fetchColumn() ?: ''));
                error_log('[db] requested WAL journal mode, but the filesystem refused; fell back to DELETE (effective: ' . $effective . ')');
            }
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $sync = strtolower(trim((string) (env('CHATAIOPS_DB_SYNCHRONOUS', 'normal') ?? 'normal')));
            $pdo->exec('PRAGMA synchronous = ' . ($sync === 'full' ? 'FULL' : ($sync === 'off' ? 'OFF' : 'NORMAL')));
            $GLOBALS['chataiopens_db_connection'] = $pdo;
            return $pdo;
        }

        $hasCliSqlite = is_executable('/usr/bin/sqlite3')
            || is_executable('/usr/local/bin/sqlite3')
            || (class_exists('CliSqlite') && CliSqlite::binary() !== null);
        if (!$hasCliSqlite) {
            throw new RuntimeException('Could not open the SQLite database. Is the pdo_sqlite extension installed?');
        }

        $pdo = CliSqlite::instance($file);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $journal = strtolower(trim((string) (env('CHATAIOPS_DB_JOURNAL', 'wal') ?? 'wal')));
        $desiredMode = $journal === 'delete' ? 'DELETE' : 'WAL';
        $pdo->exec('PRAGMA journal_mode = ' . $desiredMode);
        $effective = strtoupper((string) ($pdo->query('PRAGMA journal_mode')->fetchAll()[0]['journal_mode'] ?? ''));
        if ($desiredMode === 'WAL' && $effective !== 'WAL') {
            $pdo->exec('PRAGMA journal_mode = DELETE');
            $effective = strtoupper((string) ($pdo->query('PRAGMA journal_mode')->fetchAll()[0]['journal_mode'] ?? ''));
            error_log('[db] requested WAL journal mode, but the filesystem refused; fell back to DELETE (effective: ' . $effective . ')');
        }
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $GLOBALS['chataiopens_db_connection'] = $pdo;
        return $pdo;
    }
}

if (!function_exists('db_close')) {
    /** Release the shared connection. Useful for isolated CLI test databases. */
    function db_close(): void
    {
        unset($GLOBALS['chataiopens_db_connection']);
    }
}

if (!function_exists('get_db')) {
    /**
     * Back-compat wrapper for the original api/ layer, which was written
     * against get_db() before db() became the canonical name.
     *
     * Returns the shared PDO handle, or emits a JSON error and exits when the
     * database is missing or unreadable, so API callers get a clean 500 with
     * an actionable message instead of a fatal error.
     */
    function get_db(): object
    {
        try {
            return db();
        } catch (Throwable $e) {
            if (is_api_request()) {
                json_error($e->getMessage(), 500);
            }
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo $e->getMessage();
            exit;
        }
    }
}

if (!function_exists('db_is_ready')) {
    function db_is_ready(): bool
    {
        try {
            $stmt = db()->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('models','votes')");
            return $stmt !== false && count($stmt->fetchAll()) === 2;
        } catch (Throwable) {
            return false;
        }
    }
}

if (!function_exists('db_exec')) {
    /**
     * Run a write and return the number of affected rows.
     *
     * @param array<int|string,mixed> $params
     */
    function db_exec(string $sql, array $params = []): int
    {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }
}

if (!function_exists('db_row')) {
    /**
     * Fetch a single row as an associative array, or null when there is none.
     *
     * @param array<int|string,mixed> $params
     * @return array<string,mixed>|null
     */
    function db_row(string $sql, array $params = []): ?array
    {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('db_all')) {
    /**
     * Fetch every matching row.
     *
     * @param array<int|string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    function db_all(string $sql, array $params = []): array
    {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return is_array($rows) ? $rows : [];
    }
}

if (!function_exists('db_table_exists')) {
    function db_table_exists(object $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1"
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->execute([$table]);
        return $stmt->fetch() !== false;
    }
}

if (!function_exists('db_columns')) {
    /**
     * Column names for a table, or an empty list when the table does not exist.
     *
     * This exists so a caller can feature-gate an optional column without
     * wrapping the introspection in `catch (Throwable)`. That pattern is
     * actively harmful here: a bare catch converts "the helper isn't loaded" and
     * "this table has no such column" into the same silent false, so a wiring
     * mistake looks exactly like an old database. A missing table is a real,
     * expected condition and is the only thing that returns [].
     *
     * @return list<string>
     */
    function db_columns(object $pdo, string $table): array
    {
        if (!db_table_exists($pdo, $table)) {
            return [];
        }
        return migrate_columns($pdo, $table);
    }
}

/**
 * The api/ layer uses a bare `$pdo` global rather than calling a getter, so
 * publish the shared handle here and let those files work unchanged. get_db()
 * converts a connection failure into a clean JSON 500, so a missing database or
 * a missing pdo_sqlite extension surfaces as an actionable message instead of a
 * fatal error.
 *
 * Only published for API requests. get_db() ends the request with a plain-text
 * 500 when it cannot connect, which is right for api/*.php but would abort a
 * page before it could render - datasets.php is a page that reads the database
 * and falls back to zeroes. Pages therefore include this file safely and gate
 * every read on db_is_ready(). (Each api/ entrypoint also assigns $pdo itself,
 * so nothing depends on this fallback.)
 */
if (!isset($pdo) && is_api_request()) {
    $pdo = get_db();
}

/* ------------------------------------------------------------------ *
 * Model data access
 * ------------------------------------------------------------------ */

if (!function_exists('fetch_model')) {
    /**
     * @return array<string,mixed>|null
     */
    function fetch_model(int $id): ?array
    {
        $stmt = db()->prepare('SELECT * FROM models WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }
}

if (!function_exists('model_provider_supported')) {
    function model_provider_supported(array $model): bool
    {
        $provider = strtolower((string) ($model['provider'] ?? ''));
        if ($provider === '' || $provider === 'local') {
            return true;
        }
        return in_array($provider, [
            'groq',
            'openrouter',
            'google',
            'gemini',
            'mistral',
            'cohere',
            'openai',
            'together',
            'openai-compatible',
            // LMArena-parity text providers (previously skipped despite .env keys).
            'deepseek',
            'sambanova',
            'fireworks',
            'cerebras',
            'nvidia',
            'ai21',
            'anyscale',
            'xai',
            // Media / search providers for image / video / grounded arenas.
            'replicate',
            'stability',
            'huggingface',
            'fal',
            // Verified free-tier chat providers (keys live-tested 2026-09-29).
            'github',
            'inception',
            'cloudflare',
            // Gateways with live-tested free tiers (2026-12-20).
            'unorouter',
            'tokenharbor',
        ], true);
    }
}

if (!function_exists('model_has_key')) {
    function model_has_key(array $model): bool
    {
        $endpoint = (string) ($model['api_endpoint'] ?? '');
        $provider = strtolower((string) ($model['provider'] ?? ''));
        if (!model_provider_supported($model)) {
            return false;
        }
        if (str_starts_with($endpoint, 'local://') || $provider === 'local') {
            return true;
        }
        $key = env((string) ($model['api_key_env_var'] ?? ''));
        return $key !== null && $key !== '';
    }
}

if (!function_exists('fetch_ready_models')) {
    /**
     * Active models whose API key env var resolves to a non-empty value.
     * The env check happens in PHP because .env values live outside the DB.
     *
     * $arena optionally restricts to models that can actually fight there:
     * vision needs supports_vision, image/image-edit need model_type image,
     * video needs model_type video. Search grounding is server-side text, so
     * every chat model qualifies. Text-family arenas exclude image/video
     * models. Unknown columns default so pre-migration rows keep working.
     *
     * @return array<int,array<string,mixed>> Model rows keyed by list index.
     */
    function fetch_ready_models(?string $arena = null): array
    {
        $stmt = db()->query('SELECT * FROM models WHERE active = 1 ORDER BY id ASC');
        $models = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            if (!model_has_key($row)) {
                continue;
            }
            // Free models only: skip any row that charges per token.
            // Platform is open-source/free — paid providers are never served.
            if (model_has_cost($row)) {
                continue;
            }
            if ($arena !== null && !model_can_fight($row, $arena)) {
                continue;
            }
            // Skip models currently in a failure cooldown so a battle never
            // opens on a provider that is down or out of credit. The circuit
            // breaker closes on the next success, so a temporarily rate-limited
            // model returns to the pool automatically. On a fresh install
            // (no health rows) nothing is excluded.
            if (function_exists('health_is_open') && health_is_open((int) $row['id'])) {
                continue;
            }
            $models[] = $row;
        }
        return $models;
    }
}

if (!function_exists('model_has_cost')) {
    /**
     * True when the model row must not be served on the server's own key.
     *
     * Fail-closed: a price we do not know is treated as a cost, never as
     * free. Only an explicit 0 on BOTH input and output means "genuinely
     * free". A NULL price casts to 0.0 in PHP, so the old `?? 0` form read
     * unknown pricing as free and let unpriced models into the free pool.
     */
    function model_has_cost(array $model): bool
    {
        $in = $model['input_price_per_1M'] ?? null;
        $out = $model['output_price_per_1M'] ?? null;
        if ($in === null || $out === null) return true; // unknown = ineligible
        return (float) $in > 0 || (float) $out > 0;
    }
}

if (!function_exists('model_can_fight')) {
    /**
     * Whether one model row is usable in an arena. Pure: safe for tests.
     */
    function model_can_fight(array $model, string $arena): bool
    {
        $type = (string) ($model['model_type'] ?? 'chat');
        if ($type === '') {
            $type = 'chat';
        }
        return match (arena_normalize($arena)) {
            'vision' => ((int) ($model['supports_vision'] ?? 0)) === 1,
            'image', 'image-edit' => $type === 'image',
            'video' => $type === 'video',
            // Agent models (the Agent Arena) run the tool-use loop.
            'agents' => $type === 'agent',
            // Search grounding is injected server-side as text; any chat or
            // router model can answer from it.
            'search' => $type === 'chat' || $type === 'router',
            // Audio arena: any chat/router model can answer about an audio
            // prompt (transcription/description is text output).
            'audio' => $type === 'chat' || $type === 'router',
            default => $type === 'chat' || $type === 'router',
        };
    }
}

if (!function_exists('model_display_name')) {
    /**
     * Codename-aware display name (LMArena parity: pre-release models battle
     * under a codename so the leaderboard never leaks the real identity).
     * Admin screens show the real name; everything public uses this.
     */
    function model_display_name(array $model): string
    {
        if (((int) ($model['is_codename'] ?? 0)) === 1) {
            $label = trim((string) ($model['codename_label'] ?? ''));
            return $label !== '' ? $label : 'Codename model';
        }
        return (string) ($model['name'] ?? 'Unknown model');
    }
}

if (!function_exists('pick_two_random_models')) {
    /**
     * Pick two distinct models at random. $exclude lets a retry avoid the same
     * pairing as a battle that just failed.
     *
     * @param array<int,array<string,mixed>> $models
     * @param int[] $exclude Model ids to skip entirely.
     * @return array{0:array<string,mixed>,1:array<string,mixed>}|null Null when fewer than 2 models are usable.
     */
    function pick_two_random_models(array $models, array $exclude = []): ?array
    {
        $pool = $models;
        if ($exclude !== [] && count($models) > 2) {
            $pool = array_values(array_filter(
                $pool,
                static fn (array $m): bool => !in_array((int) $m['id'], $exclude, true)
            ));
        }
        if (count($pool) < 2) {
            return null;
        }

        $keys = array_keys($pool);
        $i = random_int(0, count($keys) - 1);
        $j = random_int(0, count($keys) - 2);
        if ($j >= $i) {
            $j++;
        }

        return [$pool[$keys[$i]], $pool[$keys[$j]]];
    }
}

if (!function_exists('pick_fallback_model')) {
    /**
     * Choose a replacement for a model that just failed.
     *
     * This is the most safety-critical selection in the app, because whatever it
     * returns will be shown to a voter as though it came from the model that was
     * actually asked for. The rules are therefore strict:
     *
     *   - Same arena, so a vision model is never swapped for a text-only one.
     *   - Never a router. A router has no stable identity, so a vote attached to
     *     it would corrupt the leaderboard.
     *   - Never a model in cooldown, which is the whole point of the health
     *     store: the first thing to avoid is the provider that just failed.
     *   - Never a model without a usable API key, because that is a guaranteed
     *     second failure inside the same request.
     *   - Prefer a different provider to the one that failed. A different model
     *     on the same exhausted account fails exactly the same way, so spreading
     *     across providers is what actually buys resilience.
     *
     * @param array<string,mixed> $failed  The model that just errored.
     * @param string              $arena   Arena the replacement must be able to serve.
     * @param int[]               $exclude Model ids already in play or already tried.
     * @return array<string,mixed>|null Null when nothing usable is left.
     */
    function pick_fallback_model(array $failed, string $arena = 'text', array $exclude = []): ?array
    {
        try {
            $candidates = fetch_ready_models_for_arena($arena);
        } catch (Throwable $e) {
            return null;
        }
        if ($candidates === []) {
            return null;
        }

        $failedId       = (int) ($failed['id'] ?? 0);
        $failedProvider = strtolower(trim((string) ($failed['provider'] ?? '')));
        $excluded = array_map('intval', $exclude);
        $excluded[] = $failedId;
        $excluded = array_values(array_unique(array_filter(
            $excluded,
            static fn (int $id): bool => $id > 0
        )));

        $sameProvider  = [];
        $otherProvider = [];
        foreach ($candidates as $model) {
            $id = (int) ($model['id'] ?? 0);
            if ($id <= 0 || in_array($id, $excluded, true)) {
                continue;
            }
            if (($model['model_type'] ?? 'chat') === 'router') {
                continue;
            }
            if (health_is_open($id)) {
                continue;
            }
            if (!model_has_key($model)) {
                continue;
            }
            $provider = strtolower(trim((string) ($model['provider'] ?? '')));
            if ($failedProvider !== '' && $provider === $failedProvider) {
                $sameProvider[] = $model;
            } else {
                $otherProvider[] = $model;
            }
        }

        // Off a different provider first, since that is the one likely to work.
        // Same-provider is a last resort but still beats showing an error.
        $pool = $otherProvider !== [] ? $otherProvider : $sameProvider;
        if ($pool === []) {
            return null;
        }

        // Among equally healthy options prefer the better-rated one: it is the
        // likeliest to produce a genuinely good answer, which is what the vote is
        // actually measuring.
        usort($pool, static function (array $a, array $b): int {
            return (float) ($b['elo_rating'] ?? 0) <=> (float) ($a['elo_rating'] ?? 0);
        });

        // Randomise within the top few. Always returning the single best-rated
        // stand-in would mean one outage pushed every battle onto one model and
        // quietly skewed the leaderboard in its favour.
        $top = array_slice($pool, 0, 5);
        return $top[random_int(0, count($top) - 1)];
    }
}

if (!function_exists('pick_router_model')) {
    /**
     * Pick a router for "Max" mode.
     *
     * A router is a model whose provider chooses the underlying model per
     * request, so Max answers without a fixed identity. That makes it usable as
     * a single-model endpoint but useless as a rated comparison: there is no
     * stable model to attach a vote to, which is why the caller records it as
     * unranked.
     *
     * The highest-rated ready router wins. Unlike Battle - where anonymity is
     * the point and the draw should be uniform - Max is a deliberate request
     * for the best available router, so biasing towards the strongest one is the
     * intent rather than a leak.
     *
     * @param array<int,array<string,mixed>> $models Already filtered to the arena and to models with keys.
     * @return array<string,mixed>|null Null when the arena has no usable router.
     */
    function pick_router_model(array $models): ?array
    {
        $routers = array_values(array_filter(
            $models,
            static fn (array $m): bool => (string) ($m['model_type'] ?? 'chat') === 'router'
        ));
        if ($routers === []) {
            return null;
        }

        // A router in cooldown is skipped in favour of a healthy one. This matters
        // more than the rating sort: Max mode deliberately refuses to substitute,
        // so picking a router that is known to be returning 402 is the difference
        // between Max working and Max being broken, and a rating cannot express
        // "this account has no credit" the way a circuit breaker can.
        $healthy = array_values(array_filter(
            $routers,
            static fn (array $m): bool => !health_is_open((int) ($m['id'] ?? 0))
        ));
        $pool = $healthy !== [] ? $healthy : $routers;

        usort($pool, static fn (array $a, array $b): int => (float) ($b['elo_rating'] ?? 0) <=> (float) ($a['elo_rating'] ?? 0));
        return $pool[0];
    }
}

if (!function_exists('log_conversation')) {
    /** Append-only audit log of every (model, prompt, response) exchange. */
    function log_conversation(int $modelId, string $prompt, string $response): void
    {
        $stmt = db()->prepare('INSERT INTO conversations (model_id, prompt, response) VALUES (:model_id, :prompt, :response)');
        $stmt->execute([
            ':model_id' => $modelId,
            ':prompt'    => clean_text($prompt, 4000),
            ':response'  => clean_text($response, 20000),
        ]);
    }
}

/* ------------------------------------------------------------------ *
 * Categories
 * ------------------------------------------------------------------ */

if (!function_exists('fetch_categories')) {
    /**
     * All leaderboard categories, in display order.
     *
     * @return array<int,array{slug:string,label:string,sort_order:int}>
     */
    function fetch_categories(): array
    {
        $stmt = db()->query('SELECT slug, label, sort_order FROM categories ORDER BY sort_order ASC, label ASC');
        return $stmt === false ? [] : $stmt->fetchAll();
    }
}

if (!function_exists('is_valid_category')) {
    function is_valid_category(string $slug): bool
    {
        static $slugs = null;
        if ($slugs === null) {
            $slugs = array_column(fetch_categories(), 'slug');
        }
        return in_array($slug, $slugs, true);
    }
}

if (!function_exists('fetch_arenas')) {
    /**
     * All ranked arenas, in display order. Falls back to the code registry
     * when the table is missing (unmigrated DB), so pages never fatal.
     *
     * @return array<int,array{slug:string,label:string,modality:string,ranked:int,description:string,sort_order:int}>
     */
    function fetch_arenas(): array
    {
        try {
            $stmt = db()->query('SELECT slug, label, modality, ranked, description, sort_order FROM arenas ORDER BY sort_order ASC, label ASC');
            $rows = $stmt === false ? [] : $stmt->fetchAll();
            if ($rows !== []) {
                return $rows;
            }
        } catch (Throwable) {
            // fall through to registry
        }
        require_once __DIR__ . '/arena.php';
        return array_map(static fn (array $a): array => [
            'slug' => $a['slug'],
            'label' => $a['label'],
            'modality' => $a['modality'],
            'ranked' => $a['ranked'] ? 1 : 0,
            'description' => $a['description'],
            'sort_order' => $a['sort_order'],
        ], arena_registry());
    }
}

if (!function_exists('fetch_ready_models_for_arena')) {
    /**
     * Ready models filtered for an arena (capability-strict):
     * - vision: supports_vision models plus local chat demos (answer blind).
     * - image / image-edit: model_type image only (real generators + demo).
     * - video: model_type video only.
     * - text-family (text/code/webdev/search/copilot/document): chat + router.
     *
     * @return array<int,array<string,mixed>>
     */
    function fetch_ready_models_for_arena(string $arena): array
    {
        $isLocal = static function (array $m): bool {
            $provider = strtolower((string) ($m['provider'] ?? ''));
            $endpoint = (string) ($m['api_endpoint'] ?? '');
            return $provider === 'local' || str_starts_with($endpoint, 'local://');
        };
        $all = fetch_ready_models();
        $arena = arena_normalize($arena);
        if ($arena === 'vision') {
            return array_values(array_filter($all, static function (array $m) use ($isLocal): bool {
                if (((int) ($m['supports_vision'] ?? 0)) === 1) {
                    return true;
                }
                return $isLocal($m) && (($m['model_type'] ?? 'chat') === 'chat');
            }));
        }
        if ($arena === 'image' || $arena === 'image-edit') {
            return array_values(array_filter($all, static fn (array $m): bool => (($m['model_type'] ?? 'chat') === 'image')));
        }
        if ($arena === 'video') {
            return array_values(array_filter($all, static fn (array $m): bool => (($m['model_type'] ?? 'chat') === 'video')));
        }
        if ($arena === 'agents') {
            return array_values(array_filter($all, static fn (array $m): bool => (($m['model_type'] ?? 'chat') === 'agent')));
        }
        return array_values(array_filter($all, static fn (array $m): bool => in_array(($m['model_type'] ?? 'chat'), ['chat', 'router'], true)));
    }
}

/* ------------------------------------------------------------------ *
 * Battles
 * ------------------------------------------------------------------ */

if (!function_exists('fetch_battle')) {
    /**
     * A single battle row, or null.
     *
     * @return array<string,mixed>|null
     */
    function fetch_battle(int $id): ?array
    {
        $stmt = db()->prepare('SELECT * FROM votes WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }
}

if (!function_exists('fetch_battle_turns')) {
    /**
     * Every turn of a battle, oldest first.
     *
     * @return array<int,array<string,mixed>>
     */
    function fetch_battle_turns(int $battleId): array
    {
        $stmt = db()->prepare('SELECT * FROM battle_turns WHERE battle_id = :id ORDER BY turn_index ASC');
        $stmt->execute([':id' => $battleId]);
        return $stmt->fetchAll();
    }
}

if (!function_exists('battle_history_for_llm')) {
    /**
     * Flatten a battle's turns into an OpenAI-style message list so follow-up
     * prompts keep context. The last turn is excluded - the caller supplies the
     * new prompt separately.
     *
     * Each side receives only its own prior assistant messages. Sharing the
     * rival's answers would leak the other response into this model's context
     * and could change follow-up behavior.
     *
     * @param 'a'|'b'|null $side
     * @return array<int,array{role:string,content:string}>
     */
    function battle_history_for_llm(int $battleId, int $excludeFromIndex = PHP_INT_MAX, ?string $side = null): array
    {
        $side = $side === null ? null : strtolower($side);
        if ($side !== null && $side !== 'a' && $side !== 'b') {
            throw new InvalidArgumentException('History side must be "a", "b", or null.');
        }

        $turns = fetch_battle_turns($battleId);
        $history = [];
        foreach ($turns as $turn) {
            if ((int) $turn['turn_index'] >= $excludeFromIndex) {
                continue;
            }
            $prompt = (string) $turn['prompt'];
            $history[] = ['role' => 'user', 'content' => $prompt];
            $a = trim((string) ($turn['response_a'] ?? ''));
            $b = trim((string) ($turn['response_b'] ?? ''));
            if (($side === null || $side === 'a') && $a !== '') {
                $history[] = ['role' => 'assistant', 'content' => $a];
            }
            if (($side === null || $side === 'b') && $b !== '') {
                $history[] = ['role' => 'assistant', 'content' => $b];
            }
        }
        return $history;
    }
}

if (!function_exists('battle_is_voted')) {
    /**
     * A battle is complete when it has a timestamped vote, an explicit winner,
     * or a both-bad verdict. Winner IDs alone also count because votes created
     * before voted_at existed did not set a timestamp.
     *
     * @param array<string,mixed> $battle
     */
    function battle_is_voted(array $battle): bool
    {
        if (($battle['voted_at'] ?? null) !== null && (string) $battle['voted_at'] !== '') {
            return true;
        }
        if (($battle['winner_id'] ?? null) !== null && (string) $battle['winner_id'] !== '') {
            return true;
        }
        return ((int) ($battle['both_bad'] ?? 0)) === 1;
    }
}

if (!function_exists('start_battle')) {
    /**
     * Create a battle row plus its first turn.
     *
     * The style arguments are optional so existing callers keep working; they
     * record the composer settings the battle was run under, which is what makes
     * a vote reproducible later. They are metadata only - nothing about the
     * stored responses or the Elo update depends on them.
     *
     * @param array<string,mixed> $modelA
     * @param array<string,mixed> $modelB
     * @return int The new battle id.
     */
    function start_battle(
        array $modelA,
        array $modelB,
        string $prompt,
        string $category,
        ?float $temperature,
        ?int $maxTokens,
        string $stylePreset = 'default',
        string $stylePrompt = '',
        string $arena = 'text'
    ): int {
        require_once __DIR__ . '/arena.php';
        $arena = arena_normalize($arena);
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $cols = db_columns($pdo, 'votes');
            $hasArena = $cols === [] || in_array('arena_slug', $cols, true);
            $insert = $pdo->prepare(
                $hasArena
                ? 'INSERT INTO votes
                    (model_a_id, model_b_id, winner_id, prompt, response_a, response_b,
                     category, arena_slug, both_bad, turns, temperature, max_tokens,
                     style_preset, style_prompt, client_ip)
                  VALUES
                    (:a, :b, NULL, :prompt, NULL, NULL, :category, :arena, 0, 1, :temp, :max,
                     :preset, :sprompt, :ip)'
                : 'INSERT INTO votes
                    (model_a_id, model_b_id, winner_id, prompt, response_a, response_b,
                     category, both_bad, turns, temperature, max_tokens,
                     style_preset, style_prompt, client_ip)
                 VALUES
                    (:a, :b, NULL, :prompt, NULL, NULL, :category, 0, 1, :temp, :max,
                     :preset, :sprompt, :ip)'
            );
            $params = [
                ':a'        => (int) $modelA['id'],
                ':b'        => (int) $modelB['id'],
                ':prompt'   => clean_text($prompt, 4000),
                ':category' => $category,
                ':temp'     => $temperature,
                ':max'      => $maxTokens,
                ':preset'   => clean_text($stylePreset, 60),
                ':sprompt'  => clean_text($stylePrompt, STYLE_PROMPT_MAX),
                ':ip'       => substr(client_ip(), 0, 45),
            ];
            if ($hasArena) { $params[':arena'] = $arena; }
            $insert->execute($params);
            $pdo->commit();
            // lastInsertId() MUST be read after commit(). The CliSqlite
            // fallback buffers writes until commit() and only then reads
            // last_insert_rowid() back, so reading it inside the transaction
            // always yields 0 and every downstream battle_id is broken.
            $battleId = (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $battleId;
    }
}

if (!function_exists('append_battle_turn')) {
    /**
     * Record a turn's responses and keep the battle row's denormalised copy of
     * the latest responses in sync. Increments votes.turns.
     */
    function append_battle_turn(
        int $battleId,
        int $turnIndex,
        string $prompt,
        ?string $responseA,
        ?string $responseB,
        ?string $errorA = null,
        ?string $errorB = null
    ): void {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $turn = $pdo->prepare(
                'INSERT INTO battle_turns (battle_id, turn_index, prompt, response_a, response_b, error_a, error_b)
                 VALUES (:battle_id, :turn_index, :prompt, :response_a, :response_b, :error_a, :error_b)'
            );
            $turn->execute([
                ':battle_id'  => $battleId,
                ':turn_index' => $turnIndex,
                ':prompt'     => clean_text($prompt, 4000),
                ':response_a' => $responseA === null ? null : clean_text($responseA, 20000),
                ':response_b' => $responseB === null ? null : clean_text($responseB, 20000),
                ':error_a'    => $errorA === null ? null : clean_text($errorA, 500),
                ':error_b'    => $errorB === null ? null : clean_text($errorB, 500),
            ]);

            $update = $pdo->prepare(
                'UPDATE votes
                    SET response_a = :a, response_b = :b, turns = :turns, prompt = :prompt
                  WHERE id = :id'
            );
            $update->execute([
                ':a'      => $responseA === null ? null : clean_text($responseA, 20000),
                ':b'      => $responseB === null ? null : clean_text($responseB, 20000),
                ':turns'  => $turnIndex,
                ':prompt' => clean_text($prompt, 4000),
                ':id'     => $battleId,
            ]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('vote_counters')) {
    /**
     * Increment wins/losses/ties for one model row.
     *
     * @param array<string,mixed> $model
     * @return array{wins:int,losses:int,ties:int}
     */
    function vote_counters(array $model, string $result): array
    {
        return [
            'wins'   => (int) $model['wins']   + ($result === 'win' ? 1 : 0),
            'losses' => (int) $model['losses'] + ($result === 'loss' ? 1 : 0),
            'ties'   => (int) $model['ties']   + ($result === 'tie' ? 1 : 0),
        ];
    }
}

if (!function_exists('vote_integrity_check')) {
    /**
     * Check whether a vote from this IP is allowed under integrity controls.
     *
     * Enforces:
     *   - Per-IP daily vote cap (CHATAIOPS_VOTE_DAILY_CAP, default 50).
     *   - Repeat-pair throttle: cannot vote the same model pair twice in
     *     CHATAIOPS_VOTE_PAIR_THROTTLE_SECONDS (default 86400 = 24h).
     *
     * The IP is never stored raw: ip_hash = sha256(client_ip + salt).
     *
     * @return array{allowed:bool,remaining:int,reason:string|null}
     *           allowed  - true when the vote may proceed
     *           remaining - votes left today (0 when capped)
     *           reason   - human-readable denial reason, or null when allowed
     */
    function vote_integrity_check(string $ipHash, int $modelAId, int $modelBId): array
    {
        $today = date('Y-m-d');
        $cap = (int) env('CHATAIOPS_VOTE_DAILY_CAP', '50');
        $throttleSeconds = (int) env('CHATAIOPS_VOTE_PAIR_THROTTLE_SECONDS', '86400');
        $pair = (string) min($modelAId, $modelBId) . ':' . (string) max($modelAId, $modelBId);
        $now = time();

        $row = db_row(
            'SELECT vote_count, last_pair, last_pair_ts
               FROM vote_integrity
              WHERE ip_hash = ? AND vote_date = ?',
            [$ipHash, $today]
        );

        if ($row !== null) {
            $voteCount = (int) ($row['vote_count'] ?? 0);
            if ($voteCount >= $cap) {
                return ['allowed' => false, 'remaining' => 0, 'reason' => 'daily vote cap reached'];
            }
            $lastPair = (string) ($row['last_pair'] ?? '');
            $lastPairTs = (int) ($row['last_pair_ts'] ?? 0);
            if ($lastPair === $pair && ($now - $lastPairTs) < $throttleSeconds) {
                return ['allowed' => false, 'remaining' => max(0, $cap - $voteCount - 1), 'reason' => 'repeat-pair throttle'];
            }
        }

        return ['allowed' => true, 'remaining' => max(0, $cap - 1), 'reason' => null];
    }
}

if (!function_exists('vote_integrity_record')) {
    /**
     * Record a vote in the integrity table: increment the daily counter and
     * update the last-pair throttle marker.
     *
     * Call this only after the vote claim has been won (post-commit).
     */
    function vote_integrity_record(string $ipHash, int $modelAId, int $modelBId): void
    {
        $today = date('Y-m-d');
        $pair = (string) min($modelAId, $modelBId) . ':' . (string) max($modelAId, $modelBId);
        $now = time();

        db_exec(
            'INSERT INTO vote_integrity (ip_hash, vote_date, vote_count, last_pair, last_pair_ts)
             VALUES (?, ?, 1, ?, ?)
             ON CONFLICT(ip_hash, vote_date) DO UPDATE SET
                 vote_count = vote_count + 1,
                 last_pair = ?,
                 last_pair_ts = ?',
            [$ipHash, $today, $pair, $now, $pair, $now]
        );
    }
}

if (!function_exists('record_vote')) {
    /**
     * Persist a vote and apply the Elo update inside a single transaction.
     * Used by endpoints that own the whole vote lifecycle (as opposed to
     * api/vote.php, which drives the maths itself via process_vote()).
     *
     * @param array<string,mixed> $modelA
     * @param array<string,mixed> $modelB
     * @return array{vote_id:int,elo:array<string,mixed>,a:array<string,mixed>,b:array<string,mixed>}
     */
    function record_vote(array $modelA, array $modelB, string $outcome, string $prompt, ?string $responseA, ?string $responseB): array
    {
        require_once __DIR__ . '/elo.php';
        $pdo = db();
        $elo = apply_elo_vote($modelA, $modelB, $outcome);

        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare(
                'INSERT INTO votes (model_a_id, model_b_id, winner_id, prompt, response_a, response_b)
                 VALUES (:model_a_id, :model_b_id, :winner_id, :prompt, :response_a, :response_b)'
            );
            $insert->execute([
                ':model_a_id' => (int) $modelA['id'],
                ':model_b_id' => (int) $modelB['id'],
                ':winner_id'  => $elo['winner_id'],
                ':prompt'     => clean_text($prompt, 4000),
                ':response_a' => $responseA === null ? null : clean_text($responseA, 20000),
                ':response_b' => $responseB === null ? null : clean_text($responseB, 20000),
            ]);

            // Re-read inside the transaction so concurrent votes cannot clobber wins/losses.
            $lock = $pdo->prepare('SELECT id, elo_rating, wins, losses, ties FROM models WHERE id IN (:a, :b)');
            $lock->execute([':a' => (int) $modelA['id'], ':b' => (int) $modelB['id']]);
            $current = [];
            foreach ($lock->fetchAll() as $row) {
                $current[(int) $row['id']] = $row;
            }
            if (count($current) !== 2) {
                throw new RuntimeException('One of the models no longer exists.');
            }

            $freshA = $current[(int) $modelA['id']];
            $freshB = $current[(int) $modelB['id']];
            // Ratings may have shifted since the caller read them - recompute on fresh values.
            $elo = apply_elo_vote($freshA, $freshB, $outcome);

            $update = $pdo->prepare(
                'UPDATE models SET elo_rating = :elo, wins = :wins, losses = :losses, ties = :ties WHERE id = :id'
            );
            $counterA = vote_counters($freshA, $outcome === 'a' ? 'win' : ($outcome === 'b' ? 'loss' : 'tie'));
            $counterB = vote_counters($freshB, $outcome === 'b' ? 'win' : ($outcome === 'a' ? 'loss' : 'tie'));

            $update->execute([
                ':elo' => $elo['rating_a'], ':wins' => $counterA['wins'],
                ':losses' => $counterA['losses'], ':ties' => $counterA['ties'],
                ':id' => (int) $freshA['id'],
            ]);
            $update->execute([
                ':elo' => $elo['rating_b'], ':wins' => $counterB['wins'],
                ':losses' => $counterB['losses'], ':ties' => $counterB['ties'],
                ':id' => (int) $freshB['id'],
            ]);

            $pdo->commit();
            // After commit() for the same reason as start_battle(): the CliSqlite
            // fallback can only report the new rowid once the buffered insert has
            // actually been flushed. Reading it earlier always returns 0.
            $voteId = (int) $pdo->lastInsertId();
            // Invalidate the leaderboard/standings caches now that ratings moved.
            bump_data_version();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'vote_id' => $voteId,
            'elo'     => $elo,
            'a'       => array_merge($modelA, ['elo_rating' => $elo['rating_a']]),
            'b'       => array_merge($modelB, ['elo_rating' => $elo['rating_b']]),
        ];
    }
}

/* ------------------------------------------------------------------ *
 * Cache versioning
 * ------------------------------------------------------------------ */

if (!function_exists('data_version')) {
    /**
     * A version string that changes whenever leaderboard-relevant state changes.
     *
     * Primary source is the `meta` table's `data_version` row, bumped by
     * bump_data_version() on every vote and model mutation. If the table or row
     * is missing (pre-migration database), fall back to a fingerprint derived
     * from the votes table so caching still works safely.
     */
    function data_version(): string
    {
        try {
            // No CREATE here: the meta table is created by a migration (and by
            // bump_data_version()), and a missing table is caught below and falls
            // back to a votes-derived fingerprint. Keeping this read-only avoids
            // a per-request DDL write on the hot leaderboard path.
            $pdo = db();
            $stmt = $pdo->prepare('SELECT v FROM meta WHERE k = :k');
            $stmt->execute([':k' => 'data_version']);
            $row = $stmt->fetch();
            if ($row !== false && (string) $row['v'] !== '') {
                return (string) $row['v'];
            }
        } catch (Throwable) {
        }
        try {
            $stmt = db()->query('SELECT COUNT(*) AS n, COALESCE(MAX(id), 0) AS m FROM votes');
            $r = $stmt === false ? [] : $stmt->fetch();
            return 'fb:' . ((int) ($r['n'] ?? 0)) . ':' . ((int) ($r['m'] ?? 0));
        } catch (Throwable) {
            return 'fb:0:0';
        }
    }
}

if (!function_exists('bump_data_version')) {
    /**
     * Invalidate cached leaderboard/standings data. Increments the meta
     * data_version row, creating the table/row if needed. Best-effort: a
     * failure must never break a vote commit.
     */
    function bump_data_version(): void
    {
        try {
            $pdo = db();
            $pdo->exec('CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)');
            $pdo->exec(
                "INSERT INTO meta (k, v) VALUES ('data_version', '1')
                 ON CONFLICT(k) DO UPDATE SET v = CAST((CAST(v AS INTEGER) + 1) AS TEXT)"
            );
        } catch (Throwable) {
        }
    }
}

if (!function_exists('models_fingerprint')) {
    /**
     * A cheap fingerprint of the models table for cache keys: row count, max id,
     * and the sum of elo ratings. Changes on insert/delete and whenever ratings
     * move (votes, admin resets) - so model edits invalidate the cache even when
     * they don't run through a vote.
     */
    function models_fingerprint(): string
    {
        try {
            $stmt = db()->query(
                'SELECT COUNT(*) AS n, COALESCE(MAX(id), 0) AS m, COALESCE(SUM(elo_rating), 0) AS s FROM models'
            );
            $r = $stmt === false ? [] : $stmt->fetch();
            return ((int) ($r['n'] ?? 0)) . ':' . ((int) ($r['m'] ?? 0)) . ':' . ((float) ($r['s'] ?? 0));
        } catch (Throwable) {
            return '0:0:0';
        }
    }
}


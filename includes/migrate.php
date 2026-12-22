<?php
declare(strict_types=1);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/helpers.php';

/**
 * chataiopensource - forward-only schema migration runner.
 *
 * Why this exists
 * ---------------
 * The app is often deployed on a host that has the `sqlite3` binary but not the
 * `pdo_sqlite` extension, so all schema work has to go through
 * includes/cli_sqlite.php. That shim is a thin wrapper around the CLI and
 * therefore has no way to express the two things a migration needs most:
 *
 *   1. "Run this script, but only once"        -> schema_migrations bookkeeping.
 *   2. "Add this column if it is not there yet" -> SQLite has no
 *                                                  `ALTER TABLE ... ADD COLUMN IF
 *                                                  NOT EXISTS`, so the column list
 *                                                  has to be introspected with
 *                                                  `PRAGMA table_info(...)` first.
 *
 * A migration is a file in migrations/ named `YYYYMMDD_snake_case.sql`. If a
 * sibling file with the same basename and a `.php` extension exists it is loaded
 * afterwards and may return a list of operations, which is how column adds are
 * expressed. Both halves must succeed for the migration to be recorded, so a
 * half-applied migration is simply re-run on the next invocation.
 *
 * A .php half may also return a structured array, which adds two optional
 * callables on top of `steps`:
 *
 *   'when' => fn($pdo) => bool   false skips the migration entirely
 *   'sql'  => fn($pdo) => bool   whether to execute the .sql half
 *
 * These exist for the migrations that bring an *old* schema up to date, which
 * would otherwise fail on a fresh install because schema.sql already has
 * everything they try to add. `when` is what lets them stand down. `sql` is what
 * lets a *partly* upgraded database be finished off: the .sql is one-shot and
 * its bare ALTER TABLE statements fail as soon as one column is already there,
 * so for a half-upgraded database the runner executes only the introspective
 * `steps`, which add whichever columns are genuinely still missing.
 *
 *   return [
 *       'when'  => static fn (object $pdo): bool => ...,
 *       'sql'   => static fn (object $pdo): bool => ...,
 *       'steps' => [ ... ],
 *   ];
 *
 * Usage:
 *   php migrate.php              # apply everything outstanding
 *   php migrate.php --status     # report without changing anything
 *   php migrate.php --fresh      # create database.db from schema.sql if missing
 */

if (!function_exists('migrate_dir')) {
    function migrate_dir(): string
    {
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'migrations';
    }
}

if (!function_exists('migrate_db_file')) {
    /**
     * Absolute path to the SQLite file.
     *
     * mirrors chataiopens_db_file() from includes/db.php, but this file must be
     * usable *before* db.php is loaded (db.php connects at include time, which
     * is exactly what fails on a not-yet-created database). The real function is
     * used when it happens to be loaded already, so the two cannot drift.
     */
    function migrate_db_file(): string
    {
        if (function_exists('chataiopens_db_file')) {
            return chataiopens_db_file();
        }

        $path = env('CHATAIOPS_DB_PATH');
        if ($path === null || $path === '') {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database.db';
        }
        if ($path[0] !== DIRECTORY_SEPARATOR && !preg_match('#^[A-Za-z]:[\\\\/]#', $path)) {
            $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . $path;
        }
        return $path;
    }
}

if (!function_exists('migrate_sqlite_binary')) {
    /** @return string|null Absolute path to a usable sqlite3, or null. */
    function migrate_sqlite_binary(): ?string
    {
        foreach (['/usr/bin/sqlite3', '/usr/local/bin/sqlite3', '/bin/sqlite3'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        // Windows: the POSIX paths above never match, so probe PATH for
        // sqlite3.exe. Scanning PATH avoids shelling out: a `where.exe ... 2>nul`
        // redirection creates a literal file named "nul" when the shell is
        // POSIX sh rather than cmd.exe.
        if (DIRECTORY_SEPARATOR === '\\') {
            $pathEnv = getenv('PATH');
            if (is_string($pathEnv) && $pathEnv !== '') {
                foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
                    $dir = trim($dir, " \t\"");
                    if ($dir === '') {
                        continue;
                    }
                    foreach (['sqlite3.exe', 'sqlite3'] as $name) {
                        $candidate = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $name;
                        if (is_executable($candidate)) {
                            return $candidate;
                        }
                    }
                }
            }
        }

        return null;
    }
}

/**
 * Run a script through the sqlite3 CLI, outside of any app connection.
 *
 * Used for the very first bootstrap, before includes/db.php has been loaded and
 * therefore before a database file is guaranteed to exist.
 *
 * @return array{ok:bool,output:string}
 */
if (!function_exists('migrate_sqlite_script')) {
    /**
     * @param bool $atomic Wrap the script in BEGIN/COMMIT so a failure part way
     *                     through leaves the schema untouched.
     */
    function migrate_sqlite_script(string $file, string $sql, bool $atomic = false): array
    {
        $binary = migrate_sqlite_binary();
        if ($binary === null) {
            return ['ok' => false, 'output' => 'sqlite3 binary not found. Install sqlite3 or the pdo_sqlite PHP extension.'];
        }
        // The file itself need not exist - sqlite3 creates it. The directory it
        // will be created in has to be there and writable though.
        $dir = dirname($file);
        if (!is_dir($dir) || !is_writable($dir)) {
            return ['ok' => false, 'output' => 'Database directory is missing or not writable: ' . $dir];
        }

        // `.bail on` is what makes errors visible. Without it the CLI in -batch
        // mode prints the error to stderr and carries on to the next statement,
        // so a migration with a typo in it would "succeed" while having applied
        // only the statements before the bad one.
        $body = rtrim(trim($sql), ';');
        $script = $atomic
            ? ".bail on\nBEGIN;\n{$body};\nCOMMIT;\n"
            : ".bail on\n{$body};\n";

        $descriptor = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([$binary, '-batch', $file], $descriptor, $pipes);
        if (!is_resource($proc)) {
            return ['ok' => false, 'output' => 'Could not start sqlite3.'];
        }
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        if ($code !== 0) {
            $detail = trim($stderr) !== '' ? trim($stderr) : trim($stdout);
            return ['ok' => false, 'output' => $detail !== '' ? $detail : 'sqlite3 exited with code ' . $code];
        }
        return ['ok' => true, 'output' => trim($stdout)];
    }
}

if (!function_exists('migrate_bootstrap_database')) {
    /**
     * Create the database file from schema.sql when it does not exist yet.
     *
     * A fresh install has every column schema.sql declares, so migrations are
     * then no-ops; this only matters for databases created by an older schema.
     *
     * @return array{ok:bool,output:string,created:bool}
     */
    function migrate_bootstrap_database(): array
    {
        $file = migrate_db_file();
        if (file_exists($file)) {
            return ['ok' => true, 'output' => '', 'created' => false];
        }

        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'output' => 'Could not create database directory: ' . $dir, 'created' => false];
        }

        $schema = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'schema.sql';
        if (!is_readable($schema)) {
            return ['ok' => false, 'output' => 'schema.sql is missing or unreadable.', 'created' => false];
        }

        // Prefer PDO when the sqlite driver is available: it needs no external
        // binary, so a clean clone works on hosts (Windows in particular) that
        // have pdo_sqlite but no sqlite3 CLI on PATH. The CLI stays as the
        // fallback for hosts without pdo_sqlite.
        $drivers = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
        if (in_array('sqlite', $drivers, true)) {
            $hadFile = is_file($file);
            try {
                $pdo = new PDO('sqlite:' . $file, null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                // Wrap the whole schema load in a transaction so a mid-way
                // failure leaves no partial database behind. A partial DB would
                // block future runs because schema_migrations would exist but
                // some tables would not.
                $pdo->beginTransaction();
                try {
                    $pdo->exec((string) file_get_contents($schema));
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
                $pdo = null;
            } catch (Throwable $e) {
                $pdo = null;
                if (!$hadFile && is_file($file)) {
                    @unlink($file);
                }
                return ['ok' => false, 'output' => 'Initialising from schema.sql failed: ' . $e->getMessage(), 'created' => false];
            }
            return ['ok' => true, 'output' => 'Initialised ' . basename($file) . ' from schema.sql.', 'created' => true];
        }

        $result = migrate_sqlite_script($file, (string) file_get_contents($schema));
        if (!$result['ok']) {
            return ['ok' => false, 'output' => 'Initialising from schema.sql failed: ' . $result['output'], 'created' => false];
        }
        return ['ok' => true, 'output' => 'Initialised ' . basename($file) . ' from schema.sql.', 'created' => true];
    }
}

if (!function_exists('migrate_ensure_bookkeeping')) {
    /** Create the ledger that records which migrations have already run. */
    function migrate_ensure_bookkeeping(object $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                name TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
    }
}

if (!function_exists('migrate_applied')) {
    /** @return array<string,string> migration name => applied_at */
    function migrate_applied(object $pdo): array
    {
        migrate_ensure_bookkeeping($pdo);
        $rows = $pdo->query('SELECT name, applied_at FROM schema_migrations')->fetchAll();
        $applied = [];
        foreach ($rows as $row) {
            $applied[(string) $row['name']] = (string) ($row['applied_at'] ?? '');
        }
        return $applied;
    }
}

if (!function_exists('migrate_table_columns')) {
    /**
     * Introspect a table's columns.
     *
     * @return list<string>
     */
    function migrate_table_columns(object $pdo, string $table): array
    {
        $stmt = $pdo->prepare('PRAGMA table_info(' . $table . ')');
        $stmt->execute();
        $columns = [];
        foreach ($stmt->fetchAll() as $row) {
            if (isset($row['name'])) {
                $columns[] = (string) $row['name'];
            }
        }
        return $columns;
    }
}

if (!function_exists('migrate_add_columns')) {
    /**
     * Add columns that are not present yet.
     *
     * This is the portable stand-in for `ADD COLUMN IF NOT EXISTS`, which SQLite
     * does not have. `$definitions` maps column name => column definition, e.g.
     * `['style_preset' => 'TEXT']`. Columns that already exist are skipped, so
     * the call is idempotent and safe on a fresh install that already has them.
     *
     * @param array<string,string> $definitions
     * @return list<string> Names of the columns that were actually added.
     */
    function migrate_add_columns(object $pdo, string $table, array $definitions): array
    {
        $existing = migrate_table_columns($pdo, $table);
        if ($existing === []) {
            throw new RuntimeException('Cannot add columns to missing table "' . $table . '".');
        }

        $added = [];
        foreach ($definitions as $column => $definition) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $column)) {
                throw new RuntimeException('Refusing to add column with unsafe name: ' . $column);
            }
            if (in_array((string) $column, $existing, true)) {
                continue;
            }
            $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
            $existing[] = (string) $column;
            $added[] = (string) $column;
        }
        return $added;
    }
}

if (!function_exists('migrate_columns')) {
    /**
     * Short alias for migrate_table_columns(), so migration .php halves can use
     * it without pulling the whole connection API into scope.
     *
     * @return list<string>
     */
    function migrate_columns(object $pdo, string $table): array
    {
        return migrate_table_columns($pdo, $table);
    }
}

if (!function_exists('migrate_discover')) {
    /**
     * Every migration in the migrations/ directory, oldest first.
     *
     * @return list<array{name:string,sql:string,php:?string}>
     */
    function migrate_discover(): array
    {
        $dir = migrate_dir();
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);

        $found = [];
        foreach ($files as $sqlFile) {
            $name = basename($sqlFile, '.sql');
            $phpFile = $dir . DIRECTORY_SEPARATOR . $name . '.php';
            $found[] = [
                'name' => $name,
                'sql'  => $sqlFile,
                'php'  => is_file($phpFile) ? $phpFile : null,
            ];
        }
        return $found;
    }
}

if (!function_exists('migrate_apply_operations')) {
    /**
     * Execute the operation list returned by a migration's .php half.
     *
     * @return list<string> Human-readable notes about what changed.
     */
    function migrate_apply_operations(object $pdo, array $operations): array
    {
        $notes = [];
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                throw new RuntimeException('Migration operation must be an array.');
            }
            if (isset($operation['add_column'])) {
                foreach ($operation['add_column'] as $table => $definitions) {
                    $added = migrate_add_columns($pdo, (string) $table, (array) $definitions);
                    $notes[] = $table . '.' . ($added === []
                        ? 'no new columns'
                        : 'added ' . implode(', ', $added));
                }
                continue;
            }
            if (isset($operation['sql'])) {
                $pdo->exec((string) $operation['sql']);
                $notes[] = 'executed inline SQL';
                continue;
            }
            throw new RuntimeException('Unknown migration operation: ' . implode(', ', array_keys($operation)));
        }
        return $notes;
    }
}

if (!function_exists('migrate_split_journal_mode')) {
    /**
     * Pull `PRAGMA journal_mode = X` statements out of a multi-statement SQL
     * script.
     *
     * A migration script may be written either with explicit `;` terminators
     * on every statement (typical for `.sql` files) or with `;` delimiters
     * and no terminator on the last statement. Both must round-trip the same,
     * so the split happens on statement boundaries that are already present
     * in the script - it never appends a terminator of its own. The `CREATE
     * TABLE` bodies in these migrations span multiple lines, which is also
     * why the split cannot be line-based.
     *
     * The split is string- and comment-aware: a `;` inside a single- or
     * double-quoted literal is not a statement boundary (a `VALUES ('a;b')`
     * clause stays inside its INSERT), and neither is one inside a `--` line
     * comment. The comment rule is what makes `20261222_wal_mode.sql` parse
     * correctly: its `-- Set journal mode to WAL (fallback to DELETE if
     * filesystem doesn't support it)` line contains an unbalanced apostrophe
     * in the middle of the prose, which a string-only parser would mistake
     * for the start of a literal that swallows the real `PRAGMA
     * journal_mode = WAL;` statement three lines below.
     *
     * @return array{0:string,1:list<string>} The remaining statements joined
     *     with `;` plus the list of journal modes the script requests, in
     *     order. The caller runs the journal requests between transactions,
     *     which is the only place SQLite allows a mode switch.
     */
    function migrate_split_journal_mode(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inComment = false;
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            // A `--` line comment runs to the end of the line; its contents
            // are not string literals, so an apostrophe in the prose is
            // irrelevant to the parser. A comment that begins inside a
            // string literal is not a comment - the literal is in effect
            // until its closing quote, so the guard on $inSingle/$inDouble
            // is what keeps the split string-aware rather than just
            // comment-aware.
            if (!$inSingle && !$inDouble && !$inComment
                && $ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $len : $end;
                $current .= substr($sql, $i, $end - $i);
                $i = $end - 1;
                $inComment = true;
                continue;
            }
            if ($inComment && $ch === "\n") {
                $inComment = false;
            }
            if ($inSingle) {
                $current .= $ch;
                if ($ch === "'" && $i + 1 < $len && $sql[$i + 1] === "'") {
                    // Escaped single quote: '' is a literal quote, not the end of the string.
                    $current .= "'";
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                $current .= $ch;
                if ($ch === '"' && $i + 1 < $len && $sql[$i + 1] === '"') {
                    $current .= '"';
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $current .= $ch;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $current .= $ch;
                continue;
            }
            if ($ch === ';') {
                $statements[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $statements[] = $current;

        $body = [];
        $journal = [];
        $safety = [];
        $connection = [];
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }
            // The statement may begin with `--` comment lines (the split keeps
            // them attached to the next SQL). Strip them so an anchored regex
            // can see the PRAGMA, and so the comment does not prevent a
            // journal-mode switch from being pulled out of the body.
            $pragmas = [];
            $stripped = false;
            $rest = [];
            foreach (explode("\n", $stmt) as $line) {
                $rtrimmed = rtrim($line);
                if (trim($rtrimmed) === '' || str_starts_with(ltrim($rtrimmed), '--')) {
                    $stripped = true;
                    continue;
                }
                if (preg_match('/^\s*PRAGMA\s+journal_mode\s*=\s*([A-Za-z]+)/i', $rtrimmed, $m) === 1) {
                    $pragmas[] = strtoupper($m[1]);
                    $stripped = true;
                } elseif (preg_match('/^\s*PRAGMA\s+foreign_keys\s*=\s*(ON|OFF)/i', $rtrimmed, $m) === 1) {
                    $safety[] = strtoupper($m[1]);
                    $stripped = true;
                } elseif (preg_match('/^\s*PRAGMA\s+(busy_timeout|synchronous)\s*=\s*(\S+)/i', $rtrimmed, $m) === 1) {
                    // busy_timeout and synchronous are also connection-level
                    // settings that are refused inside a transaction, for the
                    // same reason as foreign_keys.
                    $connection[] = strtoupper($m[1]) . ' = ' . strtoupper($m[2]);
                    $stripped = true;
                } else {
                    $rest[] = $rtrimmed;
                }
            }
            foreach ($pragmas as $mode) {
                $journal[] = $mode;
            }
            if ($rest !== []) {
                // If no lines were stripped, the statement is already complete and
                // correctly terminated by the `;` the top-level split found - use
                // it verbatim. Only when we actually removed comment/PRAGMA lines
                // do we need to rejoin the survivors, with newlines (a `;` join
                // would split a multi-line CREATE TABLE/INSERT into broken
                // fragments that SQLite rejects with "near ";": syntax error").
                $body[] = $stripped ? implode("\n", $rest) : $stmt;
            }
        }
        return [implode(';' . "\n", $body), $journal, $safety, $connection];
    }
}

if (!function_exists('migrate_exec_script')) {
    /**
     * Run a multi-statement migration script atomically on whichever driver is
     * in use.
     *
     * The two paths are genuinely different problems:
     *
     *   PDO      - exec() raises on the first failing statement, so wrapping it
     *              in a transaction is enough.
     *   CliSqlite- exec() hands the whole script to the sqlite3 CLI, which in
     *              -batch mode does *not* stop at the first error. Buffering it
     *              inside a transaction would not help either: the error only
     *              surfaces when commit() flushes the buffer, far too late to
     *              roll back. So the script is sent through the CLI directly,
     *              with `.bail on` to make it stop, and wrapped in BEGIN/COMMIT.
     *              If a statement fails the COMMIT never runs, and the open
     *              transaction is rolled back when the CLI process exits.
     *
     * One carve-out applies to both: `PRAGMA journal_mode` may not run inside a
     * transaction. Switching modes has to happen between transactions - the new
     * mode takes effect on the commit - so a migration that sets it inside BEGIN
     * gets "cannot change into wal mode from within a transaction" and the whole
     * runner stops there. Worse, on the CLI path the transaction is never closed,
     * so the connection keeps writing to a rollback journal while every other
     * code path in the app uses WAL, and the app itself is unaware of it: the
     * journal file is a per-database property, not a per-connection one. The
     * statements are therefore split out and run alone, after the main
     * transaction commits, with each request skipped when the live journal
     * already matches.
     *
     * @throws RuntimeException on any SQL error.
     */
    function migrate_exec_script(object $pdo, string $sql): void
    {
        [$body, $journal, $safety, $connection] = migrate_split_journal_mode($sql);

        // PRAGMA foreign_keys, busy_timeout and synchronous are all
        // connection-level settings that SQLite refuses to change inside a
        // transaction ("Safety level may not be changed inside a
        // transaction"). Apply them before the main transaction starts, the
        // way the journal-mode requests are applied after it commits.
        foreach ($safety as $value) {
            $current = strtoupper((string) ($pdo->query('PRAGMA foreign_keys')->fetchColumn() ?: ''));
            if ($current === $value) {
                continue;
            }
            $pdo->exec('PRAGMA foreign_keys = ' . $value);
        }
        foreach ($connection as $clause) {
            $pdo->exec('PRAGMA ' . $clause);
        }

        if ($pdo instanceof CliSqlite) {
            $result = migrate_sqlite_script(migrate_db_file(), $body, true);
            if (!$result['ok']) {
                throw new RuntimeException($result['output']);
            }
            foreach ($journal as $mode) {
                $result = migrate_sqlite_script(migrate_db_file(), 'PRAGMA journal_mode = ' . $mode);
                if (!$result['ok']) {
                    throw new RuntimeException($result['output']);
                }
            }
            foreach ($connection as $clause) {
                $result = migrate_sqlite_script(migrate_db_file(), 'PRAGMA ' . $clause);
                if (!$result['ok']) {
                    throw new RuntimeException($result['output']);
                }
            }
            return;
        }

        $pdo->beginTransaction();
        try {
            $pdo->exec($body === '' ? 'SELECT 1' : $body);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        foreach ($journal as $mode) {
            $effective = strtoupper((string) ($pdo->query('PRAGMA journal_mode')->fetchColumn() ?: ''));
            if (in_array($effective, [strtoupper($mode)], true)) {
                continue;
            }
            $pdo->exec('PRAGMA journal_mode = ' . $mode);
        }
        foreach ($connection as $clause) {
            $pdo->exec('PRAGMA ' . $clause);
        }
    }
}

if (!function_exists('migrate_record')) {
    /** Mark a migration as applied. INSERT OR IGNORE, so it is idempotent. */
    function migrate_record(object $pdo, string $name): void
    {
        $mark = $pdo->prepare('INSERT OR IGNORE INTO schema_migrations (name) VALUES (:name)');
        $mark->execute([':name' => $name]);
    }
}

if (!function_exists('migrate_status')) {
    /**
     * Report what is applied and what is outstanding, changing nothing.
     *
     * @return list<array{name:string,applied:bool,when:string}>
     */
    function migrate_status(object $pdo): array
    {
        $applied = migrate_applied($pdo);
        $rows = [];
        foreach (migrate_discover() as $migration) {
            $rows[] = [
                'name'    => $migration['name'],
                'applied' => isset($applied[$migration['name']]),
                'when'    => $applied[$migration['name']] ?? '',
            ];
        }
        return $rows;
    }
}

if (!function_exists('migrate_run')) {
    /**
     * Apply every outstanding migration, oldest first, stopping at the first
     * failure.
     *
     * A migration is recorded in schema_migrations only after both its .sql and
     * .php halves succeed, so an interrupted run is retried on the next
     * invocation. Every step is written to be idempotent (CREATE TABLE IF NOT
     * EXISTS, INSERT OR IGNORE, column adds gated on PRAGMA table_info), so
     * re-running a partially applied migration finishes the job.
     *
     * @return list<array{name:string,status:string,notes:list<string>}>
     */
    function migrate_run(object $pdo): array
    {
        $applied = migrate_applied($pdo);
        $results = [];

        foreach (migrate_discover() as $migration) {
            $name = $migration['name'];
            if (isset($applied[$name])) {
                $results[] = ['name' => $name, 'status' => 'already applied', 'notes' => []];
                continue;
            }

            $notes = [];
            try {
                // The .php half is loaded first so its `when` guard can veto the
                // migration before the .sql half runs. A migration that declares
                // a guard and finds the work already done is recorded as skipped
                // rather than applied, so it is not retried on every run.
                $guard = null;
                $runSql = true;
                $steps = [];

                if ($migration['php'] !== null) {
                    /** @var mixed $declared */
                    $declared = require $migration['php'];
                    if (!is_array($declared)) {
                        throw new RuntimeException($name . '.php must return an array.');
                    }
                    if (array_is_list($declared)) {
                        $steps = $declared;
                    } else {
                        $guard = $declared['when'] ?? null;
                        $steps = $declared['steps'] ?? [];
                        $sqlWhen = $declared['sql'] ?? true;
                        foreach (['when' => $guard, 'sql' => $sqlWhen] as $key => $value) {
                            if ($value !== null && !is_callable($value) && !is_bool($value)) {
                                throw new RuntimeException($name . ".php '{$key}' must be callable or bool.");
                            }
                        }
                        if (!is_array($steps)) {
                            throw new RuntimeException($name . ".php 'steps' must be an array.");
                        }
                        $runSql = is_callable($sqlWhen) ? ($sqlWhen($pdo) === true) : (bool) $sqlWhen;
                    }
                }

                if ($guard !== null && $guard($pdo) === false) {
                    migrate_record($pdo, $name);
                    $results[] = ['name' => $name, 'status' => 'skipped (already up to date)', 'notes' => []];
                    continue;
                }

                if ($runSql) {
                    migrate_exec_script($pdo, (string) file_get_contents($migration['sql']));
                    $notes[] = 'ran ' . basename($migration['sql']);
                } else {
                    $notes[] = 'skipped ' . basename($migration['sql']) . ' (one-shot DDL already applied)';
                }

                if ($steps !== []) {
                    $notes = array_merge($notes, migrate_apply_operations($pdo, $steps));
                }

                migrate_record($pdo, $name);
                $results[] = ['name' => $name, 'status' => 'applied', 'notes' => $notes];
            } catch (Throwable $e) {
                // Deliberately no rollback: migrate_exec_script() and
                // migrate_add_columns() are each individually idempotent, so a
                // half-applied migration is re-run cleanly on the next attempt
                // rather than needing a manual undo. Nothing is recorded until
                // every step has succeeded.
                $results[] = ['name' => $name, 'status' => 'FAILED: ' . $e->getMessage(), 'notes' => $notes];
                break;
            }
        }

        return $results;
    }
}

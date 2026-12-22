<?php
declare(strict_types=1);

/**
 * PDO-shaped SQLite access via the sqlite3 CLI.
 *
 * This environment often has the sqlite3 binary but not pdo_sqlite. The rest of
 * the app was written against PDO, so this class implements the tiny subset
 * actually used: query, prepare/execute, transactions, lastInsertId, exec.
 */

if (!class_exists('CliSqlite')) {
    final class CliSqlite
    {
        private string $file;
        private ?array $tx = null;
        private string $lastInsertId = '0';
        private int $rowCount = 0;
        private static ?self $instance = null;

        public function __construct(string $file)
        {
            $this->file = $file;
        }

        public static function binary(): ?string
        {
            static $resolved = false;
            static $bin = null;
            if ($resolved) {
                return $bin;
            }
            $resolved = true;
            foreach (['/usr/bin/sqlite3', '/usr/local/bin/sqlite3'] as $candidate) {
                if (@is_file($candidate) && @is_executable($candidate)) {
                    $bin = $candidate;
                    return $bin;
                }
            }
            $pathEnv = getenv('PATH');
            if (is_string($pathEnv) && $pathEnv !== '') {
                $names = DIRECTORY_SEPARATOR === '\\' ? ['sqlite3.exe', 'sqlite3'] : ['sqlite3'];
                foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
                    $dir = trim($dir, " \t\"");
                    if ($dir === '') {
                        continue;
                    }
                    foreach ($names as $name) {
                        $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
                        if (@is_file($candidate) && (DIRECTORY_SEPARATOR === '\\' || @is_executable($candidate))) {
                            $bin = $candidate;
                            return $bin;
                        }
                    }
                }
            }
            return null;
        }

        public static function instance(string $file): self
        {
            if (self::$instance === null || self::$instance->file !== $file) {
                self::$instance = new self($file);
            }
            return self::$instance;
        }

        public function exec(string $sql): void
        {
            $sql = trim($sql);
            if ($sql === '') {
                return;
            }
            if ($this->tx !== null) {
                $this->tx[] = rtrim($sql, ';');
                return;
            }
            $this->run($sql);
        }

        public function query(string $sql): CliSqliteResult
        {
            return new CliSqliteResult($this->runSelect($sql));
        }

        public function prepare(string $sql): CliSqliteStatement
        {
            return new CliSqliteStatement($this, $sql);
        }

        public function beginTransaction(): bool
        {
            $this->tx = [];
            return true;
        }

        public function inTransaction(): bool
        {
            return $this->tx !== null;
        }

        public function commit(): bool
        {
            if ($this->tx === null) {
                return true;
            }
            $body = implode(";\n", array_filter($this->tx, static fn (string $s): bool => trim($s) !== ''));
            $this->tx = null;
            if ($body === '') {
                return true;
            }
            $this->run("BEGIN;\n{$body};\nCOMMIT;");
            return true;
        }

        public function rollBack(): bool
        {
            $this->tx = null;
            return true;
        }

        public function lastInsertId(): string
        {
            return $this->lastInsertId;
        }

        /**
         * Rows affected by the most recently flushed statement.
         *
         * Exact for a single non-SELECT statement run outside a transaction.
         * Inside a transaction the statement is only buffered, so the count is
         * not knowable until commit() flushes it - callers that need a reliable
         * count must commit first, exactly as with lastInsertId().
         */
        public function rowCount(): int
        {
            return $this->rowCount;
        }

        /** @param array<int|string,mixed> $params */
        public function executeSql(string $sql, array $params = []): array
        {
            $bound = $this->bind($sql, $params);
            $isSelect = preg_match('/^\s*(SELECT|PRAGMA|WITH)\b/i', $bound) === 1;
            if ($isSelect) {
                if ($this->tx !== null) {
                    // Reads during a transaction still need the live file; we only
                    // buffer writes. Accept that uncommitted writes are invisible.
                    return $this->runSelect($bound);
                }
                return $this->runSelect($bound);
            }

            if ($this->tx !== null) {
                $this->tx[] = rtrim($bound, ';');
                return [];
            }

            $this->run($bound);
            return [];
        }

        /** @param array<int|string,mixed> $params */
        private function bind(string $sql, array $params): string
        {
            if ($params === []) {
                return $sql;
            }

            $isList = array_keys($params) === range(0, count($params) - 1);
            if ($isList) {
                foreach ($params as $value) {
                    $pos = strpos($sql, '?');
                    if ($pos === false) {
                        break;
                    }
                    $sql = substr_replace($sql, $this->quote($value), $pos, 1);
                }
                return $sql;
            }

            uksort($params, static fn ($a, $b): int => strlen((string) $b) <=> strlen((string) $a));
            foreach ($params as $key => $value) {
                $name = (string) $key;
                if ($name[0] !== ':') {
                    $name = ':' . $name;
                }
                $sql = str_replace($name, $this->quote($value), $sql);
            }
            return $sql;
        }

        private function quote(mixed $value): string
        {
            if ($value === null) {
                return 'NULL';
            }
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
            $text = (string) $value;
            return "'" . str_replace("'", "''", $text) . "'";
        }

        private function run(string $sql): void
        {
            $file = $this->file;
            $descriptor = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $cmd = [self::binary() ?? 'sqlite3', '-batch', $file];
            $proc = proc_open($cmd, $descriptor, $pipes);
            if (!is_resource($proc)) {
                throw new RuntimeException('Could not start sqlite3.');
            }
            // Each run() is a fresh sqlite3 process, so the connection-level busy
            // timeout set in db.php never carries across statements. Re-assert it
            // here so a contended write waits up to 5s instead of failing
            // immediately with "database is locked".
            // The PRAGMA busy_timeout line runs outside the BEGIN/COMMIT wrapper
            // that migrate_exec_script() passes in, so it takes effect even while
            // the transaction is open. The write statements are guarded by the
            // transaction; this line is not, and would be meaningless anyway.
            fwrite($pipes[0], "PRAGMA busy_timeout = 5000;\n" . $sql . ";\nSELECT changes();\nSELECT last_insert_rowid();\n");
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0) {
                throw new RuntimeException(trim((string) $stderr) !== '' ? trim((string) $stderr) : 'sqlite3 write failed.');
            }
            // The two probe SELECTs are always the final statements, so the last
            // two output lines are always ours even when the batch itself
            // contains SELECTs that printed rows of their own.
            $lines = preg_split('/\R/', trim((string) $stdout)) ?: [];
            $this->rowCount = (int) ($lines[count($lines) - 2] ?? '0');
            // Each run() is a fresh sqlite3 process, so last_insert_rowid() only
            // means something if THIS batch actually inserted a row. Without the
            // INSERT guard an UPDATE-only batch would reset the cached rowid to
            // 0 and clobber a previously captured id.
            if (preg_match('/(^|;|\n)\s*INSERT\b/i', $sql) === 1) {
                $this->lastInsertId = (string) ($lines[count($lines) - 1] ?? '0');
            }
        }

        /** @return list<array<string,mixed>> */
        private function runSelect(string $sql): array
        {
            $file = $this->file;
            $descriptor = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open([self::binary() ?? 'sqlite3', '-json', '-batch', $file], $descriptor, $pipes);
            if (!is_resource($proc)) {
                throw new RuntimeException('Could not start sqlite3.');
            }
            fwrite($pipes[0], "PRAGMA busy_timeout = 5000;\n" . rtrim($sql, ';') . ";\n");
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            if ($code !== 0) {
                throw new RuntimeException(trim((string) $stderr) !== '' ? trim((string) $stderr) : 'sqlite3 query failed.');
            }
            $stdout = trim((string) $stdout);
            if ($stdout === '' || $stdout === '[]') {
                return [];
            }
            // The PRAGMA above is itself a statement, and under -json sqlite3
            // emits one JSON document per statement: [{"timeout":5000}] for the
            // pragma, then the real rows. json_decode() on the concatenation
            // fails, so split into documents and take the LAST one - the one
            // for our query. When the query matches nothing sqlite3 emits no
            // second document, so a lone pragma document means an empty result.
            $docs = preg_split('/\n(?=\[)/', $stdout) ?: [$stdout];
            $lastDoc = trim((string) end($docs));
            if (count($docs) === 1 && str_contains($lastDoc, '"timeout"')) {
                return [];
            }
            $decoded = json_decode($lastDoc, true);
            return is_array($decoded) ? $decoded : [];
        }
    }
}

if (!class_exists('CliSqliteStatement')) {
    final class CliSqliteStatement
    {
        public function __construct(private CliSqlite $db, private string $sql)
        {
        }

        /** @param array<int|string,mixed> $params */
        public function execute(array $params = []): bool
        {
            $this->rows = $this->db->executeSql($this->sql, $params);
            return true;
        }

        /** @return list<array<string,mixed>> */
        public function fetchAll(mixed $mode = null): array
        {
            return $this->rows;
        }

        /** @return array<string,mixed>|false */
        public function fetch(mixed $mode = null): array|false
        {
            return $this->rows[0] ?? false;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            if (!isset($this->rows[0])) {
                return false;
            }
            $vals = array_values($this->rows[0]);
            return array_key_exists($column, $vals) ? $vals[$column] : false;
        }

        /**
         * Rows affected by this statement.
         *
         * Delegates to the connection, which can only know the true count once
         * the statement has actually been sent to sqlite3. See
         * CliSqlite::rowCount() for the transaction caveat.
         */
        public function rowCount(): int
        {
            return $this->db->rowCount();
        }

        /** @var list<array<string,mixed>> */
        private array $rows = [];
    }
}

if (!class_exists('CliSqliteResult')) {
    final class CliSqliteResult
    {
        /** @param list<array<string,mixed>> $rows */
        public function __construct(private array $rows)
        {
        }

        /** @return list<array<string,mixed>> */
        public function fetchAll(mixed $mode = null): array
        {
            return $this->rows;
        }

        /** @return array<string,mixed>|false */
        public function fetch(mixed $mode = null): array|false
        {
            return $this->rows[0] ?? false;
        }

        public function fetchColumn(int $column = 0): mixed
        {
            if (!isset($this->rows[0])) {
                return false;
            }
            $vals = array_values($this->rows[0]);
            return array_key_exists($column, $vals) ? $vals[$column] : false;
        }
    }
}

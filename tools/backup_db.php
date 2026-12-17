<?php
declare(strict_types=1);

/**
 * chataiopensource - SQLite backup / recovery CLI.
 *
 *   php tools/backup_db.php                 back up database.db
 *   php tools/backup_db.php --restore=FILE  restore database.db from FILE
 *   php tools/backup_db.php --list          list existing backups
 *
 * Backups land in backups/ next to the database, named
 * database-YYYYMMDD-HHMMSS.db. The directory is outside the web-served
 * surface only if the host keeps it that way: .htaccess already denies
 * *.db anywhere under the document root, and backups/ is additionally
 * covered by .gitignore. Copy backups off-host; a backup on the same disk
 * as the database does not survive disk loss.
 *
 * Uses SQLite's online backup API via PDO when available, so a backup is
 * consistent even while the app is serving traffic. Falls back to a plain
 * file copy when the backup API is unavailable (CliSqlite driver).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "backup_db.php is a command line tool.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/includes/db.php';

$args = array_slice($argv, 1);
$restoreFile = null;
$listOnly = false;
foreach ($args as $arg) {
    if ($arg === '--list') {
        $listOnly = true;
    } elseif (str_starts_with($arg, '--restore=')) {
        $restoreFile = substr($arg, strlen('--restore='));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php tools/backup_db.php [--list | --restore=FILE]\n";
        exit(0);
    } else {
        fwrite(STDERR, "Unknown option: {$arg}\nTry: php tools/backup_db.php --help\n");
        exit(2);
    }
}

$database = chataiopens_db_file();

// Backups live outside public_html so a database backup cannot be downloaded
// over HTTP and so a rollback that overwrites public_html does not destroy it.
// Override with CHATAIOPS_BACKUP_DIR (absolute path, or relative to the
// project root).
$backupDir = env('CHATAIOPS_BACKUP_DIR');
if ($backupDir === null || $backupDir === '') {
    $backupDir = dirname(dirname($database)) . DIRECTORY_SEPARATOR . 'backups';
} elseif ($backupDir[0] !== DIRECTORY_SEPARATOR && !preg_match('#^[A-Za-z]:[\\\\/]#', $backupDir)) {
    $backupDir = dirname(dirname($database)) . DIRECTORY_SEPARATOR . $backupDir;
}

if (!is_dir($backupDir) && !@mkdir($backupDir, 0700, true) && !is_dir($backupDir)) {
    fwrite(STDERR, "  FAIL  cannot create backup directory: {$backupDir}\n");
    exit(1);
}

if ($listOnly) {
    $files = glob($backupDir . DIRECTORY_SEPARATOR . '*.db') ?: [];
    sort($files);
    if ($files === []) {
        echo "No backups in {$backupDir}\n";
        exit(0);
    }
    foreach ($files as $file) {
        printf("%s  %s bytes\n", basename($file), number_format((float) filesize($file)));
    }
    exit(0);
}

if ($restoreFile !== null) {
    $source = $restoreFile;
    if (!is_file($source)) {
        $candidate = $backupDir . DIRECTORY_SEPARATOR . basename($restoreFile);
        $source = is_file($candidate) ? $candidate : $restoreFile;
    }
    if (!is_file($source)) {
        fwrite(STDERR, "  FAIL  backup not found: {$restoreFile}\n");
        exit(1);
    }
    // Safety backup of the current database before overwriting it.
    $safety = $backupDir . DIRECTORY_SEPARATOR . 'pre-restore-' . date('Ymd-His') . '.db';
    if (is_file($database) && !@copy($database, $safety)) {
        fwrite(STDERR, "  FAIL  could not snapshot current database to {$safety}\n");
        exit(1);
    }
    // Remove WAL sidecars so the restored file is not read through a stale
    // write-ahead log from the previous database.
    foreach (['-wal', '-shm', '-journal'] as $suffix) {
        @unlink($database . $suffix);
    }
    if (!@copy($source, $database)) {
        fwrite(STDERR, "  FAIL  could not restore {$source} -> {$database}\n");
        exit(1);
    }
    echo "  OK    restored " . basename($source) . " -> " . basename($database) . "\n";
    echo "  OK    pre-restore snapshot: " . basename($safety) . "\n";
    exit(0);
}

// --- Backup ---------------------------------------------------------------

$stamp = date('Ymd-His');
$target = $backupDir . DIRECTORY_SEPARATOR . 'database-' . $stamp . '.db';

$done = false;

// Preferred: SQLite's online backup API through the sqlite3 extension. It
// produces a consistent snapshot while the app keeps serving traffic, and
// it folds the WAL in correctly. PDO::backup() exists only in newer PHP
// builds, so this is the portable path.
if (extension_loaded('sqlite3')) {
    try {
        $sourceDb = new SQLite3($database, SQLITE3_OPEN_READONLY);
        $backupDb = new SQLite3($target, SQLITE3_OPEN_CREATE | SQLITE3_OPEN_READWRITE);
        $backupDb->exec('PRAGMA journal_mode = WAL');
        $ok = $sourceDb->backup($backupDb);
        $backupDb->close();
        $sourceDb->close();
        $done = $ok && is_file($target);
        if (!$done) {
            @unlink($target);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "  WARN  online backup failed ({$e->getMessage()}); falling back to file copy\n");
        @unlink($target);
    }
}

if (!$done) {
    // Fallback: checkpoint the WAL into the main file first, then copy. The
    // checkpoint makes the main file self-contained, which a bare copy of a
    // WAL-mode database is not.
    try {
        $pdo = get_db();
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
    } catch (Throwable $e) {
        fwrite(STDERR, "  WARN  WAL checkpoint failed ({$e->getMessage()})\n");
    }
    $done = @copy($database, $target);
}

if (!$done || !is_file($target)) {
    fwrite(STDERR, "  FAIL  backup failed\n");
    exit(1);
}

// Verify the backup opens and passes an integrity check before calling it good.
try {
    $check = new PDO('sqlite:' . $target, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $result = $check->query('PRAGMA integrity_check')->fetchColumn();
    $check = null;
    if ($result !== 'ok') {
        fwrite(STDERR, "  FAIL  backup integrity check: {$result}\n");
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(STDERR, "  FAIL  backup verification: {$e->getMessage()}\n");
    exit(1);
}

printf("  OK    %s (%s bytes)\n", basename($target), number_format((float) filesize($target)));
exit(0);

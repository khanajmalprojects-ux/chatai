<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

/**
 * chataiopensource - persistent chat threads.
 *
 * A thread is a saved multi-turn chat history. Messages are appended as the
 * user and the model talk, so a conversation survives a page reload. Threads
 * are intentionally lightweight: they store text + a model label, not battle
 * internals, and they never touch the Elo leaderboard.
 */

if (!function_exists('threads_create')) {
    /**
     * Create a thread. Returns its id.
     */
    function threads_create(?int $modelId = null): int
    {
        db_exec(
            'INSERT INTO threads (model_id) VALUES (:m)',
            [':m' => $modelId]
        );
        return (int) db()->lastInsertId();
    }
}

if (!function_exists('threads_list')) {
    /**
     * List threads, most recently active first, with a message count and a
     * preview of the last message.
     *
     * @return list<array<string,mixed>>
     */
    function threads_list(int $limit = 50): array
    {
        return db_all(
            'SELECT t.id, t.title, t.model_id, t.created_at, t.updated_at,
                    (SELECT COUNT(*) FROM thread_messages m WHERE m.thread_id = t.id) AS message_count,
                    (SELECT content FROM thread_messages m WHERE m.thread_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_preview
               FROM threads t
              ORDER BY t.updated_at DESC
              LIMIT :limit',
            [':limit' => max(1, min(200, $limit))]
        );
    }
}

if (!function_exists('threads_get')) {
    /**
     * @return array<string,mixed>|null
     */
    function threads_get(int $id): ?array
    {
        return db_row(
            'SELECT t.*,
                    (SELECT COUNT(*) FROM thread_messages m WHERE m.thread_id = t.id) AS message_count,
                    (SELECT content FROM thread_messages m WHERE m.thread_id = t.id ORDER BY m.id DESC LIMIT 1) AS last_preview
               FROM threads t WHERE t.id = :id LIMIT 1',
            [':id' => $id]
        ) ?: null;
    }
}

if (!function_exists('threads_messages')) {
    /**
     * @return list<array<string,mixed>>
     */
    function threads_messages(int $threadId): array
    {
        return db_all(
            'SELECT id, role, content, model_label, created_at
               FROM thread_messages WHERE thread_id = :id ORDER BY id ASC',
            [':id' => $threadId]
        );
    }
}

if (!function_exists('threads_append')) {
    /**
     * Append a message to a thread and bump its updated_at. Returns the new
     * message id.
     */
    function threads_append(int $threadId, string $role, string $content, ?string $modelLabel = null): int
    {
        $role = strtolower($role) === 'assistant' ? 'assistant' : 'user';
        db_exec(
            'INSERT INTO thread_messages (thread_id, role, content, model_label) VALUES (:t, :r, :c, :m)',
            [
                ':t' => $threadId,
                ':r' => $role,
                ':c' => clean_text($content, 60000),
                ':m' => $modelLabel !== null && $modelLabel !== '' ? clean_text($modelLabel, 120) : null,
            ]
        );
        $id = (int) db()->lastInsertId();
        db_exec('UPDATE threads SET updated_at = CURRENT_TIMESTAMP WHERE id = :id', [':id' => $threadId]);
        return $id;
    }
}

if (!function_exists('threads_set_title')) {
    function threads_set_title(int $threadId, string $title): void
    {
        $title = clean_text(trim($title), 120);
        if ($title === '') {
            return;
        }
        db_exec('UPDATE threads SET title = :t, updated_at = CURRENT_TIMESTAMP WHERE id = :id', [':t' => $title, ':id' => $threadId]);
    }
}

if (!function_exists('threads_delete')) {
    function threads_delete(int $threadId): bool
    {
        return db_exec('DELETE FROM threads WHERE id = :id', [':id' => $threadId]) > 0;
    }
}

<?php
/**
 * Persistent chat threads API.
 *
 * GET /api/threads.php?list=1        -> list threads (id, updated_at, count, preview)
 * GET /api/threads.php?id=5          -> messages for a thread
 * POST /api/threads.php {action:'create', model_id?} -> new thread
 * POST {action:'log', id, role, content, model_label?} -> append a message
 * POST {action:'title', id, title}   -> rename a thread
 * POST {action:'delete', id}         -> delete a thread (and its messages)
 *
 * Threads are untranked: they never create vote rows and never touch Elo.
 */

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/threads.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    handle_cors();
    require_method('GET');
    require_proxy();
    if (isset($_GET['list'])) {
        json_response(['ok' => true, 'threads' => threads_list(80)]);
    }
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        json_error('A valid thread id is required.', 400);
    }
    $thread = threads_get($id);
    if ($thread === null) {
        json_error('Thread not found.', 404);
    }
    json_response([
        'ok' => true,
        'thread' => $thread,
        'messages' => threads_messages($id),
    ]);
}

require_method('POST');
require_proxy();
if (!rate_limit('threads_' . client_ip(), 60, 60)) {
    json_error('Rate limit exceeded. Please try again later.', 429);
}

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$action = (string) ($body['action'] ?? '');

switch ($action) {
    case 'create':
        $modelId = isset($body['model_id']) && is_numeric($body['model_id']) ? (int) $body['model_id'] : null;
        $id = threads_create($modelId);
        json_response(['ok' => true, 'thread' => threads_get($id)]);
        // no break

    case 'log':
        $threadId = (int) ($body['id'] ?? 0);
        if ($threadId <= 0 || threads_get($threadId) === null) {
            json_error('Thread not found.', 404);
        }
        $role = (string) ($body['role'] ?? 'user');
        $content = (string) ($body['content'] ?? '');
        if ($content === '') {
            json_error('Message content is empty.', 422);
        }
        $modelLabel = isset($body['model_label']) ? (string) $body['model_label'] : null;
        $messageId = threads_append($threadId, $role, $content, $modelLabel);
        json_response(['ok' => true, 'message_id' => $messageId]);
        // no break

    case 'title':
        $threadId = (int) ($body['id'] ?? 0);
        if ($threadId <= 0 || threads_get($threadId) === null) {
            json_error('Thread not found.', 404);
        }
        threads_set_title($threadId, (string) ($body['title'] ?? ''));
        json_response(['ok' => true]);
        // no break

    case 'delete':
        $threadId = (int) ($body['id'] ?? 0);
        if ($threadId <= 0) {
            json_error('A valid thread id is required.', 400);
        }
        threads_delete($threadId);
        json_response(['ok' => true]);
        // no break

    default:
        json_error('Unknown action.', 400);
}

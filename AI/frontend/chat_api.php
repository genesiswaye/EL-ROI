<?php
/**
 * Chatbot proxy: the browser talks to this file, never to the AI service.
 *
 *   POST chat_api.php            {message}   -> {reply, source}
 *   GET  chat_api.php?history=1              -> {messages:[{role,message,created_at}]}
 *   POST chat_api.php?clear=1                -> {cleared:true}
 *
 * The user identity comes from the PHP session, and the request to the AI
 * service is authenticated with AI_SERVICE_TOKEN, so nobody can read or
 * write another user's conversation.
 */
session_start();
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/ai_client.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
    json_out(['error' => 'Please sign in again.'], 401);
}

$userId = (int) $_SESSION['user_id'];
$role   = (string) $_SESSION['role'];
$name   = (string) ($_SESSION['name'] ?? '');

if (!in_array($role, ['student', 'lecturer', 'company'], true)) {
    json_out(['error' => 'The assistant is available to students, lecturers and companies.'], 403);
}

/* ---- History ---- */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['history'])) {
    $resp = sl_ai_request('GET', '/chat/history/' . $userId . '?limit=20', null, 8);
    if ($resp === null) {
        // Fall back to the database so history still shows if the service is down
        $stmt = $pdo->prepare('SELECT role, message, created_at FROM chatbot_messages WHERE user_id = ? ORDER BY id DESC LIMIT 20');
        $stmt->execute([$userId]);
        $resp = ['messages' => array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC))];
    }
    json_out($resp);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['error' => 'Method not allowed'], 405);
}

csrf_verify();

/* ---- Clear history ---- */
if (isset($_GET['clear'])) {
    $resp = sl_ai_request('DELETE', '/chat/history/' . $userId, null, 8);
    json_out($resp ?? ['error' => 'Could not clear history right now.'], $resp ? 200 : 503);
}

/* ---- Send a message ---- */
$input   = json_decode((string) file_get_contents('php://input'), true);
$message = trim((string) ($input['message'] ?? ($_POST['message'] ?? '')));

if ($message === '') {
    json_out(['error' => 'Please type a message.'], 422);
}
if (mb_strlen($message) > 2000) {
    json_out(['error' => 'Messages are limited to 2,000 characters.'], 422);
}

$resp = sl_ai_request('POST', '/chat', [
    'user_id' => $userId,
    'role'    => $role,
    'name'    => $name,
    'message' => $message,
], (int) env('LLM_TIMEOUT', 25) + 5);

if ($resp === null || !isset($resp['reply'])) {
    json_out([
        'reply'  => "Sorry, the StudentLancer assistant is unavailable right now. Please try again shortly - everything else on the platform keeps working.",
        'source' => 'unavailable',
    ], 503);
}

json_out(['reply' => (string) $resp['reply'], 'source' => (string) ($resp['source'] ?? 'llm')]);

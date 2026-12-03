<?php
session_start();
require_once "../config/database.php";

if (!isset($_SESSION['user_id'], $_GET['application_id'])) {
    http_response_code(403);
    exit;
}

$application_id = (int) $_GET['application_id'];

/* Only the applicant and the job owner may read this conversation */
$stmt = $pdo->prepare("
    SELECT applications.student_id, jobs.created_by
    FROM applications
    JOIN jobs ON jobs.id = applications.job_id
    WHERE applications.id = ?
");
$stmt->execute([$application_id]);
$conv = $stmt->fetch(PDO::FETCH_ASSOC);
$me = (int) $_SESSION['user_id'];

if (!$conv || ($me !== (int) $conv['student_id'] && $me !== (int) $conv['created_by'])) {
    http_response_code(403);
    exit;
}

$stmt = $pdo->prepare("
    SELECT *
    FROM messages
    WHERE application_id = ?
    ORDER BY created_at ASC
");

$stmt->execute([$application_id]);

$messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($messages as $msg):
?>

<div class="message <?= $msg['sender_id'] == $_SESSION['user_id'] ? 'message-sent' : 'message-received' ?>">

    <div class="message-content">

        <div class="message-bubble <?= $msg['sender_id'] == $_SESSION['user_id'] ? 'message-bubble-sent' : '' ?>">

            <p><?= htmlspecialchars($msg['message']) ?></p>

        </div>

        <p class="message-time">
            <?= date("H:i", strtotime($msg['created_at'])) ?>
        </p>

    </div>

</div>

<?php endforeach; ?>
<?php
/**
 * Student withdraws one of their own PENDING applications (POST + CSRF).
 * Hired, completed or rejected applications cannot be withdrawn here.
 */
session_start();
require_once "../config/database.php";
require_once "../includes/auth_guard.php";

if (($_SESSION['role'] ?? '') !== 'student') {
    http_response_code(403);
    exit('Unauthorized access');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: my_applications.php');
    exit();
}
csrf_verify();

$studentId = (int) $_SESSION['user_id'];
$appId     = (int) ($_POST['application_id'] ?? 0);

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        SELECT id FROM applications
        WHERE id = ? AND student_id = ? AND status = 'pending'
        FOR UPDATE
    ");
    $stmt->execute([$appId, $studentId]);
    if (!$stmt->fetch()) {
        $pdo->rollBack();
        header('Location: my_applications.php?notice=not_withdrawable');
        exit();
    }

    // The employer may already have messaged this applicant; that thread is
    // kept (messages -> applications is ON DELETE RESTRICT), so the
    // application cannot be removed in that case.
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM messages WHERE application_id = ?');
    $stmt->execute([$appId]);
    if ((int) $stmt->fetchColumn() > 0) {
        $pdo->rollBack();
        header('Location: my_applications.php?notice=has_messages');
        exit();
    }

    $pdo->prepare('DELETE FROM applications WHERE id = ?')->execute([$appId]);
    $pdo->commit();

    header('Location: my_applications.php?notice=withdrawn');
    exit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('withdraw_application failed: ' . $e->getMessage());
    header('Location: my_applications.php?notice=failed');
    exit();
}

<?php
/* AUTH: admin login (admins table) with a finance role */
require_once __DIR__ . "/middleware.php";
requireAdminRole(['finance_admin']);

require_once "../config/database.php";
require_once "../wallet/transaction.php";
require_once "../includes/audit.php";
require_once "../includes/notifications.php";

/* =========================
   METHOD CHECK
========================= */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die("Method not allowed");
}

/* =========================
   CSRF VALIDATION
========================= */

if (
    !isset($_POST['csrf_token'], $_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
) {
    die("Invalid CSRF token");
}

/* =========================
   INPUT VALIDATION
========================= */

$withdrawal_id = isset($_POST['withdrawal_id']) ? (int) $_POST['withdrawal_id'] : 0;
$action = $_POST['action'] ?? '';

if ($withdrawal_id <= 0) {
    die("Invalid withdrawal ID");
}

if (!in_array($action, ['approve', 'reject'], true)) {
    die("Invalid action");
}

/* =========================
   PROCESS WITHDRAWAL
========================= */

try {

    /* FETCH WITHDRAWAL */

    $stmt = $pdo->prepare("
    SELECT user_id
    FROM withdrawals
    WHERE id = ?
");

    $stmt->execute([$withdrawal_id]);

    $withdrawal = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$withdrawal) {
        throw new Exception("Withdrawal not found");
    }

    processWithdrawal($pdo, $withdrawal_id, $action);

    
    if ($action === 'approve') {

    createNotification(
        $pdo,
        $withdrawal['user_id'],
        'withdrawal_approved',
        'Withdrawal Approved',
        'Your withdrawal request has been approved.',
        '../wallet/wallet_history.php'
    );


        logAudit(
            $pdo,
            null, // admins are not rows in users; admin id is in the description
            'withdrawal_approved',
            'withdrawal',
            $withdrawal_id,
            'Admin #' . (int) $_SESSION['admin_id'] . ' approved withdrawal request'
        );
    } else {

        createNotification(
            $pdo,
            $withdrawal['user_id'],
            'withdrawal_rejected',
            'Withdrawal Rejected',
            'Your withdrawal request was rejected.',
            '../wallet/wallet_history.php'
        );

        logAudit(
            $pdo,
            null, // admins are not rows in users; admin id is in the description
            'withdrawal_rejected',
            'withdrawal',
            $withdrawal_id,
            'Admin #' . (int) $_SESSION['admin_id'] . ' rejected withdrawal request'
        );
    }

    header("Location: withdrawal.php?success=1");
    exit();
} catch (Exception $e) {

    logAudit(
        $pdo,
        null, // admins are not rows in users; admin id is in the description
        'withdrawal_processing_failed',
        'withdrawal',
        $withdrawal_id,
        $e->getMessage()
    );

    die($e->getMessage());
}

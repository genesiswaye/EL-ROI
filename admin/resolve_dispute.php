<?php

require "middleware.php";
require "helper.php";

requireRole([
    'support_admin',
    'super_admin'
]);

require_once "../config/database.php";

if (

    $_SERVER['REQUEST_METHOD']
    !== 'POST'

) {

    header(
        "Location: dispute.php"
    );

    exit();
}

csrf_verify();

$dispute_id =
    (int)(
        $_POST['dispute_id']
        ?? 0
    );

$action =
    $_POST['action']
    ?? '';

$resolution =
    trim(
        $_POST['resolution']
            ?? ''
    );

$admin_id =
    $_SESSION['admin_id'];

if (

    $dispute_id <= 0

    ||

    $resolution === ''

) {

    die("Invalid request");
}

require_once "../wallet/transaction.php";
require_once "../includes/notifications.php";

try {

    $pdo->beginTransaction();

    /* Load and lock the dispute */
    $stmt = $pdo->prepare("
        SELECT d.id, d.job_id, d.status AS dispute_status, j.created_by, j.title
        FROM disputes d
        JOIN jobs j ON d.job_id = j.id
        WHERE d.id = ?
        FOR UPDATE
    ");
    $stmt->execute([$dispute_id]);
    $data = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$data) {
        throw new Exception("Dispute not found");
    }
    if ($data['dispute_status'] !== 'open') {
        throw new Exception("Dispute already resolved");
    }

    $job_id = (int) $data['job_id'];

    /* The money in question is the escrow that is still held for this job */
    $stmt = $pdo->prepare("
        SELECT id, employer_id, freelancer_id, amount
        FROM escrows
        WHERE job_id = ? AND status = 'held'
        ORDER BY id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([$job_id]);
    $escrow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$escrow && $action !== 'reject') {
        throw new Exception("There is no escrow held for this job, so no funds can be released or refunded. Use 'Reject' to close the dispute.");
    }

    $employer   = $escrow ? (int) $escrow['employer_id'] : (int) $data['created_by'];
    $freelancer = $escrow ? (int) $escrow['freelancer_id'] : 0;
    $amount     = $escrow ? (float) $escrow['amount'] : 0.0;

    /* Decision logic – every movement goes through the wallet ledger */
    switch ($action) {

        case 'release_full':
            // Freelancer is paid (5% platform fee applies, as for normal completion)
            releaseFunds($pdo, $employer, $freelancer, $amount, $job_id);
            $escrow_status = 'released';
            $new_job = 'completed';
            $new_application = 'completed';
            break;

        case 'refund_full':
            refundEscrowFunds($pdo, $employer, $amount, $job_id, "Escrow refunded after dispute #{$dispute_id}");
            $escrow_status = 'refunded';
            $new_job = 'cancelled';
            $new_application = 'rejected';
            break;

        case 'partial_refund':
            // 10% to the freelancer for work done, 90% back to the employer
            $freelancer_part = round($amount * 0.10, 2);
            $employer_part   = round($amount - $freelancer_part, 2);
            releaseFunds($pdo, $employer, $freelancer, $freelancer_part, $job_id);
            refundEscrowFunds($pdo, $employer, $employer_part, $job_id, "Partial escrow refund (90%) after dispute #{$dispute_id}");
            $escrow_status = 'refunded';
            $new_job = 'cancelled';
            $new_application = 'rejected';
            break;

        case 'reject':
            // Dispute dismissed: nothing moves, work continues
            $escrow_status = null;
            $new_job = $escrow ? 'in_progress' : null;
            $new_application = null;
            break;

        default:
            throw new Exception("Invalid action");
    }

    if ($escrow && $escrow_status !== null) {
        $pdo->prepare("UPDATE escrows SET status = ? WHERE id = ?")
            ->execute([$escrow_status, $escrow['id']]);
    }

    if ($new_job !== null) {
        $pdo->prepare("UPDATE jobs SET status = ? WHERE id = ?")
            ->execute([$new_job, $job_id]);
    }

    if ($new_application !== null && $freelancer) {
        $pdo->prepare("
            UPDATE applications SET status = ?
            WHERE job_id = ? AND student_id = ? AND status = 'accepted'
        ")->execute([$new_application, $job_id, $freelancer]);

        if ($new_application === 'completed') {
            $pdo->prepare("UPDATE users SET completed_jobs = completed_jobs + 1 WHERE id = ?")
                ->execute([$freelancer]);
        }
    }

    $pdo->prepare("UPDATE disputes SET status = 'resolved', resolution = ? WHERE id = ?")
        ->execute([$resolution, $dispute_id]);

    $pdo->prepare("
        INSERT INTO audit_logs (user_id, action, target_type, target_id, description, ip_address)
        VALUES (NULL, 'dispute_resolved', 'dispute', ?, ?, ?)
    ")->execute([
        $dispute_id,
        "Admin #{$admin_id} resolved dispute #{$dispute_id} using {$action}",
        $_SERVER['REMOTE_ADDR'] ?? null
    ]);

    $pdo->commit();

    /* Tell both parties */
    $labels = [
        'release_full'   => 'Funds were released to the freelancer.',
        'refund_full'    => 'The escrow was refunded to the employer.',
        'partial_refund' => 'The escrow was split: 10% to the freelancer, 90% refunded to the employer.',
        'reject'         => 'The dispute was dismissed; the job continues.',
    ];
    foreach (array_filter([$employer, $freelancer]) as $party) {
        createNotification(
            $pdo,
            $party,
            'dispute_resolved',
            'Dispute Resolved',
            'Your dispute for "' . $data['title'] . '" was resolved. ' . $labels[$action],
            '../wallet/wallet_history.php'
        );
    }

    header("Location: dispute.php");
    exit();

} catch (Exception $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    header("Location: ../errors/error.php?message=" . urlencode($e->getMessage()) . "&return=" . urlencode("admin/dispute.php"));
    exit();
}

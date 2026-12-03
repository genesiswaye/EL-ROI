<?php

session_start();
require_once "../config/database.php";
require_once "../wallet/transaction.php";
require_once "../includes/audit.php";
require_once "../includes/notifications.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: ../index.php");
    exit();
}
csrf_verify();

$proposal_id = (int) ($_POST['proposal_id'] ?? 0);
$job_id = (int) ($_POST['job_id'] ?? 0);
$employer_id = (int) $_SESSION['user_id'];

try {

    $pdo->beginTransaction();

    /* 1. Verify the job belongs to the current user and is still open */
    $stmt = $pdo->prepare("
        SELECT id, title, status
        FROM jobs
        WHERE id = ? AND created_by = ? AND is_deleted = 0
        FOR UPDATE
    ");
    $stmt->execute([$job_id, $employer_id]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$job) {
        throw new Exception("Unauthorized action");
    }
    if ($job['status'] !== 'open') {
        throw new Exception("This job is no longer open for hiring");
    }

    /* 2. Validate the application */
    $stmt = $pdo->prepare("
        SELECT bid_amount, student_id, status
        FROM applications
        WHERE id = ? AND job_id = ?
        FOR UPDATE
    ");
    $stmt->execute([$proposal_id, $job_id]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$application) {
        throw new Exception("Application not found");
    }

    $jobTitle = $job['title'];

    if ($application['status'] !== 'pending') {
        throw new Exception("Application already processed");
    }

    $amount = (float)$application['bid_amount'];
    $freelancer_id = (int) $application['student_id'];


    /* 2. CHECK ESCROW BEFORE INSERT */

    $stmt = $pdo->prepare("
    SELECT id FROM escrows WHERE job_id = ? AND status = 'held'
");
    $stmt->execute([$job_id]);

    if ($stmt->fetch()) {
        throw new Exception("Escrow already exists");
    }



    /* 3. LOCK MONEY (ESCROW) */

    $escrowAttempted = true;
    holdFunds($pdo, $employer_id, $amount, $job_id);


    /* 4. Accept selected proposal */

    $stmt = $pdo->prepare("
        UPDATE applications
        SET status = 'accepted'
        WHERE id = ?
    ");
    $stmt->execute([$proposal_id]);

        $stmt = $pdo->prepare("
        SELECT id, student_id
        FROM applications
        WHERE job_id = ?
        AND id != ?
    ");
    $stmt->execute([$job_id, $proposal_id]);

    $rejectedApplicants = $stmt->fetchAll(PDO::FETCH_ASSOC);


    /* 5. Reject others */

    $stmt = $pdo->prepare("
        UPDATE applications
        SET status = 'rejected'
        WHERE job_id = ?
        AND id != ?
    ");
    $stmt->execute([$job_id, $proposal_id]);

    foreach ($rejectedApplicants as $rejected) {

    createNotification(
        $pdo,
        $rejected['student_id'],
        'application_rejected',
        'Application Update',
        'Unfortunately, your application "' . $jobTitle . '" was not selected.' ,
        '../jobs/view_job.php?application_id=' . $proposal_id

    );
}


    /* 6. CREATE ESCROW RECORD */

    $stmt = $pdo->prepare("
        INSERT INTO escrows (job_id, employer_id, freelancer_id, amount, status)
        VALUES (?, ?, ?, ?, 'held')
    ");

    $stmt->execute([
        $job_id,
        $employer_id,
        $freelancer_id,
        $amount
    ]);


    /* 7. Update job */

    $stmt = $pdo->prepare("
        UPDATE jobs
        SET status = 'in_progress'
        WHERE id = ?
    ");
    $stmt->execute([$job_id]);


    $pdo->commit();

    createNotification(
    $pdo,
    $freelancer_id,
    'proposal_accepted',
    'Proposal Accepted',
    'Your proposal for "' . $jobTitle . '" has been accepted and work can now begin.',
    '../messages/messages.php?application_id=' . $proposal_id
);

    /* 🔥 AUDIT LOG */

    logAudit(
        $pdo,
        $employer_id,
        'proposal_accepted',
        'job',
        $job_id,
        'Employer accepted freelancer proposal'
    );

    header("Location: jobs_in_progress.php");
    exit();
} catch (Exception $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Record a failed escrow hold only if money was actually being moved
    // (permission/validation errors are kept in the audit log only)
    if (!empty($escrowAttempted)) logTransaction(
        $pdo,
        $employer_id,
        'escrow_hold',
        $amount ?? 0,
        null,
        'failed',
        $e->getMessage(),
        $job_id
    );
    
    logAudit(
    $pdo,
    $employer_id,
    'proposal_accept_failed',
    'job',
    $job_id,
    $e->getMessage()
);

    header(
        "Location: ../errors/error.php?message=" .
            urlencode($e->getMessage()) .
            "&return=" .
            urlencode("dashboard/overview.php?job_id=" . $job_id)
    );
    exit();
}

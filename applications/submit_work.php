<?php
session_start();
require_once "../config/database.php";
require_once "../includes/auth_guard.php";
require_once "../includes/uploads.php";
require_once "../includes/notifications.php";

if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'student') {
    die("Unauthorized access");
}

$student_id = $_SESSION['user_id'];

/* =========================
   VALIDATE INPUT
========================= */

if (!isset($_GET['application_id'])) {
    die("Application not specified");
}

$application_id = (int) $_GET['application_id'];

/* =========================
   VERIFY OWNERSHIP
========================= */

$stmt = $pdo->prepare("
    SELECT applications.*, jobs.title, jobs.created_by
    FROM applications
    JOIN jobs ON applications.job_id = jobs.id
    WHERE applications.id = ? 
      AND applications.student_id = ? 
      AND applications.status = 'accepted'
");

$stmt->execute([$application_id, $student_id]);
$app = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$app) {
    die("Invalid application");
}

/* =========================
   HANDLE SUBMISSION
========================= */

$form_error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    csrf_verify();

    $message = trim($_POST['message'] ?? '');

    /* Work that was already accepted cannot be replaced */
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM work_submissions WHERE application_id = ? AND status = 'accepted'");
    $stmt->execute([$application_id]);
    if ((int) $stmt->fetchColumn() > 0) {
        die("This work has already been accepted.");
    }

    try {
        $up = sl_store_upload($_FILES['submission_file'] ?? [], 'submissions', SL_UPLOAD_WORK, 25 * 1048576, 'submission_');

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT MAX(version) FROM work_submissions WHERE application_id = ? FOR UPDATE");
        $stmt->execute([$application_id]);
        $new_version = ((int) $stmt->fetchColumn()) + 1;

        $stmt = $pdo->prepare("
            INSERT INTO work_submissions
            (application_id, file_path, file_name, file_type, file_size, message, status, version)
            VALUES (?, ?, ?, ?, ?, ?, 'submitted', ?)
        ");
        $stmt->execute([
            $application_id,
            $up['stored'],
            $up['original'],
            $up['mime'],
            $up['size'],
            $message,
            $new_version
        ]);
        $submission_id = (int) $pdo->lastInsertId();

        $pdo->commit();

        createNotification(
            $pdo,
            (int) $app['created_by'],
            'work_submitted',
            $new_version > 1 ? 'Revised Work Submitted' : 'Work Submitted',
            'New work was submitted for "' . $app['title'] . '" (version ' . $new_version . ').',
            '../applications/review_submission.php?submission_id=' . $submission_id
        );

        header("Location: ../messages/messages.php?application_id=" . $application_id);
        exit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!empty($up['stored'])) {
            @unlink(__DIR__ . '/../uploads/submissions/' . $up['stored']);
        }
        $form_error = $e instanceof RuntimeException ? $e->getMessage() : 'Could not save your submission. Please try again.';
        if (!($e instanceof RuntimeException)) {
            error_log('submit_work failed: ' . $e->getMessage());
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Submit Work - StudentLancer</title>
    <link rel="stylesheet" href="submit_work.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
</head>
<body>
    <div class="page">
        <a href="../messages/messages.php" class="back-link">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            Back to previous page
        </a>

        <div class="page-header">
            <h1 class="page-title">Submit Work</h1>
            <p class="page-subtitle">Upload your completed work for employer review. You can also include a short note explaining what you submitted.</p>
        </div>

        <div class="card">
            <div class="job-pill">
                <?= htmlspecialchars($app['title']) ?>
            </div>

            <?php if (!empty($form_error)): ?>
                <p class="helper-text" style="color:#b91c1c;margin-bottom:12px;"><?= htmlspecialchars($form_error) ?></p>
            <?php endif; ?>
            <form method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label for="submission_file" class="form-label">Upload File</label>

                    <div class="file-upload-wrapper">
                        <span id="file-name" class="file-name">Choose your work file</span>

                        <label for="submission_file" class="file-upload-btn">
                            Browse
                        </label>

                        <input
                            type="file"
                            name="submission_file"
                            id="submission_file"
                            class="file-input"
                            required>
                    </div>

                    <p class="helper-text">Upload the final file or revision you want the employer to review.</p>
                </div>

                <div class="form-group">
                    <label for="message" class="form-label">Message (optional)</label>
                    <textarea
                        name="message"
                        id="message"
                        class="form-textarea"
                        placeholder="Explain what you submitted, mention changes made, or add any helpful context..."></textarea>
                </div>

                <button type="submit" class="submit-btn">Submit Work</button>
            </form>
        </div>
    </div>

    <script>
        const fileInput = document.getElementById("submission_file");
        const fileName = document.getElementById("file-name");

        fileInput.addEventListener("change", function () {
            if (this.files && this.files.length > 0) {
                fileName.textContent = this.files[0].name;
            } else {
                fileName.textContent = "Choose your work file";
            }
        });
    </script>
</body>
</html>
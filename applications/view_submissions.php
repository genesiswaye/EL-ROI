<?php
session_start();
require_once "../config/database.php";
require_once "../includes/auth_guard.php";

if (!isset($_SESSION['user_id'])) {
    die("Unauthorized access");
}

$employer_id = (int) $_SESSION['user_id'];

if (!isset($_GET['submission_id'])) {
    die("Submission not specified");
}

$submission_id = (int) $_GET['submission_id'];

$user_id = (int) $_SESSION['user_id'];

$stmt = $pdo->prepare("
SELECT
    work_submissions.id,
    work_submissions.file_path,
    work_submissions.file_name,
    work_submissions.message,
    work_submissions.status,
    work_submissions.version,
    work_submissions.created_at,
    work_submissions.file_type,
    work_submissions.file_size,

    applications.id AS application_id,
    applications.student_id,
    applications.job_id,

    users.full_name AS student_name,
    users.email AS student_email,

    jobs.title,
    jobs.created_by

FROM work_submissions
JOIN applications
    ON work_submissions.application_id = applications.id
JOIN users
    ON applications.student_id = users.id
JOIN jobs
    ON applications.job_id = jobs.id

WHERE work_submissions.id = ?
AND (
        jobs.created_by = ?
        OR applications.student_id = ?
    )
");

$stmt->execute([
    $submission_id,
    $user_id,
    $employer_id
]);

$submission = $stmt->fetch(PDO::FETCH_ASSOC);

$return_url =
"../messages/messages.php";

if (!$submission) {
    header("Location: ../errors/error.php?message=" . urlencode("Submission not found") . "&return=" . urlencode($return_url));
    exit();
}


function formatStatus($status)
{
    return match ($status) {
        'submitted' => 'Awaiting Review',
        'revision_requested' => 'Revision Requested',
        'accepted' => 'Accepted',
        default => ucfirst($status)
    };
}


function formatFileSize($bytes)
{
    if (!$bytes || $bytes <= 0) {
        return 'Unknown size';
    }

    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 2) . ' MB';
    }

    if ($bytes >= 1024) {
        return round($bytes / 1024, 2) . ' KB';
    }

    return $bytes . ' bytes';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Review Submission - StudentLancer</title>
    <link rel="stylesheet" href="review_submission.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <style>
        .back-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            color: #4B2E83;
            text-decoration: none;
            font-weight: 600;
            padding-left: 0.5rem;
            padding-top:0.5rem;
        }

        .back-btn:hover {
            opacity: .8;
        }
    </style>
</head>

<body>
    <div class="page">
        <a href="javascript:history.back()" class="back-btn">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <line x1="19" y1="12" x2="5" y2="12"></line>
                <polyline points="12 19 5 12 12 5"></polyline>
            </svg>
            Back
        </a>

        <div class="card">
            <div class="card-header">
                <h1 class="page-title">Final Submission</h1>
                <!-- <p class="page-subtitle">Review the freelancer’s submitted work, download the file if needed, and decide whether to approve it or request changes.</p> -->
            </div>

            <div class="card-body">
                <div class="top-grid">
                    <div class="info-panel">
                        <div class="section-title">Submission Details</div>

                        <div class="detail-row">
                            <div class="detail-label">Project</div>
                            <div class="detail-value"><?= htmlspecialchars($submission['title']) ?></div>
                        </div>

                        <div class="detail-row">
                            <div class="detail-label">Freelancer</div>
                            <div class="detail-value"><?= htmlspecialchars($submission['student_name']) ?></div>
                        </div>

                        <div class="detail-row">
                            <div class="detail-label">Version</div>
                            <div class="detail-value">Version <?= (int)$submission['version'] ?></div>
                        </div>

                        <div class="detail-row">
                            <div class="detail-label">Status</div>
                            <div class="detail-value muted">
                                <span class="status-badge 
                                    <?= $submission['status'] === 'accepted' ? 'status-accepted' : '' ?>
                                    <?= $submission['status'] === 'revision_requested' ? 'status-revision' : '' ?>
                                    <?= $submission['status'] === 'submitted' ? 'status-submitted' : '' ?>">
                                    <?= htmlspecialchars(formatStatus($submission['status'])) ?>
                                </span>
                            </div>
                        </div>
                        <div class="detail-row">
                            <div class="detail-label">Submitted On</div>
                            <div class="detail-value">
                                <?= date('F j, Y \a\t g:i A', strtotime($submission['created_at'])) ?>
                            </div>
                        </div>
                    </div>

                    <div class="file-panel">
                        <div class="section-title">Attached File</div>

                        <div class="file-name-box">
                            <?= htmlspecialchars($submission['file_name']) ?>
                        </div>

                        <div class="file-actions">
                            <a href="view_submission_file.php?submission_id=<?= $submission['id'] ?>"
                                target="_blank"
                                class="btn btn-outline">
                                View File
                            </a>

                            <a href="download_submission_file.php?submission_id=<?= $submission['id'] ?>"
                                class="btn btn-outline">
                                Download File
                            </a>
                        </div>

                        <div class="detail-row" style="margin: 0.75rem 0.1rem;">
                            <div class="detail-label">File Type</div>
                            <div class="detail-value muted">
                                <?= htmlspecialchars($submission['file_type'] ?: 'Unknown') ?>
                            </div>
                        </div>

                        <div class="detail-row" style="margin-bottom: 1rem;">
                            <div class="detail-label">File Size</div>
                            <div class="detail-value muted">
                                <?= htmlspecialchars(formatFileSize($submission['file_size'])) ?>
                            </div>
                        </div>

                    </div>
                </div>

                <div class="message-panel">
                    <div class="section-title">Freelancer Note</div>

                    <?php if (!empty($submission['message'])): ?>
                        <div class="message-text"><?= htmlspecialchars($submission['message']) ?></div>
                    <?php else: ?>
                        <div class="message-text empty-message">No message was included with this submission.</div>
                    <?php endif; ?>
                </div>


            </div>
        </div>
    </div>





    <script>
        function openAcceptModal() {
            document.getElementById("acceptModal").style.display = "flex";
        }

        function openRevisionModal() {
            document.getElementById("revisionModal").style.display = "flex";
        }

        function closeModal(id) {
            document.getElementById(id).style.display = "none";
        }

        window.addEventListener("click", function(e) {
            const acceptModal = document.getElementById("acceptModal");
            const revisionModal = document.getElementById("revisionModal");

            if (e.target === acceptModal) {
                acceptModal.style.display = "none";
            }

            if (e.target === revisionModal) {
                revisionModal.style.display = "none";
            }
        });
    </script>
</body>

</html>
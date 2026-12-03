<?php
session_start();
require_once "../config/database.php";
require_once "../includes/uploads.php";
require_once "../includes/ai_client.php";
require_once "../includes/notifications.php";

if (!isset($_SESSION['user_id'])) {
    header("Location: ../auth/login_selector.php");
    exit();
}

/* Only students can apply for jobs */
if (($_SESSION['role'] ?? '') !== 'student') {
    header("Location: ../errors/error.php?message=" . urlencode("Only students can apply for jobs.") . "&return=" . urlencode("dashboard/overview.php"));
    exit();
}

$student_id = (int) $_SESSION['user_id'];

if (!isset($_GET['job_id'])) {
    die("Job not specified");
}

$job_id = (int) $_GET['job_id'];

/* FETCH JOB */
$stmt = $pdo->prepare("
SELECT id, title, budget, created_by
FROM jobs
WHERE id = ? AND status = 'open' AND is_deleted = 0
");
$stmt->execute([$job_id]);
$job = $stmt->fetch();

if (!$job) {
    die("Job not found or closed");
}

/* PREVENT APPLYING TO OWN JOB */
if ((int) $job['created_by'] === $student_id) {
    die("You cannot apply to your own job.");
}

/* CHECK IF STUDENT ALREADY APPLIED */
$stmt = $pdo->prepare("SELECT id FROM applications WHERE job_id = ? AND student_id = ?");
$stmt->execute([$job_id, $student_id]);
$already_applied = $stmt->fetch();

$form_error = null;

/* HANDLE FORM SUBMISSION */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_verify();

    if ($already_applied) {
        die("You already submitted a proposal for this job.");
    }

    $bid_amount    = (float) ($_POST['bid_amount'] ?? 0);
    $delivery_days = (int) ($_POST['estimated_delivery_days'] ?? 0);
    $portfolio     = trim((string) ($_POST['portfolio_link'] ?? ''));

    $cover_letter_name = null;
    $sample_file = null;
    $storedFiles = [];

    try {
        if ($bid_amount <= 0) {
            throw new RuntimeException("Enter a valid bid amount.");
        }
        if ($delivery_days <= 0 || $delivery_days > 365) {
            throw new RuntimeException("Enter a valid delivery time (1–365 days).");
        }
        if ($portfolio !== '' && !filter_var($portfolio, FILTER_VALIDATE_URL)) {
            throw new RuntimeException("The portfolio link must be a valid URL.");
        }

        /* COVER LETTER (required) */
        $up = sl_store_upload($_FILES['cover_letter'] ?? [], 'cover_letters', SL_UPLOAD_DOCS, 5 * 1048576, time() . '_');
        $cover_letter_name = $up['stored'];
        $storedFiles[] = __DIR__ . '/../uploads/cover_letters/' . $cover_letter_name;

        /* SAMPLE WORK (optional) */
        if (!empty($_FILES['sample_file']['name'])) {
            $up = sl_store_upload(
                $_FILES['sample_file'],
                'samples',
                array_merge(SL_UPLOAD_DOCS, SL_UPLOAD_IMAGES, ['zip']),
                10 * 1048576,
                time() . '_'
            );
            $sample_file = $up['stored'];
            $storedFiles[] = __DIR__ . '/../uploads/samples/' . $sample_file;
        }

        /* INSERT APPLICATION */
        $proposal_text = $portfolio !== '' ? 'Portfolio: ' . $portfolio : '';

        $stmt = $pdo->prepare("
            INSERT INTO applications
            (job_id, student_id, proposal_text, bid_amount, estimated_delivery_days, cover_letter_file, sample_file, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')
        ");
        $stmt->execute([
            $job_id,
            $student_id,
            $proposal_text,
            $bid_amount,
            $delivery_days,
            $cover_letter_name,
            $sample_file
        ]);
        $application_id = (int) $pdo->lastInsertId();

        /* AI SCORE – from the trained model; left empty if the AI service is down */
        sl_ai_refresh_application_scores($pdo, [$application_id]);

        createNotification(
            $pdo,
            (int) $job['created_by'],
            'new_application',
            'New Application',
            'A student applied for "' . $job['title'] . '".',
            '../jobs/view_applications.php?job_id=' . $job_id
        );

        header("Location: browse_jobs.php?applied=1");
        exit();

    } catch (RuntimeException $e) {
        foreach ($storedFiles as $f) {
            @unlink($f);
        }
        $form_error = $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <title>Submit Proposal</title>

    <link rel="stylesheet" href="../dist/output.css">

</head>

<body class="bg-[#F7F8FA]">

    <div class="max-w-2xl mx-auto py-10 px-6">

        <h1 class="text-2xl font-semibold mb-6">
            Apply for: <?= htmlspecialchars($job['title']) ?>
        </h1>

        <div class="bg-white p-6 rounded-lg shadow">

            <p class="text-gray-600 mb-6">
                Project Budget: ₦<?= number_format($job['budget']) ?>
            </p>

            <?php if (!empty($form_error)): ?>
                <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"><?= htmlspecialchars($form_error) ?></div>
            <?php endif; ?>

            <form method="POST" enctype="multipart/form-data" class="flex flex-col gap-4">
                <?= csrf_field() ?>

                <!-- Cover Letter -->

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Upload Cover Letter (PDF or Word)
                    </label>

                    <label class="flex items-center justify-between border border-gray-300 rounded-lg px-4 py-3 cursor-pointer hover:border-[#4B2E83] transition">

                        <span id="fileName" class="text-gray-500 text-sm">
                            Choose your cover letter
                        </span>

                        <span class="bg-[#4B2E83] text-white text-sm px-4 py-2 rounded-lg">
                            Browse
                        </span>

                        <input
                            type="file"
                            name="cover_letter"
                            accept=".pdf,.doc,.docx,.odt,.rtf,.txt"
                            required
                            class="hidden"
                            onchange="updateFileName(this)">
                    </label>
                </div>


                <!-- Bid Amount -->

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Your Bid (₦)
                    </label>

                    <input
                        type="number"
                        name="bid_amount"
                        required
                        placeholder="Enter your bid amount"
                        class="w-full rounded-lg border border-gray-300 px-4 py-3
                            focus:ring-2 focus:ring-[#4B2E83] focus:border-[#4B2E83]
                            outline-none transition">
                </div>


                <!-- Estimated Delivery -->

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Estimated Delivery Time (days)
                    </label>

                    <input
                        type="number"
                        name="estimated_delivery_days"
                        required
                        placeholder="How many days will you take?"
                        class="w-full rounded-lg border border-gray-300 px-4 py-3
                            focus:ring-2 focus:ring-[#4B2E83] focus:border-[#4B2E83]
                            outline-none transition">
                </div>


                <!-- Portfolio -->

                <!-- <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Portfolio Link
                    </label>

                    <input
                        type="url"
                        name="portfolio_link"
                        placeholder="https://yourportfolio.com"
                        class="w-full rounded-lg border border-gray-300 px-4 py-3
                            focus:ring-2 focus:ring-[#4B2E83] focus:border-[#4B2E83]
                            outline-none transition">
                </div> -->


                <!-- Sample Work -->

                <div>

                    <label class="block text-sm font-medium text-gray-700 mb-2">
                        Upload Sample Work (Optional)
                    </label>

                    <label class="flex items-center justify-between border border-gray-300 rounded-lg px-4 py-3 cursor-pointer hover:border-[#4B2E83] transition">

                        <span id="sampleFileName" class="text-gray-500 text-sm">
                            Attach a sample of your work
                        </span>

                        <span class="bg-gray-200 text-gray-700 text-sm px-4 py-2 rounded-lg">
                            Browse
                        </span>

                        <input
                            type="file"
                            name="sample_file"
                            accept=".pdf,.png,.jpg,.jpeg,.zip,.doc,.docx"
                            class="hidden"
                            onchange="updateSampleFileName(this)">

                    </label>

                    <p class="text-xs text-gray-500 mt-1">
                        Optional: upload design files, writing samples, screenshots, etc.
                    </p>

                </div>



                <button
                    class="w-full bg-[#4B2E83] text-white py-3 rounded-lg font-medium
                    hover:bg-[#5d3a9e] transition">

                    Submit Proposal

                </button>

            </form>

        </div>

    </div>
    <script>
        function updateFileName(input) {

            const fileName = input.files[0]?.name || "Choose your cover letter (PDF)";

            document.getElementById("fileName").textContent = fileName;

        }

        function updateSampleFileName(input) {

            const fileName = input.files[0]?.name || "Attach a sample of your work";

            document.getElementById("sampleFileName").textContent = fileName;

        }
    </script>
</body>

</html>
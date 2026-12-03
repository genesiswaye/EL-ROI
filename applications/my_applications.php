<?php
session_start();
require_once "../config/database.php";
require_once "../includes/auth_guard.php";

if ($_SESSION['role'] !== 'student') {
    die("Unauthorized access");
}

$student_id = $_SESSION['user_id'];

/* FETCH APPLICATIONS */

$stmt = $pdo->prepare("
SELECT 
    applications.id,
    applications.bid_amount,
    applications.status,
    applications.created_at,

    jobs.id AS job_id,
    jobs.title,
    jobs.budget,

    users.full_name AS employer_name,

    escrows.status AS escrow_status

FROM applications

JOIN jobs ON applications.job_id = jobs.id
JOIN users ON jobs.created_by = users.id

LEFT JOIN escrows 
    ON escrows.job_id = jobs.id 
    AND escrows.freelancer_id = applications.student_id

WHERE applications.student_id = ?

ORDER BY applications.created_at DESC
");

$stmt->execute([$student_id]);

$applications = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>My Applications</title>
    <link rel="stylesheet" href="../dist/output.css">
</head>

<body class="bg-[#F7F8FA] min-h-screen">
    <?php
    $activePage = "my_applications";
    include "../includes/employer_nav.php";
    ?>

    <div class="max-w-6xl mx-auto py-10 px-6">

        <h1 class="text-2xl font-semibold mb-6">My Applications</h1>

        <?php
        $notices = [
            'withdrawn'        => ['Your application was withdrawn.', 'bg-green-50 text-green-700 border-green-200'],
            'not_withdrawable' => ['Only pending applications can be withdrawn.', 'bg-yellow-50 text-yellow-800 border-yellow-200'],
            'has_messages'     => ['The employer has already messaged you about this application, so it can\'t be withdrawn. Reply in Messages to let them know you\'re no longer available.', 'bg-yellow-50 text-yellow-800 border-yellow-200'],
            'failed'           => ['Something went wrong while withdrawing. Please try again.', 'bg-red-50 text-red-700 border-red-200'],
        ];
        $notice = $notices[$_GET['notice'] ?? ''] ?? null;
        ?>
        <?php if ($notice): ?>
            <div class="mb-6 px-4 py-3 rounded-lg border text-sm <?= $notice[1] ?>"><?= e($notice[0]) ?></div>
        <?php endif; ?>

        <?php if (empty($applications)): ?>

            <div class="bg-white p-6 rounded-lg shadow text-gray-500">
                You haven’t applied to any jobs yet.
            </div>

        <?php else: ?>

            <div class="space-y-4">

                <?php foreach ($applications as $app): ?>

                    <div class="bg-white p-6 rounded-lg shadow">

                        <div class="flex justify-between items-start">

                            <div>
                                <h2 class="font-semibold text-lg">
                                    <?= htmlspecialchars($app['title']) ?>
                                </h2>

                                <p class="text-sm text-gray-500">
                                    Employer: <?= htmlspecialchars($app['employer_name']) ?>
                                </p>

                                <p class="text-sm text-gray-400 mt-1">
                                    Applied on <?= date("M d, Y", strtotime($app['created_at'])) ?>
                                </p>
                            </div>

                            <?php
                            $status = $app['status'];

                            if ($status === 'completed' && $app['escrow_status'] === 'released') {
                                $display = "Paid";
                                $color = "text-green-600";
                            } elseif ($status === 'completed') {
                                $display = "Completed (Pending Payment)";
                                $color = "text-yellow-600";
                            } else {
                                $display = ucfirst(str_replace('_', ' ', $status));
                                $color = match ($status) {
                                    'accepted' => 'text-green-600',
                                    'rejected' => 'text-red-500',
                                    'in_progress' => 'text-blue-600',
                                    default => 'text-yellow-600'
                                };
                            }
                            ?>

                            <span class="text-sm font-medium <?= $color ?>">
                                <?= $display ?>
                            </span>

                        </div>

                        <div class="mt-4 flex justify-between items-center">

                            <p class="text-[#4B2E83] font-medium">
                                Your Bid: ₦<?= number_format($app['bid_amount']) ?>
                            </p>

                            <div class="flex gap-2">

                                <!-- VIEW JOB -->
                                <a href="../jobs/view_job.php?job_id=<?= $app['job_id'] ?>"
                                    class="px-4 py-2 bg-[#4B2E83] text-white rounded-lg text-sm hover:bg-[#5d3a9e]">
                                    View Job
                                </a>

                                <!-- WITHDRAW -->
                                <?php if ($app['status'] === 'pending'): ?>
                                    <button
                                        onclick="openModal(<?= $app['id'] ?>)"
                                        class="px-4 py-2 border border-red-400 text-red-600 rounded-lg text-sm hover:bg-red-50">
                                        Withdraw
                                    </button>
                                <?php endif; ?>

                                <!-- CONTINUE WORK change to message later -->
                                <?php if ($app['status'] === 'accepted' || $app['status'] === 'in_progress'): ?>
                                    <a href="../messages/messages.php?application_id=<?= (int) $app['id'] ?>"
                                        class="px-4 py-2 bg-green-600 text-white rounded-lg text-sm hover:bg-green-700">
                                        Continue Work
                                    </a>
                                <?php endif; ?>

                            </div>

                        </div>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    </div>
    <!-- Confirm Modal -->
    <div id="confirmModal" class="fixed inset-0 bg-black bg-opacity-50 hidden items-center justify-center z-50">

        <div class="bg-white rounded-lg p-6 w-full max-w-sm">

            <h2 class="text-lg font-semibold mb-2">Withdraw Application</h2>

            <p class="text-sm text-gray-600 mb-6">
                Are you sure you want to withdraw this application?
            </p>

            <div class="flex justify-end gap-3">

                <button onclick="closeModal()"
                    class="px-4 py-2 border rounded-lg text-sm">
                    Cancel
                </button>

                <form method="POST" action="withdraw_application.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="application_id" id="confirmAppId">
                    <button type="submit"
                        class="px-4 py-2 bg-red-600 text-white rounded-lg text-sm hover:bg-red-700">
                        Yes, Withdraw
                    </button>
                </form>

            </div>

        </div>

    </div>
    <script>
        function openModal(appId) {

            const modal = document.getElementById("confirmModal");
            document.getElementById("confirmAppId").value = appId;

            modal.classList.remove("hidden");
            modal.classList.add("flex");
        }

        function closeModal() {
            const modal = document.getElementById("confirmModal");
            modal.classList.remove("flex");
            modal.classList.add("hidden");
        }
    </script>

</body>

</html>
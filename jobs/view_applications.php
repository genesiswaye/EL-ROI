<?php

session_start();

require_once "../config/database.php";
require_once "../includes/auth_guard.php";
require_once "../includes/ai_client.php";

$user_id = (int) $_SESSION['user_id'];

if (!isset($_GET['job_id'])) {
    die("Job not specified");
}

$job_id = (int) $_GET['job_id'];

/* VERIFY OWNER */
$stmt = $pdo->prepare("SELECT id, title FROM jobs WHERE id = ? AND created_by = ?");
$stmt->execute([$job_id, $user_id]);
$job = $stmt->fetch();

if (!$job) {
    die("Unauthorized job access");
}

/* AI SCORES
   Pending applicants are re-scored when the score is missing, so employers
   always see the current model's view. Nothing is invented if the AI
   service is down: the applicant shows "AI score unavailable". */
$stmt = $pdo->prepare("SELECT id FROM applications WHERE job_id = ? AND status = 'pending' AND ai_score IS NULL");
$stmt->execute([$job_id]);
$unscored = $stmt->fetchAll(PDO::FETCH_COLUMN);
if ($unscored) {
    sl_ai_refresh_application_scores($pdo, $unscored);
}

/* APPLICATIONS – ranked by AI score (best match first) */
$stmt = $pdo->prepare("
    SELECT
        applications.id,
        applications.student_id,
        applications.proposal_text,
        applications.bid_amount,
        applications.status,
        applications.created_at,
        applications.ai_score,
        users.full_name,
        users.email,
        users.rating,
        users.completed_jobs,
        student_profiles.department,
        student_profiles.level
    FROM applications
    JOIN users ON applications.student_id = users.id
    LEFT JOIN student_profiles ON users.id = student_profiles.user_id
    WHERE applications.job_id = ?
    ORDER BY
        FIELD(applications.status, 'accepted', 'completed', 'pending', 'rejected'),
        (applications.ai_score IS NULL),
        applications.ai_score DESC,
        applications.created_at ASC
");
$stmt->execute([$job_id]);
$applications = $stmt->fetchAll();

?>

<!DOCTYPE html>

<html>

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width,initial-scale=1">

    <title>

        Applications

    </title>

    <link
        rel="stylesheet"
        href="../dist/output.css">

</head>

<body
    class="bg-[#F7F8FA] min-h-screen">

    <?php

    $activePage = "my_jobs";

    include
        "../includes/employer_nav.php";

    ?>

    <div
        class="max-w-6xl mx-auto py-10 px-6">

        <h1
            class="text-2xl font-semibold mb-6">

            Applications for:

            <?= htmlspecialchars(
                $job['title']
            ) ?>

        </h1>

        <?php if (empty($applications)): ?>

            <div
                class="bg-white p-6 rounded-lg shadow">

                <p
                    class="text-gray-500">

                    No students have applied yet.

                </p>

            </div>

        <?php else: ?>

            <div class="space-y-4">

                <?php foreach ($applications as $rank => $app):

                    $statusColor = match ($app['status']) {
                        'accepted', 'completed' => 'text-green-600',
                        'rejected' => 'text-red-500',
                        default => 'text-yellow-600'
                    };

                    $statusLabel = match ($app['status']) {
                        'pending' => 'Pending',
                        'accepted' => 'Hired · In progress',
                        'completed' => 'Completed',
                        'rejected' => 'Not selected',
                        default => ucfirst($app['status'])
                    };
                ?>

                    <div
                        class="bg-white p-6 rounded-lg shadow">

                        <div
                            class="flex justify-between">

                            <div>

                                <h2
                                    class="font-semibold text-lg">

                                    <?= htmlspecialchars(

                                        $app['full_name']

                                    ) ?>

                                </h2>

                                <p
                                    class="text-sm text-gray-500">

                                    <?= htmlspecialchars(

                                        $app['department']

                                    ) ?>

                                    —

                                    Level

                                    <?= htmlspecialchars(

                                        $app['level']

                                    ) ?>

                                </p>

                                <p
                                    class="text-sm text-gray-400 mt-1">

                                    Applied on

                                    <?= date(

                                        "M d,Y",

                                        strtotime(

                                            $app['created_at']

                                        )

                                    ) ?>

                                </p>

                            </div>

                            <div
                                class="text-right">

                                <span
                                    class="<?= $statusColor ?>

font-medium text-sm">

                                    <?= htmlspecialchars($statusLabel) ?>

                                </span>

                                <p
                                    class="text-sm
font-semibold
text-[#4B2E83]
mt-2">

                                    <?php if ($app['ai_score'] !== null): ?>
                                        AI Match: <?= number_format((float) $app['ai_score'], 1) ?>%
                                        <?php if ($rank === 0 && count($applications) > 1 && $app['status'] === 'pending'): ?>
                                            <span class="ml-1 rounded bg-[#4B2E83] px-2 py-0.5 text-xs text-white">Top match</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-gray-400 font-normal">AI score unavailable</span>
                                    <?php endif; ?>


                                </p>

                                
                            </div>

                        </div>

                        <div
                            class="mt-5 flex gap-3">

                            <a

                                href="../profile/student_profile.php?user_id=<?= $app['student_id'] ?>&job_id=<?= $job_id ?>"

                                class="px-4 py-2 border border-gray-300 rounded-lg text-sm">

                                View Profile

                            </a>

                            <a

                                href="view_proposal.php?proposal_id=<?= $app['id'] ?>"

                                class="px-4 py-2 bg-[#4B2E83] text-white rounded-lg text-sm">

                                View Proposal

                            </a>

                        </div>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    </div>

</body>

</html>
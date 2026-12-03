<?php
session_start();

require_once "../config/database.php";
require_once "../includes/auth_guard.php";

if (!isset($_SESSION['user_id'])) {

    header("Location: ../auth/login.php");
    exit();
}

/* ROLE PROTECTION */

if ($_SESSION['role'] !== 'student') {

    header("Location: ../errors/error.php?message=" .
        urlencode("Unauthorized access"));

    exit();
}


$user_id = (int) $_SESSION['user_id'];

/* AI RECOMMENDATIONS
   Scores come from the trained model via the AI service and are cached in
   job_recommendations. They are recomputed when stale (new jobs, changed
   skills, new reviews, retrained model, or older than a day). If the
   service is unreachable the page still works and shows "unavailable". */
require_once "../includes/ai_client.php";

$ai_available = true;
if (sl_ai_recommendations_stale($pdo, $user_id)) {
    $ai_available = sl_ai_refresh_student_recommendations($pdo, $user_id);
}

/* GET FILTER VALUES */

$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? 'all';
$role = $_GET['role'] ?? 'all';
$skill = $_GET['skill'] ?? 'all';

$params = [];
$params['user_id'] = $user_id;
$params['owner_id'] = $user_id;

/* BASE QUERY */
$limit = 10;
$page = max(1, (int) ($_GET['page'] ?? 1));
$offset = ($page - 1) * $limit;

$sql = "
SELECT jobs.id,
jobs.title,
jobs.description,
jobs.budget,
jobs.deadline,
jobs.category,
jobs.created_at,
users.full_name,
users.role,
job_recommendations.ai_score AS ai_score

FROM jobs
JOIN users ON jobs.created_by = users.id

LEFT JOIN
job_recommendations

ON jobs.id = job_recommendations.job_id AND
job_recommendations.student_id= :user_id
WHERE jobs.status = 'open'
AND jobs.is_deleted = 0
AND jobs.created_by <> :owner_id
";

/* SEARCH FILTER */

if (!empty($search)) {
    $sql .= " AND (jobs.title LIKE :search OR jobs.description LIKE :search)";
    $params['search'] = "%$search%";
}

/* CATEGORY FILTER */

if ($category !== 'all') {
    $sql .= " AND jobs.category = :category";
    $params['category'] = $category;
}

/* POSTED BY FILTER */

if ($role !== 'all') {
    $sql .= " AND users.role = :role";
    $params['role'] = $role;
}

/* Price FILTER */
$price = $_GET['price'] ?? 'all';

if ($price !== 'all') {

    if ($price === '100000+') {

        $sql .= " AND jobs.budget >= :min_price";
        $params['min_price'] = 100000;
    } else {

        list($min, $max) = explode('-', $price);

        $sql .= " AND jobs.budget BETWEEN :min_price AND :max_price";

        $params['min_price'] = (int)$min;
        $params['max_price'] = (int)$max;
    }
}
// if ($skill !== 'all') {
//     $sql .= " AND job_skills.skill_id = :skill";
//     $params['skill'] = $skill;
// }

$sql .= " ORDER BY (job_recommendations.ai_score IS NULL), job_recommendations.ai_score DESC, jobs.created_at DESC LIMIT :limit OFFSET :offset";

/* EXECUTE QUERY */

$stmt = $pdo->prepare($sql);

foreach ($params as $key => $value) {
    $stmt->bindValue(":$key", $value);
}

$stmt->bindValue(":limit", $limit, PDO::PARAM_INT);
$stmt->bindValue(":offset", $offset, PDO::PARAM_INT);

$stmt->execute();
$jobs = $stmt->fetchAll();

/* "Load More" asks for the next page of cards only (same filters and ordering) */
if (isset($_GET['partial'])) {
    include __DIR__ . "/partials/job_cards.php";
    exit();
}



/* FETCH SKILLS FOR FILTER DROPDOWN */

$stmt = $pdo->query("
SELECT id, name
FROM skills
ORDER BY name
");

$skills = $stmt->fetchAll();

$stmt = $pdo->query("
SELECT DISTINCT category
FROM jobs
ORDER BY category
");

$categories = $stmt->fetchAll();


?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../dist/output.css">
    <link rel="stylesheet" href="neww.css">
    <title>Browse Jobs</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">

</head>

<body>

    <?php
    $activePage = "browse_jobs";
    include "../includes/employer_nav.php";
    ?>
    <header class="page-header">
        <div class="header-container">
            <div class="header-content">
                <h1 class="page-title">Browse Available Projects</h1>
                <p class="page-subtitle">Explore real-world projects posted by lecturers, companies, and students.</p>
                <div class="campus-badge">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M22 10v6M2 10l10-5 10 5-10 5z"></path>
                        <path d="M6 12v5c3 3 9 3 12 0v-5"></path>
                    </svg>
                    Campus-only projects
                </div>
            </div>
        </div>
    </header>
    <div>
        <form method="GET" action="browse_jobs.php">

            <main class="main-content">

                <div class="filter-section">

                    <div class="filter-grid">

                        <!-- Search Input -->

                        <div class="search-wrapper">

                            <svg class="search-icon" width="20" height="20" viewBox="0 0 24 24" fill="none"
                                stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">

                                <circle cx="11" cy="11" r="8"></circle>
                                <path d="m21 21-4.3-4.3"></path>

                            </svg>

                            <input
                                type="text"
                                name="search"
                                class="search-input"
                                placeholder="Search by skill, keyword, or project title"
                                value="<?= htmlspecialchars($search) ?>">

                        </div>


                        <!-- Project Type Filter -->

                        <div class="filter-select-wrapper">

                            <select name="category" class="filter-select">

                                <option value="all">All Types</option>

                                <?php foreach ($categories as $cat): ?>

                                    <option value="<?= htmlspecialchars($cat['category']) ?>"
                                        <?= $category == $cat['category'] ? 'selected' : '' ?>>

                                        <?= ucfirst(htmlspecialchars($cat['category'])) ?>

                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <svg class="select-icon" width="16" height="16" viewBox="0 0 24 24"
                                fill="none" stroke="currentColor" stroke-width="2">

                                <polyline points="6 9 12 15 18 9"></polyline>

                            </svg>

                        </div>


                        <!-- Posted By Filter -->

                        <div class="filter-select-wrapper">

                            <select name="role" class="filter-select">

                                <option value="all">Posted By: All</option>

                                <option value="student" <?= $role == 'student' ? 'selected' : '' ?>>Student</option>
                                <option value="lecturer" <?= $role == 'lecturer' ? 'selected' : '' ?>>Lecturer</option>
                                <option value="company" <?= $role == 'company' ? 'selected' : '' ?>>Company</option>

                            </select>

                            <svg class="select-icon" width="16" height="16" viewBox="0 0 24 24"
                                fill="none" stroke="currentColor" stroke-width="2">

                                <polyline points="6 9 12 15 18 9"></polyline>

                            </svg>

                        </div>


                        <!-- Skill Category Filter -->

                        <div class="filter-select-wrapper">

                            <select name="price" class="filter-select" onchange="this.form.submit()">

                                <option value="all">All Budgets</option>

                                <option value="0-5000" <?= $price == '0-5000' ? 'selected' : '' ?>>₦0 - ₦5,000</option>
                                <option value="5000-20000" <?= $price == '5000-20000' ? 'selected' : '' ?>>₦5,000 - ₦20,000</option>
                                <option value="20000-50000" <?= $price == '20000-50000' ? 'selected' : '' ?>>₦20,000 - ₦50,000</option>
                                <option value="50000-100000" <?= $price == '50000-100000' ? 'selected' : '' ?>>₦50,000 - ₦100,000</option>
                                <option value="100000+" <?= $price == '100000+' ? 'selected' : '' ?>>₦100,000+</option>

                            </select>

                            <svg class="select-icon" width="16" height="16" viewBox="0 0 24 24"
                                fill="none" stroke="currentColor" stroke-width="2">

                                <polyline points="6 9 12 15 18 9"></polyline>

                            </svg>

                        </div>
                    </div>

                    <!-- Clear Filters -->

                    <a href="browse_jobs.php" class="clear-filters">

                        <svg width="16" height="16" viewBox="0 0 24 24"
                            fill="none" stroke="currentColor" stroke-width="2">

                            <line x1="18" y1="6" x2="6" y2="18"></line>
                            <line x1="6" y1="6" x2="18" y2="18"></line>

                        </svg>

                        Clear Filters

                    </a>

                </div>

            </main>

        </form>
    </div>
    <!-- Projects Grid -->
    <div class="projects-grid">

        <?php include __DIR__ . "/partials/job_cards.php"; ?>

    </div>
    <div class="pagination">
        <button id="loadMoreBtn" class="btn-load-more">
            Load More Projects
        </button>
    </div>
    </div>
    <script>
        let page = 1;

        document.getElementById("loadMoreBtn").addEventListener("click", function() {

            page++;

            const params = new URLSearchParams(window.location.search);
            params.set("page", page);
            params.set("partial", "1");

            fetch("browse_jobs.php?" + params.toString())
                .then(res => res.text())
                .then(data => {

                    if (!data.trim()) {
                        document.getElementById("loadMoreBtn").textContent = "No more projects";
                        document.getElementById("loadMoreBtn").disabled = true;
                        return;
                    }
                    document.querySelector(".projects-grid")
                        .insertAdjacentHTML("beforeend", data);

                });

        });
    </script>
</body>

</html>
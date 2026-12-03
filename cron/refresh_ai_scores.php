<?php
/**
 * Refresh all cached AI scores (CLI / cron).
 *
 *   php cron/refresh_ai_scores.php
 *
 * - every student's scores for open jobs   -> job_recommendations
 * - every pending application's score      -> applications.ai_score
 *
 * Pages already refresh stale scores on demand; this keeps everything warm
 * (run it nightly and right after `python AI/train_model.py`).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/ai_client.php';

$health = sl_ai_request('GET', '/health', null, 5);
if (!$health || empty($health['model']['loaded'])) {
    fwrite(STDERR, "AI service unavailable or model not loaded - nothing refreshed.\n");
    exit(1);
}

$students = $pdo->query("SELECT id FROM users WHERE role = 'student'")->fetchAll(PDO::FETCH_COLUMN);
$ok = 0;
foreach ($students as $sid) {
    if (sl_ai_refresh_student_recommendations($pdo, (int) $sid)) {
        $ok++;
    }
}

$pending = $pdo->query("SELECT id FROM applications WHERE status = 'pending'")->fetchAll(PDO::FETCH_COLUMN);
$apps = sl_ai_refresh_application_scores($pdo, $pending);

echo "Recommendations refreshed for {$ok}/" . count($students) . " students; {$apps} pending application(s) re-scored.\n";

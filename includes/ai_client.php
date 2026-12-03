<?php
/**
 * PHP <-> Python AI service bridge.
 *
 * The AI service (AI/ai_server.py, FastAPI) owns the trained model and the
 * chatbot. PHP never runs Python directly: it calls the service over HTTP
 * (server-to-server, protected by AI_SERVICE_TOKEN).
 *
 * Scores are cached in:
 *   - job_recommendations.ai_score  (student x open job, for Browse Jobs)
 *   - applications.ai_score         (applicant ranking for employers)
 *
 * If the service is unreachable, nothing is invented: the cached value is
 * kept, or the score is shown as "unavailable".
 */

require_once __DIR__ . '/../config/app.php';

/**
 * Low-level JSON call to the AI service.
 * @return array|null decoded JSON, or null on any failure (logged)
 */
function sl_ai_request(string $method, string $path, ?array $body = null, ?int $timeout = null): ?array
{
    $base  = rtrim((string) env('AI_SERVICE_URL', 'http://127.0.0.1:8000'), '/');
    $token = (string) env('AI_SERVICE_TOKEN', '');
    $timeout = $timeout ?? (int) env('AI_SERVICE_TIMEOUT', 20);

    $ch = curl_init($base . $path);
    $headers = ['Accept: application/json'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT        => max(1, $timeout),
        CURLOPT_CUSTOMREQUEST  => $method,
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        error_log("AI service $method $path failed: $err");
        return null;
    }
    $data = json_decode((string) $raw, true);
    if ($code < 200 || $code >= 300 || !is_array($data)) {
        error_log("AI service $method $path returned HTTP $code: " . substr((string) $raw, 0, 300));
        return null;
    }
    return $data;
}

/**
 * Model features for (student, job) pairs, computed from the live database.
 * Must match the feature definition in AI/features.py.
 *
 * @param array<int, array{0:int,1:int}> $pairs list of [student_id, job_id]
 * @return array<string, array> keyed "studentId:jobId"
 */
function sl_ai_features(PDO $pdo, array $pairs): array
{
    if (!$pairs) {
        return [];
    }
    $studentIds = array_values(array_unique(array_map(fn($p) => (int) $p[0], $pairs)));
    $jobIds     = array_values(array_unique(array_map(fn($p) => (int) $p[1], $pairs)));

    $in = fn(array $ids) => implode(',', array_fill(0, count($ids), '?'));

    // Student skills
    $stmt = $pdo->prepare('SELECT user_id, skill_id FROM student_skills WHERE user_id IN (' . $in($studentIds) . ')');
    $stmt->execute($studentIds);
    $studentSkills = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $studentSkills[(int) $r['user_id']][] = (int) $r['skill_id'];
    }

    // Job skills
    $stmt = $pdo->prepare('SELECT job_id, skill_id FROM job_skills WHERE job_id IN (' . $in($jobIds) . ')');
    $stmt->execute($jobIds);
    $jobSkills = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $jobSkills[(int) $r['job_id']][] = (int) $r['skill_id'];
    }

    // Rating and completed jobs, derived from the source tables (not the
    // denormalised counters on users, which can drift)
    $stmt = $pdo->prepare('
        SELECT u.id,
               (SELECT AVG(r.rating) FROM reviews r WHERE r.reviewee_id = u.id) AS avg_rating,
               (SELECT COUNT(*) FROM reviews r WHERE r.reviewee_id = u.id)      AS review_count,
               (SELECT COUNT(*) FROM applications a
                 WHERE a.student_id = u.id AND a.status = \'completed\')       AS completed_jobs
        FROM users u
        WHERE u.id IN (' . $in($studentIds) . ')');
    $stmt->execute($studentIds);
    $stats = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $stats[(int) $r['id']] = $r;
    }

    $out = [];
    foreach ($pairs as [$sid, $jid]) {
        $sid = (int) $sid;
        $jid = (int) $jid;
        $req     = array_unique($jobSkills[$jid] ?? []);
        $has     = array_unique($studentSkills[$sid] ?? []);
        $matched = count(array_intersect($req, $has));
        $st      = $stats[$sid] ?? ['avg_rating' => null, 'review_count' => 0, 'completed_jobs' => 0];

        $out["$sid:$jid"] = [
            'student_id'      => $sid,
            'job_id'          => $jid,
            'required_skills' => count($req),
            'matched_skills'  => $matched,
            'student_skills'  => count($has),
            'rating'          => $st['avg_rating'] !== null ? (float) $st['avg_rating'] : 0.0,
            'review_count'    => (int) $st['review_count'],
            'completed_jobs'  => (int) $st['completed_jobs'],
        ];
    }
    return $out;
}

/**
 * Ask the AI service to score (student, job) pairs.
 * @return array<string, float>|null  "studentId:jobId" => score 0..100, or null if the service is down
 */
function sl_ai_score_pairs(PDO $pdo, array $pairs): ?array
{
    $features = sl_ai_features($pdo, $pairs);
    if (!$features) {
        return [];
    }
    $resp = sl_ai_request('POST', '/score', ['items' => array_values($features)]);
    if (!$resp || !isset($resp['scores']) || !is_array($resp['scores'])) {
        return null;
    }
    $scores = [];
    foreach ($resp['scores'] as $row) {
        if (isset($row['student_id'], $row['job_id'], $row['score'])) {
            $scores[(int) $row['student_id'] . ':' . (int) $row['job_id']] = round((float) $row['score'], 2);
        }
    }
    return $scores;
}

/**
 * Recompute and store the AI score for the given applications.
 * @param int[] $applicationIds
 * @return int number of applications updated (0 if the service is down)
 */
function sl_ai_refresh_application_scores(PDO $pdo, array $applicationIds): int
{
    $applicationIds = array_values(array_unique(array_map('intval', $applicationIds)));
    if (!$applicationIds) {
        return 0;
    }
    $stmt = $pdo->prepare('SELECT id, student_id, job_id FROM applications WHERE id IN (' .
        implode(',', array_fill(0, count($applicationIds), '?')) . ')');
    $stmt->execute($applicationIds);
    $apps = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $scores = sl_ai_score_pairs($pdo, array_map(fn($a) => [(int) $a['student_id'], (int) $a['job_id']], $apps));
    if ($scores === null) {
        return 0;
    }
    $upd = $pdo->prepare('UPDATE applications SET ai_score = ? WHERE id = ?');
    $n = 0;
    foreach ($apps as $a) {
        $key = $a['student_id'] . ':' . $a['job_id'];
        if (isset($scores[$key])) {
            $upd->execute([$scores[$key], $a['id']]);
            $n++;
        }
    }
    return $n;
}

/**
 * Recompute and store a student's scores for all open jobs
 * (job_recommendations). Called from Browse Jobs when the cache is stale.
 * @return bool false if the AI service could not be reached
 */
function sl_ai_refresh_student_recommendations(PDO $pdo, int $studentId): bool
{
    $stmt = $pdo->prepare("
        SELECT id FROM jobs
        WHERE status = 'open' AND is_deleted = 0 AND created_by <> ?
    ");
    $stmt->execute([$studentId]);
    $jobIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    // Drop cached scores for jobs that are no longer open, or the student's own jobs
    $pdo->prepare("
        DELETE jr FROM job_recommendations jr
        JOIN jobs j ON j.id = jr.job_id
        WHERE jr.student_id = ? AND (j.status <> 'open' OR j.is_deleted = 1 OR j.created_by = jr.student_id)
    ")->execute([$studentId]);

    if (!$jobIds) {
        return true;
    }

    $scores = sl_ai_score_pairs($pdo, array_map(fn($j) => [$studentId, $j], $jobIds));
    if ($scores === null) {
        return false;
    }
    $ins = $pdo->prepare('
        INSERT INTO job_recommendations (student_id, job_id, ai_score)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE ai_score = VALUES(ai_score), updated_at = CURRENT_TIMESTAMP
    ');
    foreach ($jobIds as $jid) {
        $key = "$studentId:$jid";
        if (isset($scores[$key])) {
            $ins->execute([$studentId, $jid, $scores[$key]]);
        }
    }
    return true;
}

/**
 * Is the student's recommendation cache out of date?
 * Stale when: a scorable open job has no cached score, the student's skills
 * or reviews/completions changed after the cache was written, or a job's
 * skills were edited.  (Cheap single query.)
 */
function sl_ai_recommendations_stale(PDO $pdo, int $studentId): bool
{
    $stmt = $pdo->prepare("
        SELECT
          (SELECT COUNT(*) FROM jobs j
             LEFT JOIN job_recommendations jr ON jr.job_id = j.id AND jr.student_id = :s1
            WHERE j.status = 'open' AND j.is_deleted = 0 AND j.created_by <> :s2
              AND jr.id IS NULL)                                                   AS missing,
          (SELECT MIN(jr2.updated_at) FROM job_recommendations jr2
             JOIN jobs j2 ON j2.id = jr2.job_id
            WHERE jr2.student_id = :s3 AND j2.status = 'open' AND j2.is_deleted = 0
              AND j2.created_by <> jr2.student_id) AS oldest,
          (SELECT MAX(created_at) FROM reviews WHERE reviewee_id = :s4)            AS last_review,
          (SELECT setting_value FROM ai_state WHERE setting_key = CONCAT('skills_changed:', :s5)) AS skills_changed,
          (SELECT setting_value FROM ai_state WHERE setting_key = 'model_trained_at') AS model_trained_at
    ");
    $stmt->execute([':s1' => $studentId, ':s2' => $studentId, ':s3' => $studentId, ':s4' => $studentId, ':s5' => $studentId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);

    if ((int) $r['missing'] > 0) {
        return true;
    }
    if (!$r['oldest']) {
        return false; // nothing to score
    }
    $oldest = strtotime($r['oldest']);
    foreach (['last_review', 'skills_changed', 'model_trained_at'] as $k) {
        if (!empty($r[$k]) && strtotime($r[$k]) > $oldest) {
            return true;
        }
    }
    // Older than a day: refresh anyway (completed jobs, job edits)
    return (time() - $oldest) > 86400;
}

/** Record that something affecting a student's scores changed. */
function sl_ai_mark_student_changed(PDO $pdo, int $studentId): void
{
    try {
        $pdo->prepare("
            INSERT INTO ai_state (setting_key, setting_value) VALUES (?, NOW())
            ON DUPLICATE KEY UPDATE setting_value = NOW()
        ")->execute(['skills_changed:' . $studentId]);
    } catch (PDOException $e) {
        error_log('ai_state update failed: ' . $e->getMessage());
    }
}

/** Mark every student's cached scores for a job as stale (job edited). */
function sl_ai_invalidate_job(PDO $pdo, int $jobId): void
{
    $pdo->prepare('DELETE FROM job_recommendations WHERE job_id = ?')->execute([$jobId]);
}

<?php
/**
 * StudentLancer data repair (CLI only).
 *
 *   php database/repair_data.php            # dry run: report only
 *   php database/repair_data.php --apply    # apply the fixes in one transaction
 *
 * Recomputes denormalised values from their source tables:
 *   1. users.rating / total_reviews   <- reviews
 *   2. users.completed_jobs           <- applications.status = 'completed'
 *   3. wallets.held_balance           <- escrows still 'held' (per employer)
 *   4. transactions with an empty type (invalid enum written by old code)
 *
 * Take a backup first (mysqldump). Every change is printed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require_once __DIR__ . '/../config/database.php';

$apply = in_array('--apply', $argv, true);
$changes = 0;

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }

$pdo->beginTransaction();

/* 1 + 2. Ratings and completed jobs */
$rows = $pdo->query("
    SELECT u.id, u.full_name, u.role, u.rating, u.total_reviews, u.completed_jobs,
           COALESCE(ROUND((SELECT AVG(r.rating) FROM reviews r WHERE r.reviewee_id = u.id), 2), 0) AS real_rating,
           (SELECT COUNT(*) FROM reviews r WHERE r.reviewee_id = u.id) AS real_reviews,
           (SELECT COUNT(*) FROM applications a WHERE a.student_id = u.id AND a.status = 'completed') AS real_completed
    FROM users u
")->fetchAll(PDO::FETCH_ASSOC);

$upd = $pdo->prepare("UPDATE users SET rating = ?, total_reviews = ?, completed_jobs = ? WHERE id = ?");
foreach ($rows as $r) {
    $diff = [];
    if (abs((float) $r['rating'] - (float) $r['real_rating']) > 0.001) {
        $diff[] = "rating {$r['rating']} -> {$r['real_rating']}";
    }
    if ((int) $r['total_reviews'] !== (int) $r['real_reviews']) {
        $diff[] = "total_reviews {$r['total_reviews']} -> {$r['real_reviews']}";
    }
    if ((int) $r['completed_jobs'] !== (int) $r['real_completed']) {
        $diff[] = "completed_jobs {$r['completed_jobs']} -> {$r['real_completed']}";
    }
    if ($diff) {
        out("user #{$r['id']} ({$r['role']}): " . implode(', ', $diff));
        $upd->execute([$r['real_rating'], $r['real_reviews'], $r['real_completed'], $r['id']]);
        $changes++;
    }
}

/* 3. Held balances vs escrows */
$rows = $pdo->query("
    SELECT w.id AS wallet_id, w.user_id, w.held_balance,
           COALESCE((SELECT SUM(e.amount) FROM escrows e WHERE e.employer_id = w.user_id AND e.status = 'held'), 0) AS escrow_held
    FROM wallets w
")->fetchAll(PDO::FETCH_ASSOC);

$updWallet = $pdo->prepare("UPDATE wallets SET held_balance = ? WHERE id = ?");
$logTx = $pdo->prepare("
    INSERT INTO transactions (user_id, type, amount, platform_fee, net_amount, reference, status, description)
    VALUES (?, 'refund', 0, 0, 0, NULL, 'success', ?)
");
foreach ($rows as $r) {
    $diff = round((float) $r['held_balance'] - (float) $r['escrow_held'], 2);
    if (abs($diff) >= 0.01) {
        out("wallet of user #{$r['user_id']}: held_balance {$r['held_balance']} -> {$r['escrow_held']} (difference {$diff})");
        $updWallet->execute([$r['escrow_held'], $r['wallet_id']]);
        $logTx->execute([
            $r['user_id'],
            "Ledger correction: held balance adjusted by " . number_format(-$diff, 2) .
            " to match escrows still held (data repair " . date('Y-m-d') . ")"
        ]);
        $changes++;
    }
}

/* 4. Transactions with an empty type: old holdFunds calls wrote a bad enum.
      Their description says what they were. */
$rows = $pdo->query("SELECT id, description FROM transactions WHERE type = '' OR type IS NULL")->fetchAll(PDO::FETCH_ASSOC);
$fixType = $pdo->prepare("UPDATE transactions SET type = ? WHERE id = ?");
foreach ($rows as $r) {
    $type = stripos((string) $r['description'], 'escrow') !== false ? 'escrow_hold' : null;
    if ($type) {
        out("transaction #{$r['id']}: empty type -> {$type} (\"{$r['description']}\")");
        $fixType->execute([$type, $r['id']]);
        $changes++;
    } else {
        out("transaction #{$r['id']}: empty type, cannot infer from \"{$r['description']}\" - left unchanged");
    }
}

/* 4b. Hires whose escrow was fully refunded (old dispute resolver left the
       application 'accepted' on a cancelled job). The current resolver
       marks these 'rejected', so the student no longer sees an active job. */
$rows = $pdo->query("
    SELECT a.id, a.job_id, a.student_id
    FROM applications a
    JOIN jobs j ON j.id = a.job_id
    WHERE a.status IN ('accepted', 'in_progress', 'submitted')
      AND j.status = 'cancelled'
      AND EXISTS (SELECT 1 FROM escrows e WHERE e.job_id = a.job_id AND e.freelancer_id = a.student_id AND e.status = 'refunded')
      AND NOT EXISTS (SELECT 1 FROM escrows e WHERE e.job_id = a.job_id AND e.status IN ('held', 'released'))
")->fetchAll(PDO::FETCH_ASSOC);
$fixApp = $pdo->prepare("UPDATE applications SET status = 'rejected' WHERE id = ?");
foreach ($rows as $r) {
    out("application #{$r['id']} (job #{$r['job_id']}, student #{$r['student_id']}): escrow refunded and job cancelled, status -> rejected");
    $fixApp->execute([$r['id']]);
    $changes++;
}

/* 5. Wallets must be unique per user */
$dups = $pdo->query("SELECT user_id, COUNT(*) c FROM wallets GROUP BY user_id HAVING c > 1")->fetchAll(PDO::FETCH_ASSOC);
foreach ($dups as $d) {
    out("WARNING: user #{$d['user_id']} has {$d['c']} wallets - merge them manually before migration 001");
}

if ($apply) {
    $pdo->commit();
    out("Applied {$changes} change(s).");
} else {
    $pdo->rollBack();
    out("Dry run: {$changes} change(s) would be made. Re-run with --apply to save them.");
}

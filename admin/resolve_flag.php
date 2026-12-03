<?php
require_once __DIR__ . "/middleware.php";
requireAdminRole(['support_admin']);

require_once "../config/database.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit();
}

csrf_verify();

$flag_id = (int)($_POST['flag_id'] ?? 0);

$stmt = $pdo->prepare("
    UPDATE fraud_flags
    SET status = 'resolved'
    WHERE id = ?
");

$stmt->execute([$flag_id]);

header("Location: fraud_flags.php");
exit();

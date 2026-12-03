<?php
/**
 * Create (or reset the password of) an admin from the command line.
 * Needed once on a fresh install, because the web form
 * (admin/create-admin.php) can only be used by a signed-in admin.
 *
 *   php database/create_admin.php admin@studentlancer.net "Full Name" [super_admin|finance_admin|support_admin]
 *
 * The password is read from the terminal (not from the command line, so it
 * does not end up in shell history).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

require_once __DIR__ . '/../config/database.php';

[$script, $email, $name, $role] = array_pad($argv, 4, null);
$role = $role ?: 'super_admin';
$email = strtolower(trim((string) $email));

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || trim((string) $name) === ''
    || !in_array($role, ['super_admin', 'finance_admin', 'support_admin'], true)) {
    fwrite(STDERR, "Usage: php database/create_admin.php <email> \"<full name>\" [super_admin|finance_admin|support_admin]\n");
    exit(1);
}

function read_secret(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $hide = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec') && trim((string) shell_exec('tty 2>/dev/null')) !== '';
    if ($hide) {
        shell_exec('stty -echo');
    }
    $value = rtrim((string) fgets(STDIN), "\r\n");
    if ($hide) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }
    return $value;
}

$password = read_secret('Password (min 10 characters): ');
if (strlen($password) < 10) {
    fwrite(STDERR, "Password too short.\n");
    exit(1);
}
if (read_secret('Repeat password: ') !== $password) {
    fwrite(STDERR, "Passwords do not match.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);

$stmt = $pdo->prepare('SELECT admin_id FROM admins WHERE email = ?');
$stmt->execute([$email]);
$existing = $stmt->fetchColumn();

if ($existing) {
    $pdo->prepare("UPDATE admins SET full_name = ?, password_hash = ?, role = ?, status = 'active' WHERE admin_id = ?")
        ->execute([trim($name), $hash, $role, $existing]);
    echo "Updated admin #$existing ($email, $role).\n";
} else {
    $pdo->prepare("INSERT INTO admins (full_name, email, password_hash, role, status) VALUES (?, ?, ?, ?, 'active')")
        ->execute([trim($name), $email, $hash, $role]);
    echo 'Created admin #' . $pdo->lastInsertId() . " ($email, $role).\n";
}
echo "Sign in at " . app_url('admin/login.php') . "\n";

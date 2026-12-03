<?php
/**
 * Google OAuth callback for students and lecturers.
 * Companies cannot use this flow – they register with e-mail/password.
 */
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/google.php';

function oauth_fail(string $message): void
{
    header('Location: ../errors/error.php?message=' . urlencode($message) . '&return=' . urlencode('auth/login_selector.php'));
    exit();
}

if (isset($_GET['error'])) {
    oauth_fail('Google sign-in was cancelled.');
}

if (!isset($_GET['code'])) {
    oauth_fail('Authorization code not found.');
}

/* Verify OAuth state (CSRF protection) */
$expectedState = $_SESSION['oauth_state'] ?? '';
unset($_SESSION['oauth_state']);
if ($expectedState === '' || !hash_equals($expectedState, (string) ($_GET['state'] ?? ''))) {
    oauth_fail('Your sign-in session expired. Please try again.');
}

$client = sl_google_client();

try {
    $token = $client->fetchAccessTokenWithAuthCode($_GET['code']);
} catch (Throwable $e) {
    error_log('Google token exchange failed: ' . $e->getMessage());
    oauth_fail('Google sign-in failed. Please try again.');
}

if (isset($token['error']) || !isset($token['access_token'])) {
    error_log('Google token error: ' . ($token['error'] ?? 'no access token'));
    oauth_fail('Google sign-in failed. Please try again.');
}

$client->setAccessToken($token);

try {
    $oauth    = new Google_Service_Oauth2($client);
    $userInfo = $oauth->userinfo->get();
} catch (Throwable $e) {
    error_log('Google userinfo failed: ' . $e->getMessage());
    oauth_fail('Could not read your Google profile. Please try again.');
}

$email     = strtolower((string) $userInfo->email);
$name      = (string) ($userInfo->name ?: $email);
$google_id = (string) $userInfo->id;

if (!$userInfo->verifiedEmail) {
    oauth_fail('Your Google e-mail address is not verified.');
}

$role = sl_role_for_email($email);
if ($role === null) {
    oauth_fail('Only ' . sl_university_name() . ' accounts (' . implode(', ', array_keys(sl_domain_roles())) . ') can sign in with Google. Companies should use the company login.');
}

/* Find existing account by Google ID, then by e-mail */
$stmt = $pdo->prepare('SELECT * FROM users WHERE google_id = ? LIMIT 1');
$stmt->execute([$google_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user) {
        if ($user['role'] === 'company') {
            oauth_fail('This e-mail belongs to a company account. Please use the company login.');
        }
        // Link the Google ID to the existing account
        $pdo->prepare('UPDATE users SET google_id = ?, is_email_verified = 1 WHERE id = ?')
            ->execute([$google_id, $user['id']]);
    }
}

if (!$user) {
    $stmt = $pdo->prepare("
        INSERT INTO users (role, full_name, email, google_id, password, is_email_verified, account_status)
        VALUES (?, ?, ?, ?, NULL, 1, 'active')
    ");
    $stmt->execute([$role, $name, $email, $google_id]);
    $user_id = (int) $pdo->lastInsertId();
} else {
    $user_id = (int) $user['id'];
    $role    = $user['role'];
}

/* Make sure the user has exactly one wallet */
$stmt = $pdo->prepare('SELECT id FROM wallets WHERE user_id = ? LIMIT 1');
$stmt->execute([$user_id]);
if (!$stmt->fetch()) {
    $pdo->prepare("INSERT INTO wallets (user_id, balance, held_balance, currency) VALUES (?, 0.00, 0.00, 'NGN')")
        ->execute([$user_id]);
}

/* Start a fresh session for the signed-in user */
session_regenerate_id(true);

$stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$_SESSION['user_id']  = $user_id;
$_SESSION['role']     = $user['role'];
$_SESSION['email']    = $user['email'];
$_SESSION['name']     = $user['full_name'];
$_SESSION['is_admin'] = (int) ($user['is_admin'] ?? 0);

/* Terms & conditions must be accepted first */
if ((int) ($user['terms_accepted'] ?? 0) === 0) {
    header('Location: ../terms/terms.php');
    exit();
}

header('Location: post_login_redirect.php');
exit();

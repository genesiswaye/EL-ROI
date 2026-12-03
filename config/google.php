<?php
/**
 * Google OAuth client factory (students & lecturers only).
 * Credentials come from .env – never hard-code them.
 */
require_once __DIR__ . '/app.php';
require_once APP_ROOT . '/vendor/autoload.php';

/**
 * Institutional e-mail domains and the role each one maps to.
 * Set STUDENT_EMAIL_DOMAINS / LECTURER_EMAIL_DOMAINS in .env (comma-separated)
 * to run StudentLancer for another university.
 */
function sl_domain_roles(): array
{
    $roles = [];
    foreach (['student' => 'STUDENT_EMAIL_DOMAINS', 'lecturer' => 'LECTURER_EMAIL_DOMAINS'] as $role => $key) {
        foreach (explode(',', (string) env($key, SL_DEFAULT_DOMAINS[$role])) as $d) {
            $d = strtolower(trim($d, " \t@"));
            if ($d !== '') {
                $roles[$d] = $role;   // a domain listed in both is treated as lecturer
            }
        }
    }
    return $roles;
}

const SL_DEFAULT_DOMAINS = [
    'student'  => 'stu.cu.edu.ng,cu.edu.ng',
    'lecturer' => 'covenantuniversity.edu.ng',
];

function sl_google_client(): Google_Client
{
    $clientId     = (string) env('GOOGLE_CLIENT_ID', '');
    $clientSecret = (string) env('GOOGLE_CLIENT_SECRET', '');

    if ($clientId === '' || $clientSecret === '') {
        error_log('Google OAuth is not configured: set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in .env');
        http_response_code(500);
        exit('Google sign-in is not configured on this server.');
    }

    $client = new Google_Client();
    $client->setClientId($clientId);
    $client->setClientSecret($clientSecret);
    $client->setRedirectUri(
        (string) env('GOOGLE_REDIRECT_URI', app_url('auth/google_callback.php'))
    );
    $client->addScope('openid');
    $client->addScope('email');
    $client->addScope('profile');
    $client->setAccessType('online');
    $client->setPrompt('select_account');

    return $client;
}

/** Returns 'student' / 'lecturer' for an allowed institutional e-mail, otherwise null. */
function sl_role_for_email(string $email): ?string
{
    $domain = strtolower(substr((string) strrchr($email, '@'), 1));
    return sl_domain_roles()[$domain] ?? null;
}

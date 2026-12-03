<?php
/**
 * Google OAuth client factory (students & lecturers only).
 * Credentials come from .env – never hard-code them.
 */
require_once __DIR__ . '/app.php';
require_once APP_ROOT . '/vendor/autoload.php';

/** Institutional e-mail domains and the role each one maps to. */
const SL_GOOGLE_DOMAIN_ROLES = [
    'stu.cu.edu.ng'             => 'student',
    'cu.edu.ng'                 => 'student',
    'covenantuniversity.edu.ng' => 'lecturer',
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
    return SL_GOOGLE_DOMAIN_ROLES[$domain] ?? null;
}

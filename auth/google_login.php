<?php
session_start();
require_once __DIR__ . '/../config/google.php';

$client = sl_google_client();

// CSRF protection for the OAuth round-trip
$_SESSION['oauth_state'] = bin2hex(random_bytes(16));
$client->setState($_SESSION['oauth_state']);

header('Location: ' . $client->createAuthUrl());
exit();

<?php
require_once __DIR__ . '/env.php';

define('MAIL_HOST', (string) env('MAIL_HOST', 'smtp.gmail.com'));
define('MAIL_USER', (string) env('MAIL_USER', ''));
define('MAIL_PASS', (string) env('MAIL_PASS', ''));
define('MAIL_PORT', (int) env('MAIL_PORT', 587));
define('MAIL_FROM_NAME', (string) env('MAIL_FROM_NAME', 'StudentLancer'));

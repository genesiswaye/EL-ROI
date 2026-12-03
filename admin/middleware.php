<?php
/**
 * Admin gate – include at the very top of every admin page
 * (everything in admin/ except login.php and logout.php).
 * Admins sign in through admin/login.php (table `admins`).
 */
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['admin_id']) || empty($_SESSION['admin_role'])) {
    header("Location: login.php");
    exit();
}

if (!function_exists('requireAdminRole')) {
    /** Restrict a page to specific admin roles (super_admin always allowed). */
    function requireAdminRole(array $roles): void
    {
        $role = $_SESSION['admin_role'] ?? '';
        if ($role !== 'super_admin' && !in_array($role, $roles, true)) {
            http_response_code(403);
            exit('You do not have permission to perform this action.');
        }
    }
}

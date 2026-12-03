<?php
/**
 * Role-based access for user pages.
 *
 *   require_once "../includes/authorize.php";
 *   requireRole(['student']);                // students only
 *   requireRole(['student', 'lecturer', 'company']);
 */
if (!function_exists('requireRole')) {
    function requireRole(array $roles): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        if (!isset($_SESSION['user_id'])) {
            header("Location: ../auth/login_selector.php");
            exit();
        }

        if (!in_array($_SESSION['role'] ?? '', $roles, true)) {
            header(
                "Location: ../errors/error.php?message=" .
                urlencode("You do not have access to this page") .
                "&return=" . urlencode("dashboard/overview.php")
            );
            exit();
        }
    }
}

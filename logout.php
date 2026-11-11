<?php
/**
 * Logout Controller
 * Safely clears session state, purges persistent tokens, and redirects to login page.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/settings_helper.php';

// Record logout action in activity log
$username = $_SESSION['user_username'] ?? 'User';
if (isset($_SESSION['user_id'])) {
    logActivity("Logout", "User '{$username}' logged out securely.", $username);
}

// Invalidate persistent remember-me token if present
if (!empty($_COOKIE['remember_selector'])) {
    deleteRememberToken($_COOKIE['remember_selector']);
    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    setcookie('remember_selector', '', time() - 3600, '/', '', $isSecure, true);
    setcookie('remember_validator', '', time() - 3600, '/', '', $isSecure, true);
}

// Clear all session variables
$_SESSION = [];

// Delete session cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// Destroy session
session_destroy();

// Send anti-cache headers to prevent browser back-button caching
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

// Redirect to login page with logged_out flash message
header("Location: login.php?msg=logged_out");
exit;

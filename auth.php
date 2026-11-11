<?php
/**
 * Authentication Barrier & Access Control Engine
 * Abbas Wholesale / Irshad Super Store
 */

// 1. Secure Session Cookie Initialization
if (session_status() === PHP_SESSION_NONE) {
    $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}

// 2. Prevent browser back-button caching of protected pages
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

require_once __DIR__ . '/settings_helper.php';

// 3. Inactivity Session Timeout Enforcement
if (isset($_SESSION['user_id'])) {
    $timeout_minutes = (int)getSetting('session_timeout_minutes', 60);
    $timeout_seconds = max(300, $timeout_minutes * 60); // Minimum 5 minutes safety floor

    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout_seconds)) {
        $expired_user = $_SESSION['user_username'] ?? 'User';
        logActivity("Session Timeout", "User '{$expired_user}' session expired after {$timeout_minutes} minutes of inactivity.", $expired_user);

        // Clear remember token if any
        if (!empty($_COOKIE['remember_selector'])) {
            deleteRememberToken($_COOKIE['remember_selector']);
            setcookie('remember_selector', '', time() - 3600, '/');
            setcookie('remember_validator', '', time() - 3600, '/');
        }

        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]);
        }
        session_destroy();
        header("Location: login.php?msg=timeout");
        exit;
    }
    // Update last activity timestamp
    $_SESSION['last_activity'] = time();
}

// 4. Remember-Me Persistent Cookie Auto-Login Fallback
if (!isset($_SESSION['user_id'])) {
    if (!empty($_COOKIE['remember_selector']) && !empty($_COOKIE['remember_validator'])) {
        $tokenRow = validateRememberToken($_COOKIE['remember_selector'], $_COOKIE['remember_validator']);
        if ($tokenRow) {
            // Valid token: Authenticate user session
            session_regenerate_id(true);
            $_SESSION['user_id']       = $tokenRow['u_id'];
            $_SESSION['user_username'] = $tokenRow['username'];
            $_SESSION['user_fullname'] = $tokenRow['full_name'];
            $_SESSION['user_role']     = $tokenRow['role'];
            $_SESSION['last_activity'] = time();

            // Rotate token for protection against theft
            deleteRememberToken($_COOKIE['remember_selector']);
            $newToken = createRememberToken($tokenRow['u_id']);
            if ($newToken) {
                $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
                setcookie('remember_selector', $newToken['selector'], $newToken['expires'], '/', '', $isSecure, true);
                setcookie('remember_validator', $newToken['validator'], $newToken['expires'], '/', '', $isSecure, true);
            }

            logActivity("Remember Me Login", "User '{$tokenRow['username']}' automatically authenticated via persistent token.", $tokenRow['username']);
        } else {
            // Invalid or expired token: purge cookies
            setcookie('remember_selector', '', time() - 3600, '/');
            setcookie('remember_validator', '', time() - 3600, '/');
        }
    }
}

// 5. Unauthenticated Barrier: Redirect to login.php or return JSON 401 for API endpoints
if (!isset($_SESSION['user_id'])) {
    $currentFile = basename($_SERVER['PHP_SELF'] ?? '');
    if ($currentFile !== 'login.php') {
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') 
                  || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
                  || in_array($currentFile, ['process_sale.php', 'process_payment.php', 'process_return.php', 'get_daily_sales_details.php', 'search_products.php']);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(401);
            echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Session expired or unauthenticated. Please log in.']);
            exit;
        }
        header("Location: login.php");
        exit;
    }
}

// ==========================================
// 6. ROLE & AUTHORIZATION HELPER FUNCTIONS
// ==========================================

/**
 * Returns current authenticated user record from session.
 */
function getCurrentUser() {
    if (!isset($_SESSION['user_id'])) return null;
    return [
        'id'        => (int)($_SESSION['user_id'] ?? 0),
        'username'  => $_SESSION['user_username'] ?? '',
        'full_name' => $_SESSION['user_fullname'] ?? 'Administrator',
        'role'      => $_SESSION['user_role'] ?? 'admin'
    ];
}

/**
 * Checks if current user has any of the specified roles.
 */
function hasRole($roles) {
    if (!isset($_SESSION['user_role'])) return false;
    if (is_string($roles)) $roles = [$roles];
    return in_array(strtolower($_SESSION['user_role']), array_map('strtolower', $roles));
}

/**
 * Checks if current user is an Administrator.
 */
function isAdmin() {
    return hasRole('admin');
}

/**
 * Enforces role restriction. If user lacks required role, redirects to dashboard with notice.
 */
function requireRole($roles) {
    if (!hasRole($roles)) {
        $user = $_SESSION['user_username'] ?? 'User';
        logActivity("Unauthorized Access", "User '{$user}' attempted unauthorized access to: " . ($_SERVER['REQUEST_URI'] ?? ''), $user);
        header("Location: dashboard.php?err=" . urlencode("Access Denied: You do not have permission to access that section."));
        exit;
    }
}

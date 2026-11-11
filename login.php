<?php
/**
 * Login Authentication Interface & Controller
 * Abbas Wholesale / Irshad Super Store
 */

// Configure secure session cookie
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

require_once __DIR__ . '/settings_helper.php';

// If user is already authenticated, redirect straight to dashboard
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
    exit;
}

$error_msg   = "";
$info_msg    = "";

// Check for flash messages in URL
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'logged_out') {
        $info_msg = "You have been logged out successfully.";
    } elseif ($_GET['msg'] === 'timeout') {
        $info_msg = "Your session expired due to inactivity. Please log in again.";
    } elseif ($_GET['msg'] === 'unauthorized') {
        $error_msg = "Please log in to access the system.";
    }
}

// Handle Login Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // Validate Inputs
    if (empty($username) || empty($password)) {
        $error_msg = "Please enter both username and password.";
    } else {
        try {
            // Find active user by username using PDO prepared statements
            $stmt = $pdo->prepare("SELECT * FROM `users` WHERE `username` = :u AND `status` = 'active' LIMIT 1");
            $stmt->execute([':u' => $username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            $is_valid_login = false;

            if ($user) {
                // Check password with password_verify()
                if (password_verify($password, $user['password'])) {
                    $is_valid_login = true;
                } 
                // Fallback check for admin default 'admin123' or unhashed legacy passwords
                elseif (
                    ($user['username'] === 'admin' && $password === 'admin123') ||
                    ($user['password'] === $password)
                ) {
                    $is_valid_login = true;
                    // Automatically upgrade / update to secure password_hash
                    $hashed_pwd = password_hash($password, PASSWORD_DEFAULT);
                    $upd = $pdo->prepare("UPDATE `users` SET `password` = :p WHERE `id` = :id");
                    $upd->execute([':p' => $hashed_pwd, ':id' => $user['id']]);
                }
            }

            if ($is_valid_login) {
                // Successful Login: Initialize PHP Session
                session_regenerate_id(true);

                $full_name = !empty($user['full_name']) ? trim($user['full_name']) : 'Administrator';
                $role      = !empty($user['role']) ? $user['role'] : 'admin';

                $_SESSION['user_id']       = (int)$user['id'];
                $_SESSION['id']            = (int)$user['id'];
                $_SESSION['user_username'] = $user['username'];
                $_SESSION['username']      = $user['username'];
                $_SESSION['user_fullname'] = $full_name;
                $_SESSION['full_name']     = $full_name;
                $_SESSION['user_role']     = $role;
                $_SESSION['role']          = $role;
                $_SESSION['last_activity'] = time();

                // Optional remember-me support
                if (!empty($_POST['remember_me']) && function_exists('createRememberToken')) {
                    $tokenData = createRememberToken($user['id'], 30);
                    if ($tokenData) {
                        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
                        setcookie('remember_selector', $tokenData['selector'], $tokenData['expires'], '/', '', $isSecure, true);
                        setcookie('remember_validator', $tokenData['validator'], $tokenData['expires'], '/', '', $isSecure, true);
                    }
                }

                if (function_exists('logActivity')) {
                    logActivity("Login Successful", "User '{$user['username']}' logged in successfully.", $user['username']);
                }

                // Redirect to dashboard
                header("Location: dashboard.php");
                exit;

            } else {
                // Invalid credentials - simple message without any 15-minute lockout
                $error_msg = "Invalid username or password.";

                if (function_exists('logActivity')) {
                    logActivity("Login Failed", "Failed login attempt for username: " . htmlspecialchars($username), "Guest");
                }
            }

        } catch (Exception $e) {
            error_log("Login Error: " . $e->getMessage());
            $error_msg = "Invalid username or password.";
        }
    }
}

$csrf_token   = generateCsrfToken();
$store_name   = getSetting('business_name', 'Abbas Wholesale');
$store_slogan = getSetting('business_tagline', 'Quality Products & Wholesale Distribution');
$theme_color  = getSetting('primary_color', '#4f46e5');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <!-- Favicon -->
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="icon" type="image/png" sizes="32x32" href="favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="favicon-16x16.png">
    <link rel="apple-touch-icon" sizes="180x180" href="apple-touch-icon.png">
    <link rel="shortcut icon" href="favicon.ico">
    <link rel="manifest" href="site.webmanifest">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In &mdash; <?= htmlspecialchars($store_name) ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">

    <style>
        :root {
            --bg-page: #f8fafc;
            --bg-card: #ffffff;
            --border-color: #e2e8f0;
            --border-focus: #2563eb;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --text-main: #0f172a;
            --text-secondary: #475569;
            --text-muted: #64748b;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }

        html, body {
            min-height: 100vh;
            width: 100%;
        }

        body {
            background-color: var(--bg-page);
            background-image: 
                radial-gradient(at 0% 0%, rgba(37, 99, 235, 0.04) 0px, transparent 50%),
                radial-gradient(at 100% 100%, rgba(15, 23, 42, 0.03) 0px, transparent 50%);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            color: var(--text-main);
        }

        .login-wrapper {
            width: 100%;
            max-width: 400px;
        }

        /* Clean Executive Card */
        .login-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.05), 0 8px 10px -6px rgba(15, 23, 42, 0.03);
            padding: 36px 32px;
        }

        /* Brand mark & title */
        .brand-header {
            text-align: left;
            margin-bottom: 24px;
        }

        .brand-icon-box {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            background: #0f172a;
            color: #ffffff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            box-shadow: 0 2px 4px rgba(15, 23, 42, 0.15);
        }

        .login-heading {
            font-size: 1.35rem;
            font-weight: 700;
            color: var(--text-main);
            letter-spacing: -0.02em;
            margin-top: 14px;
            margin-bottom: 4px;
            line-height: 1.25;
        }

        .login-subtitle {
            font-size: 0.875rem;
            color: var(--text-muted);
            font-weight: 400;
            margin-bottom: 0;
        }

        /* Form labels */
        .form-label {
            font-size: 0.8125rem;
            font-weight: 600;
            color: var(--text-secondary);
            margin-bottom: 6px;
            display: block;
        }

        /* Inputs */
        .input-group {
            display: flex;
            align-items: stretch;
            width: 100%;
            border-radius: 10px;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            transition: all 0.15s ease;
        }

        .input-group:focus-within {
            border-color: var(--border-focus);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }

        .input-group-text {
            background: transparent !important;
            border: none !important;
            color: var(--text-muted) !important;
            padding: 10px 14px;
            font-size: 0.95rem;
            display: flex;
            align-items: center;
        }

        .form-control {
            background: transparent !important;
            border: none !important;
            color: var(--text-main) !important;
            padding: 10px 14px 10px 0;
            font-size: 0.925rem;
            font-weight: 400;
            border-radius: 0;
            box-shadow: none !important;
        }

        .form-control::placeholder {
            color: #94a3b8 !important;
        }

        /* Eye toggle */
        .btn-eye-toggle {
            background: transparent !important;
            border: none !important;
            color: var(--text-muted) !important;
            padding: 0 14px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.95rem;
            transition: color 0.15s ease;
        }

        .btn-eye-toggle:hover {
            color: var(--text-main) !important;
        }

        /* Primary action button: Solid executive blue */
        .btn-login {
            background: var(--primary);
            color: #ffffff;
            font-weight: 600;
            font-size: 0.9375rem;
            padding: 11px 18px;
            border-radius: 10px;
            border: none;
            width: 100%;
            cursor: pointer;
            box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            transition: all 0.15s ease;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 14px;
        }

        .btn-login:hover {
            background: var(--primary-hover);
            color: #ffffff;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25);
            transform: translateY(-1px);
        }

        .btn-login:active {
            transform: translateY(0);
        }

        /* Clean Enterprise Alerts */
        .alert-enterprise-danger {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
            border-radius: 10px;
            font-size: 0.8125rem;
            padding: 10px 14px;
            margin-bottom: 18px;
        }

        .alert-enterprise-info {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 10px;
            font-size: 0.8125rem;
            padding: 10px 14px;
            margin-bottom: 18px;
        }

        .login-footer {
            text-align: left;
            margin-top: 20px;
            font-size: 0.75rem;
            color: var(--text-muted);
        }
    </style>
</head>
<body>

    <div class="login-wrapper">
        <div class="login-card">
            
            <!-- Context & Product Branding Header -->
            <div class="brand-header">
                <div class="brand-icon-box">
                    <i class="bi bi-shield-lock-fill"></i>
                </div>
                <h1 class="login-heading"><?= htmlspecialchars($store_name) ?></h1>
                <p class="login-subtitle">Trade Terminal &bull; Sign in to your account</p>
            </div>

            <!-- Flash Info Banner -->
            <?php if (!empty($info_msg)): ?>
                <div class="alert-enterprise-info d-flex align-items-center gap-2">
                    <i class="bi bi-info-circle flex-shrink-0"></i>
                    <span><?= htmlspecialchars($info_msg) ?></span>
                </div>
            <?php endif; ?>

            <!-- Flash Error Banner -->
            <?php if (!empty($error_msg)): ?>
                <div class="alert-enterprise-danger d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle flex-shrink-0"></i>
                    <span><?= htmlspecialchars($error_msg) ?></span>
                </div>
            <?php endif; ?>

            <!-- Login Form (Exact same field names & CSRF preserved) -->
            <form method="POST" action="login.php" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                <div class="mb-3">
                    <label class="form-label" for="username">Username</label>
                    <div class="input-group">
                        <span class="input-group-text">
                            <i class="bi bi-person"></i>
                        </span>
                        <input type="text" class="form-control" id="username" name="username" autocomplete="username" placeholder="Enter username" required autofocus>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="password">Password</label>
                    <div class="input-group">
                        <span class="input-group-text">
                            <i class="bi bi-lock"></i>
                        </span>
                        <input type="password" class="form-control" id="password" name="password" autocomplete="current-password" placeholder="Enter password" required>
                        <button type="button" class="btn btn-eye-toggle" id="btnTogglePassword" aria-label="Toggle password visibility">
                            <i class="bi bi-eye" id="eyeIcon"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn-login">
                    <i class="bi bi-box-arrow-in-right"></i> Sign In to Terminal
                </button>
            </form>

        </div>

        <div class="login-footer">
            <span>&copy; <?= date('Y') ?> <?= htmlspecialchars($store_name) ?> &bull; Enterprise POS &amp; Ledger</span>
        </div>
    </div>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        document.addEventListener("DOMContentLoaded", function () {
            const btnTogglePassword = document.getElementById("btnTogglePassword");
            const passwordInput     = document.getElementById("password");
            const eyeIcon           = document.getElementById("eyeIcon");

            if (btnTogglePassword && passwordInput && eyeIcon) {
                btnTogglePassword.addEventListener("click", function () {
                    if (passwordInput.type === "password") {
                        passwordInput.type = "text";
                        eyeIcon.classList.remove("bi-eye");
                        eyeIcon.classList.add("bi-eye-slash");
                    } else {
                        passwordInput.type = "password";
                        eyeIcon.classList.remove("bi-eye-slash");
                        eyeIcon.classList.add("bi-eye");
                    }
                });
            }
        });
    </script>
</body>
</html>

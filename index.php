<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Route authenticated users to dashboard, and guest visitors to login
if (isset($_SESSION['user_id'])) {
    header("Location: dashboard.php");
} else {
    header("Location: login.php");
}
exit;

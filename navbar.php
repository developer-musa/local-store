<?php
/**
 * Global Navigation Bar Component
 * Abbas Wholesale / Irshad Super Store
 * Displays navigation links, user profile details, role badge, and secure logout.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('getSetting')) {
    if (file_exists(__DIR__ . '/settings_helper.php')) {
        require_once __DIR__ . '/settings_helper.php';
    }
}

$current_page = basename($_SERVER['PHP_SELF'] ?? '');
$brand_title  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';

// User session details
$is_logged_in = isset($_SESSION['user_id']);
$user_name    = $_SESSION['user_fullname'] ?? $_SESSION['user_username'] ?? 'Administrator';
$user_uname   = $_SESSION['user_username'] ?? 'admin';
$user_role    = ucfirst($_SESSION['user_role'] ?? 'Admin');
$is_admin     = strtolower($_SESSION['user_role'] ?? 'admin') === 'admin';
?>
<!-- Top Navigation Bar -->
<header class="navbar">
    <div class="nav-container" style="max-width: 1400px;">
        <a href="dashboard.php" class="brand-logo">
            <div class="logo-icon">IS</div>
            <h1><?= htmlspecialchars($brand_title) ?></h1>
        </a>
        <nav class="nav-links" style="flex-wrap: wrap;">
            <a href="dashboard.php" class="nav-link <?= $current_page === 'dashboard.php' ? 'active' : '' ?>">Dashboard</a>
            <a href="current_sale.php" class="nav-link <?= $current_page === 'current_sale.php' ? 'active' : '' ?>">Current Sale</a>
            <a href="products.php" class="nav-link <?= $current_page === 'products.php' ? 'active' : '' ?>">Products</a>
            <a href="today_sales.php" class="nav-link <?= $current_page === 'today_sales.php' ? 'active' : '' ?>">Today Sales</a>
            <a href="weekly_sales.php" class="nav-link <?= $current_page === 'weekly_sales.php' ? 'active' : '' ?>">Weekly Sales</a>
            <a href="monthly_sales.php" class="nav-link <?= $current_page === 'monthly_sales.php' ? 'active' : '' ?>"><i class="bi bi-calendar-month"></i> Monthly Sale Record</a>   
            <a href="edit_bill.php" class="nav-link <?= $current_page === 'edit_bill.php' ? 'active' : '' ?>"><i class="bi bi-receipt-cutoff"></i> Edit Bill</a>
            <a href="customer_credits.php" class="nav-link <?= in_array($current_page, ['customer_credits.php', 'customer_khata.php']) ? 'active' : '' ?>">Customer Khata</a>
            <a href="customer_sale_return.php" class="nav-link <?= in_array($current_page, ['customer_sale_return.php', 'print_customer_return.php']) ? 'active' : '' ?>"><i class="bi bi-arrow-return-left"></i> Customer Return</a>
            <a href="temporary_bills.php" class="nav-link <?= in_array($current_page, ['temporary_bills.php', 'print_temporary_bill.php']) ? 'active' : '' ?>"><i class="bi bi-file-earmark-text"></i> Temporary Bill</a>
            <a href="wholesale_khata.php" class="nav-link <?= in_array($current_page, ['wholesale_khata.php', 'supplier_khata.php', 'add_supplier_purchase.php', 'supplier_return.php', 'print_supplier_return.php']) ? 'active' : '' ?>"><i class="bi bi-truck"></i> Wholesale Khata</a>
            <a href="zakat.php" class="nav-link <?= $current_page === 'zakat.php' ? 'active' : '' ?>"><i class="bi bi-moon-stars"></i> Zakat (زکوٰۃ)</a>
            
            <?php if ($is_admin): ?>
                <a href="settings.php" class="nav-link <?= $current_page === 'settings.php' ? 'active' : '' ?>"><i class="bi bi-gear"></i> Settings</a>
            <?php endif; ?>

          <!--  <a href="add_product.php" class="btn-primary <?= $current_page === 'add_product.php' ? 'active' : '' ?>">+ Add Product</a>  -->

            <?php if ($is_logged_in): ?>
                <!-- User Profile Badge -->
            <!--    <div class="d-none d-md-flex align-items-center gap-2 px-2 py-1 bg-light rounded-pill border" title="Logged in as <?= htmlspecialchars($user_name) ?> (<?= htmlspecialchars($user_uname) ?>)" style="margin-left: 6px;">
                    <i class="bi bi-person-circle text-primary" style="font-size: 1.15rem;"></i>
                    <div style="line-height: 1.15;">
                        <span class="fw-bold text-dark d-block" style="font-size: 0.8rem; max-width: 120px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                            <?= htmlspecialchars($user_name) ?>
                        </span>
                        <span class="badge bg-primary-subtle text-primary p-0 px-1 rounded" style="font-size: 0.65rem;">
                            <?= htmlspecialchars($user_role) ?>
                        </span>
                    </div>
                </div>
            -->

                <!-- Logout Button -->
                <a href="logout.php" class="nav-link text-danger d-inline-flex align-items-center gap-1 fw-bold" title="Logout from system" style="margin-left: 2px;">
                    <i class="bi bi-box-arrow-right"></i> Logout
                </a>
            <?php endif; ?>
        </nav>
    </div>
</header>

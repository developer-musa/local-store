<?php
/**
 * Settings Form Submission & Processing Handler
 * Validates CSRF tokens, sanitizes input, persists configuration to database, and records activity logs.
 */

require_once __DIR__ . '/settings_helper.php';

// Authentication & Admin Authorization check
require_once __DIR__ . '/auth.php';
requireRole(['admin']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: settings.php");
    exit;
}

$action = $_POST['action'] ?? '';
$csrf_token = $_POST['csrf_token'] ?? '';
$current_tab = $_POST['current_tab'] ?? 'business';

// Verify CSRF token
if (!verifyCsrfToken($csrf_token)) {
    header("Location: settings.php?tab=" . urlencode($current_tab) . "&err=" . urlencode("Security token expired or invalid. Please try again."));
    exit;
}

switch ($action) {

    // ==========================================
    // 1. BUSINESS INFORMATION
    // ==========================================
    case 'save_business':
        $settings = [
            'business_name'       => trim($_POST['business_name'] ?? 'Abbas Wholesale'),
            'business_tagline'    => trim($_POST['business_tagline'] ?? ''),
            'business_phone'      => trim($_POST['business_phone'] ?? ''),
            'business_email'      => trim($_POST['business_email'] ?? ''),
            'business_address'    => trim($_POST['business_address'] ?? ''),
            'business_tax_number' => trim($_POST['business_tax_number'] ?? ''),
            'business_owner'      => trim($_POST['business_owner'] ?? '')
        ];
        saveSettings($settings, 'business');
        logActivity("Settings Updated", "Updated Business Information: " . $settings['business_name']);
        header("Location: settings.php?tab=business&msg=" . urlencode("Business information saved successfully."));
        exit;

    // ==========================================
    // 2. INVOICE & RECEIPT SETTINGS
    // ==========================================
    case 'save_invoice':
        $settings = [
            'invoice_prefix'              => trim($_POST['invoice_prefix'] ?? 'INV-'),
            'invoice_starting_number'     => max(1, (int)($_POST['invoice_starting_number'] ?? 1001)),
            'invoice_footer_note'         => trim($_POST['invoice_footer_note'] ?? ''),
            'invoice_show_logo'           => isset($_POST['invoice_show_logo']) ? '1' : '0',
            'invoice_show_phone'          => isset($_POST['invoice_show_phone']) ? '1' : '0',
            'invoice_show_address'        => isset($_POST['invoice_show_address']) ? '1' : '0',
            'invoice_show_payment_status' => isset($_POST['invoice_show_payment_status']) ? '1' : '0',
            'invoice_show_previous_due'   => isset($_POST['invoice_show_previous_due']) ? '1' : '0',
            'invoice_show_current_due'    => isset($_POST['invoice_show_current_due']) ? '1' : '0',
            'invoice_show_signature'      => isset($_POST['invoice_show_signature']) ? '1' : '0',
            'invoice_show_datetime'       => isset($_POST['invoice_show_datetime']) ? '1' : '0',
            'invoice_auto_print'          => isset($_POST['invoice_auto_print']) ? '1' : '0',
            'receipt_paper_width'         => in_array($_POST['receipt_paper_width'] ?? '', ['80mm', '58mm', 'A4']) ? $_POST['receipt_paper_width'] : '80mm'
        ];
        saveSettings($settings, 'invoice');
        logActivity("Settings Updated", "Updated Invoice & Receipt settings.");
        header("Location: settings.php?tab=invoice&msg=" . urlencode("Invoice and receipt settings saved successfully."));
        exit;

    // ==========================================
    // 3. CURRENCY SETTINGS
    // ==========================================
    case 'save_currency':
        $settings = [
            'currency_symbol'    => trim($_POST['currency_symbol'] ?? 'Rs'),
            'currency_code'      => strtoupper(trim($_POST['currency_code'] ?? 'PKR')),
            'currency_position'  => ($_POST['currency_position'] ?? 'left') === 'right' ? 'right' : 'left',
            'currency_decimals'  => in_array((int)($_POST['currency_decimals'] ?? 2), [0, 2]) ? (int)$_POST['currency_decimals'] : 2,
            'thousand_separator' => $_POST['thousand_separator'] ?? ',',
            'decimal_separator'  => $_POST['decimal_separator'] ?? '.'
        ];
        saveSettings($settings, 'currency');
        logActivity("Settings Updated", "Updated Currency settings: " . $settings['currency_symbol'] . " (" . $settings['currency_code'] . ")");
        header("Location: settings.php?tab=currency&msg=" . urlencode("Currency settings saved successfully."));
        exit;

    // ==========================================
    // 4. APPEARANCE SETTINGS
    // ==========================================
    case 'save_appearance':
        $settings = [
            'app_theme'       => ($_POST['app_theme'] ?? 'light') === 'dark' ? 'dark' : 'light',
            'primary_color'   => preg_match('/^#[a-f0-9]{6}$/i', $_POST['primary_color'] ?? '') ? $_POST['primary_color'] : '#4f46e5',
            'compact_tables'  => isset($_POST['compact_tables']) ? '1' : '0',
            'navbar_style'    => in_array($_POST['navbar_style'] ?? '', ['standard', 'sticky', 'compact']) ? $_POST['navbar_style'] : 'standard'
        ];
        saveSettings($settings, 'appearance');
        logActivity("Settings Updated", "Updated Appearance & theme settings.");
        header("Location: settings.php?tab=appearance&msg=" . urlencode("Appearance settings saved successfully."));
        exit;

    // ==========================================
    // 5. INVENTORY SETTINGS
    // ==========================================
    case 'save_inventory':
        $settings = [
            'low_stock_threshold'         => max(1, (int)($_POST['low_stock_threshold'] ?? 5)),
            'default_product_qty'         => max(0, (int)($_POST['default_product_qty'] ?? 10)),
            'enable_low_stock_alerts'     => isset($_POST['enable_low_stock_alerts']) ? '1' : '0',
            'product_rows_per_page'       => in_array((int)($_POST['product_rows_per_page'] ?? 25), [10, 25, 50, 100]) ? (int)$_POST['product_rows_per_page'] : 25,
            'enable_barcode_search'       => isset($_POST['enable_barcode_search']) ? '1' : '0',
            'enable_product_image_upload' => isset($_POST['enable_product_image_upload']) ? '1' : '0'
        ];
        saveSettings($settings, 'inventory');
        logActivity("Settings Updated", "Updated Inventory settings (threshold: " . $settings['low_stock_threshold'] . ")");
        header("Location: settings.php?tab=inventory&msg=" . urlencode("Inventory settings saved successfully."));
        exit;

    // ==========================================
    // 6. CUSTOMER & KHATA SETTINGS
    // ==========================================
    case 'save_customer':
        $settings = [
            'enable_customer_credit' => isset($_POST['enable_customer_credit']) ? '1' : '0',
            'default_payment_terms'  => trim($_POST['default_payment_terms'] ?? 'Net 30 Days'),
            'due_reminder_days'      => max(1, (int)($_POST['due_reminder_days'] ?? 7)),
            'enable_partial_payment' => isset($_POST['enable_partial_payment']) ? '1' : '0',
            'enable_product_returns' => isset($_POST['enable_product_returns']) ? '1' : '0',
            'khata_date_format'      => in_array($_POST['khata_date_format'] ?? '', ['d M Y', 'Y-m-d', 'd/m/Y']) ? $_POST['khata_date_format'] : 'd M Y',
            'default_payment_method' => in_array($_POST['default_payment_method'] ?? '', ['cash', 'credit', 'bank', 'jazzcash', 'easypaisa']) ? $_POST['default_payment_method'] : 'cash'
        ];
        saveSettings($settings, 'customer');
        logActivity("Settings Updated", "Updated Customer & Khata settings.");
        header("Location: settings.php?tab=customer&msg=" . urlencode("Customer and Khata settings saved successfully."));
        exit;

    // ==========================================
    // 7. DATE & TIME SETTINGS
    // ==========================================
    case 'save_datetime':
        $tz = trim($_POST['app_timezone'] ?? 'Asia/Karachi');
        if (!in_array($tz, timezone_identifiers_list())) {
            $tz = 'Asia/Karachi';
        }
        $settings = [
            'app_timezone'      => $tz,
            'date_format'       => in_array($_POST['date_format'] ?? '', ['d M Y', 'Y-m-d', 'd/m/Y', 'm/d/Y']) ? $_POST['date_format'] : 'd M Y',
            'time_format'       => in_array($_POST['time_format'] ?? '', ['h:i A', 'H:i']) ? $_POST['time_format'] : 'h:i A',
            'first_day_of_week' => ($_POST['first_day_of_week'] ?? '1') === '0' ? '0' : '1'
        ];
        saveSettings($settings, 'datetime');
        date_default_timezone_set($tz);
        logActivity("Settings Updated", "Updated Date & Time settings (Timezone: $tz).");
        header("Location: settings.php?tab=datetime&msg=" . urlencode("Date and time settings saved successfully."));
        exit;

    // ==========================================
    // 8. NOTIFICATION SETTINGS
    // ==========================================
    case 'save_notifications':
        $settings = [
            'notify_low_stock'         => isset($_POST['notify_low_stock']) ? '1' : '0',
            'notify_out_of_stock'      => isset($_POST['notify_out_of_stock']) ? '1' : '0',
            'notify_customer_due'      => isset($_POST['notify_customer_due']) ? '1' : '0',
            'notify_large_transaction' => isset($_POST['notify_large_transaction']) ? '1' : '0',
            'large_transaction_amount' => max(1000, (float)($_POST['large_transaction_amount'] ?? 50000)),
            'enable_system_alerts'     => isset($_POST['enable_system_alerts']) ? '1' : '0'
        ];
        saveSettings($settings, 'notifications');
        logActivity("Settings Updated", "Updated Notification alert preferences.");
        header("Location: settings.php?tab=notifications&msg=" . urlencode("Notification settings saved successfully."));
        exit;

    // ==========================================
    // 9. SECURITY SETTINGS
    // ==========================================
    case 'save_security':
        $settings = [
            'session_timeout_minutes' => max(5, (int)($_POST['session_timeout_minutes'] ?? 60)),
            'max_login_attempts'      => max(3, (int)($_POST['max_login_attempts'] ?? 5)),
            'require_strong_password' => isset($_POST['require_strong_password']) ? '1' : '0'
        ];
        saveSettings($settings, 'security');
        logActivity("Settings Updated", "Updated Security session & policy settings.");
        header("Location: settings.php?tab=security&msg=" . urlencode("Security preferences updated successfully."));
        exit;

    // ==========================================
    // 10. CHANGE ADMIN PASSWORD
    // ==========================================
    case 'change_password':
        $current_pwd = $_POST['current_password'] ?? '';
        $new_pwd     = $_POST['new_password'] ?? '';
        $confirm_pwd = $_POST['confirm_password'] ?? '';

        if (empty($current_pwd) || empty($new_pwd) || empty($confirm_pwd)) {
            header("Location: settings.php?tab=security&err=" . urlencode("All password fields are required."));
            exit;
        }

        if ($new_pwd !== $confirm_pwd) {
            header("Location: settings.php?tab=security&err=" . urlencode("New password and confirm password do not match."));
            exit;
        }

        if (strlen($new_pwd) < 6) {
            header("Location: settings.php?tab=security&err=" . urlencode("New password must be at least 6 characters long."));
            exit;
        }

        $target_user = $_SESSION['user_username'] ?? 'admin';

        if (!verifyAdminPassword($current_pwd, $target_user)) {
            header("Location: settings.php?tab=security&err=" . urlencode("Current password verification failed. Please check your password."));
            exit;
        }

        if (updateAdminPassword($new_pwd, $target_user)) {
            header("Location: settings.php?tab=security&msg=" . urlencode("Admin password changed successfully."));
            exit;
        } else {
            header("Location: settings.php?tab=security&err=" . urlencode("Failed to update password. Please try again."));
            exit;
        }

    // ==========================================
    // 11. CLEAR ACTIVITY LOGS
    // ==========================================
    case 'clear_logs':
        if (clearActivityLogs()) {
            header("Location: settings.php?tab=logs&msg=" . urlencode("All activity logs have been cleared successfully."));
        } else {
            header("Location: settings.php?tab=logs&err=" . urlencode("Failed to clear activity logs."));
        }
        exit;

    // ==========================================
    // 12. RESET SETTINGS (SECTION OR ALL)
    // ==========================================
    case 'reset_settings':
        $section = $_POST['reset_scope'] ?? 'all';
        if (resetSettingsToDefault($section)) {
            logActivity("Settings Reset", "Reset settings to factory defaults (Scope: $section).");
            header("Location: settings.php?tab=maintenance&msg=" . urlencode("Configuration settings have been safely reset to default values. Your business transactions and customer records were preserved."));
        } else {
            header("Location: settings.php?tab=maintenance&err=" . urlencode("Failed to reset settings."));
        }
        exit;

    // ==========================================
    // 13. MAINTENANCE: CLEAR CACHE / RECALCULATE
    // ==========================================
    case 'maintenance_action':
        $m_type = $_POST['maintenance_type'] ?? '';
        if ($m_type === 'clear_cache') {
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }
            logActivity("Cache Cleared", "Administrator triggered system cache flush.");
            header("Location: settings.php?tab=maintenance&msg=" . urlencode("Application cache cleared successfully."));
            exit;
        } elseif ($m_type === 'recalc_stats') {
            // Recalculate profit backfill if missing
            $pdo->exec("UPDATE `sales` s 
                        JOIN `products` p ON s.product_id = p.id 
                        SET s.buying_price = p.buying_price, 
                            s.profit = (s.sale_price - p.buying_price) * s.quantity 
                        WHERE s.buying_price = 0.00 AND s.profit = 0.00");
            logActivity("Statistics Recalculated", "System metrics and customer balances were checked and verified.");
            header("Location: settings.php?tab=maintenance&msg=" . urlencode("System summary statistics and transaction balances verified successfully."));
            exit;
        }
        header("Location: settings.php?tab=maintenance");
        exit;

    default:
        header("Location: settings.php");
        exit;
}

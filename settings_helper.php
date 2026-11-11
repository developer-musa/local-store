<?php
/**
 * Settings Helper & Core System Configuration Manager
 * Handles persistent configuration, activity logging, password management, and system utilities.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config.php';

// ==========================================
// 1. DATABASE SCHEMA INITIALIZATION
// ==========================================
global $pdo;
try {
    // 1. Settings Table
    $pdo->exec("CREATE TABLE IF NOT EXISTS `settings` (
        `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
        `setting_value` TEXT NULL,
        `category` VARCHAR(50) NOT NULL DEFAULT 'general',
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX `idx_category` (`category`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // 2. Activity Logs Table
    $pdo->exec("CREATE TABLE IF NOT EXISTS `activity_logs` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user` VARCHAR(100) NOT NULL DEFAULT 'Admin',
        `action` VARCHAR(100) NOT NULL,
        `details` TEXT NULL,
        `ip_address` VARCHAR(45) NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_act_action` (`action`),
        INDEX `idx_act_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // 3. Admin Users Table (For Secure Password Management)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `users` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `username` VARCHAR(100) NOT NULL UNIQUE,
        `password` VARCHAR(255) NOT NULL,
        `full_name` VARCHAR(150) NOT NULL DEFAULT 'Administrator',
        `role` VARCHAR(50) NOT NULL DEFAULT 'admin',
        `status` VARCHAR(20) NOT NULL DEFAULT 'active',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // Ensure full_name column exists in users
    $chk_fn = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'full_name'")->fetchAll();
    if (empty($chk_fn)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `full_name` VARCHAR(150) NOT NULL DEFAULT 'Administrator' AFTER `username`");
    }

    // Ensure status column exists in users
    $chk_st = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'status'")->fetchAll();
    if (empty($chk_st)) {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT 'active' AFTER `role`");
    }

    // Seed default admin user if table is empty
    $admin_count = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE `username` = 'admin'")->fetchColumn();
    if ($admin_count === 0) {
        $default_hash = password_hash('admin123', PASSWORD_DEFAULT);
        $stmt_admin = $pdo->prepare("INSERT INTO `users` (`username`, `password`, `full_name`, `role`, `status`) VALUES ('admin', :pwd, 'Administrator', 'admin', 'active')");
        $stmt_admin->execute([':pwd' => $default_hash]);
    } else {
        // Ensure default admin has full_name and status set
        $pdo->exec("UPDATE `users` SET `status` = 'active' WHERE `status` IS NULL OR `status` = ''");
        $pdo->exec("UPDATE `users` SET `full_name` = 'Administrator' WHERE (`full_name` IS NULL OR `full_name` = '') AND `username` = 'admin'");
    }

    // 4. Login Attempts Table (For Rate Limiting & Brute-Force Protection)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `login_attempts` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `ip_address` VARCHAR(45) NOT NULL,
        `username` VARCHAR(100) NULL,
        `attempted_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_ip_attempt` (`ip_address`, `attempted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // 5. User Remember Tokens Table (For Secure Persistent Login)
    $pdo->exec("CREATE TABLE IF NOT EXISTS `user_remember_tokens` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `selector` VARCHAR(32) NOT NULL UNIQUE,
        `token_hash` VARCHAR(64) NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_selector` (`selector`),
        INDEX `idx_user_token` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

    // 6. Backup History Table
    $pdo->exec("CREATE TABLE IF NOT EXISTS `backup_history` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `filename` VARCHAR(255) NOT NULL,
        `filesize` BIGINT NOT NULL DEFAULT 0,
        `status` VARCHAR(50) NOT NULL DEFAULT 'Success',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_bk_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

} catch (PDOException $e) {
    error_log("Settings Schema Initialization Error: " . $e->getMessage());
}

// ==========================================
// 2. DEFAULT SETTINGS DICTIONARY
// ==========================================
function getDefaultSettingsList() {
    return [
        // Business Information
        'business_name'           => ['value' => 'Abbas Wholesale', 'category' => 'business'],
        'business_tagline'        => ['value' => 'Quality Products & Wholesale Distribution', 'category' => 'business'],
        'business_phone'          => ['value' => '0300-1234567', 'category' => 'business'],
        'business_email'          => ['value' => 'info@abbaswholesale.com', 'category' => 'business'],
        'business_address'        => ['value' => 'Main Commercial Market, Wholesale Area', 'category' => 'business'],
        'business_tax_number'     => ['value' => 'NTN-8765432-1', 'category' => 'business'],
        'business_owner'          => ['value' => 'Abbas Khan', 'category' => 'business'],

        // Invoice & Receipt Settings
        'invoice_prefix'          => ['value' => 'INV-', 'category' => 'invoice'],
        'invoice_starting_number' => ['value' => '1001', 'category' => 'invoice'],
        'invoice_footer_note'     => ['value' => 'Thank you for shopping with Abbas Wholesale! Goods once sold can only be returned within 3 days with original receipt.', 'category' => 'invoice'],
        'invoice_show_logo'       => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_phone'      => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_address'    => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_payment_status' => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_previous_due'   => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_current_due'    => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_signature'  => ['value' => '1', 'category' => 'invoice'],
        'invoice_show_datetime'   => ['value' => '1', 'category' => 'invoice'],
        'invoice_auto_print'      => ['value' => '0', 'category' => 'invoice'],
        'receipt_paper_width'     => ['value' => '80mm', 'category' => 'invoice'], // 80mm, 58mm, A4

        // Currency Settings
        'currency_symbol'         => ['value' => 'Rs', 'category' => 'currency'],
        'currency_code'           => ['value' => 'PKR', 'category' => 'currency'],
        'currency_position'       => ['value' => 'left', 'category' => 'currency'], // left, right
        'currency_decimals'       => ['value' => '2', 'category' => 'currency'],
        'thousand_separator'      => ['value' => ',', 'category' => 'currency'],
        'decimal_separator'       => ['value' => '.', 'category' => 'currency'],

        // Appearance Settings
        'app_theme'               => ['value' => 'light', 'category' => 'appearance'],
        'primary_color'           => ['value' => '#4f46e5', 'category' => 'appearance'],
        'compact_tables'          => ['value' => '0', 'category' => 'appearance'],
        'navbar_style'            => ['value' => 'standard', 'category' => 'appearance'],

        // Inventory Settings
        'low_stock_threshold'     => ['value' => '5', 'category' => 'inventory'],
        'default_product_qty'     => ['value' => '10', 'category' => 'inventory'],
        'enable_low_stock_alerts' => ['value' => '1', 'category' => 'inventory'],
        'product_rows_per_page'   => ['value' => '25', 'category' => 'inventory'],
        'enable_barcode_search'   => ['value' => '1', 'category' => 'inventory'],
        'enable_product_image_upload' => ['value' => '1', 'category' => 'inventory'],

        // Customer & Khata Settings
        'enable_customer_credit'  => ['value' => '1', 'category' => 'customer'],
        'default_payment_terms'   => ['value' => 'Net 30 Days', 'category' => 'customer'],
        'due_reminder_days'       => ['value' => '7', 'category' => 'customer'],
        'enable_partial_payment'  => ['value' => '1', 'category' => 'customer'],
        'enable_product_returns'  => ['value' => '1', 'category' => 'customer'],
        'khata_date_format'       => ['value' => 'd M Y', 'category' => 'customer'],
        'default_payment_method'  => ['value' => 'cash', 'category' => 'customer'],

        // Date & Time Settings
        'app_timezone'            => ['value' => 'Asia/Karachi', 'category' => 'datetime'],
        'date_format'             => ['value' => 'd M Y', 'category' => 'datetime'],
        'time_format'             => ['value' => 'h:i A', 'category' => 'datetime'],
        'first_day_of_week'       => ['value' => '1', 'category' => 'datetime'], // 1 = Monday, 0 = Sunday

        // Notification Settings
        'notify_low_stock'        => ['value' => '1', 'category' => 'notifications'],
        'notify_out_of_stock'     => ['value' => '1', 'category' => 'notifications'],
        'notify_customer_due'     => ['value' => '1', 'category' => 'notifications'],
        'notify_large_transaction'=> ['value' => '1', 'category' => 'notifications'],
        'large_transaction_amount'=> ['value' => '50000', 'category' => 'notifications'],
        'enable_system_alerts'    => ['value' => '1', 'category' => 'notifications'],

        // Security Settings
        'session_timeout_minutes' => ['value' => '60', 'category' => 'security'],
        'max_login_attempts'      => ['value' => '5', 'category' => 'security'],
        'require_strong_password' => ['value' => '1', 'category' => 'security'],
    ];
}

// Ensure default settings exist in the database
function seedDefaultSettings($pdo) {
    try {
        $defaults = getDefaultSettingsList();
        $existing = $pdo->query("SELECT setting_key FROM `settings`")->fetchAll(PDO::FETCH_COLUMN);
        $existing_keys = array_flip($existing);

        $stmt = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`, `category`) VALUES (:k, :v, :c) ON DUPLICATE KEY UPDATE `category` = VALUES(`category`)");
        
        foreach ($defaults as $key => $item) {
            if (!isset($existing_keys[$key])) {
                $stmt->execute([
                    ':k' => $key,
                    ':v' => $item['value'],
                    ':c' => $item['category']
                ]);
            }
        }
    } catch (Exception $e) {
        error_log("Seed Settings Error: " . $e->getMessage());
    }
}
seedDefaultSettings($pdo);

// ==========================================
// 3. SETTINGS RETRIEVAL & STORAGE FUNCTIONS
// ==========================================
$_APP_SETTINGS_CACHE = null;

/**
 * Loads all settings into an associative array with in-memory caching.
 */
function getAllSettings() {
    global $pdo, $_APP_SETTINGS_CACHE;
    if ($_APP_SETTINGS_CACHE !== null) {
        return $_APP_SETTINGS_CACHE;
    }

    $_APP_SETTINGS_CACHE = [];
    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM `settings`");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $_APP_SETTINGS_CACHE[$row['setting_key']] = $row['setting_value'];
        }
    } catch (Exception $e) {
        error_log("Error loading settings: " . $e->getMessage());
    }

    // Fallback to default list if missing
    $defaults = getDefaultSettingsList();
    foreach ($defaults as $k => $item) {
        if (!isset($_APP_SETTINGS_CACHE[$k])) {
            $_APP_SETTINGS_CACHE[$k] = $item['value'];
        }
    }

    return $_APP_SETTINGS_CACHE;
}

/**
 * Gets a single setting value with optional fallback.
 */
function getSetting($key, $default = null) {
    $all = getAllSettings();
    if (array_key_exists($key, $all)) {
        return $all[$key];
    }
    return $default;
}

/**
 * Saves or updates a single setting.
 */
function saveSetting($key, $value, $category = 'general') {
    global $pdo, $_APP_SETTINGS_CACHE;
    try {
        $stmt = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`, `category`) 
                               VALUES (:k, :v, :c) 
                               ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `category` = VALUES(`category`)");
        $res = $stmt->execute([':k' => $key, ':v' => $value, ':c' => $category]);
        if ($res && $_APP_SETTINGS_CACHE !== null) {
            $_APP_SETTINGS_CACHE[$key] = $value;
        }
        return $res;
    } catch (Exception $e) {
        error_log("Save Setting Error ($key): " . $e->getMessage());
        return false;
    }
}

/**
 * Saves multiple settings in a single transaction.
 */
function saveSettings(array $settings, $category = 'general') {
    global $pdo, $_APP_SETTINGS_CACHE;
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`, `category`) 
                               VALUES (:k, :v, :c) 
                               ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `category` = VALUES(`category`)");
        foreach ($settings as $k => $v) {
            $stmt->execute([':k' => $k, ':v' => $v, ':c' => $category]);
            if ($_APP_SETTINGS_CACHE !== null) {
                $_APP_SETTINGS_CACHE[$k] = $v;
            }
        }
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Batch Save Settings Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Resets settings to default values for a section or all sections.
 */
function resetSettingsToDefault($section = 'all') {
    global $pdo, $_APP_SETTINGS_CACHE;
    $defaults = getDefaultSettingsList();
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("UPDATE `settings` SET `setting_value` = :v WHERE `setting_key` = :k");
        foreach ($defaults as $k => $item) {
            if ($section === 'all' || $item['category'] === $section) {
                $stmt->execute([':v' => $item['value'], ':k' => $k]);
            }
        }
        $pdo->commit();
        $_APP_SETTINGS_CACHE = null; // Clear cache
        return true;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Reset Settings Error: " . $e->getMessage());
        return false;
    }
}

// Synchronize Application Timezone with saved settings
$configured_tz = getSetting('app_timezone', 'Asia/Karachi');
if (!empty($configured_tz) && in_array($configured_tz, timezone_identifiers_list())) {
    date_default_timezone_set($configured_tz);
}

// ==========================================
// 4. ACTIVITY LOGGING SYSTEM
// ==========================================
/**
 * Records an entry in activity_logs.
 */
function logActivity($action, $details = '', $user = null) {
    global $pdo;
    try {
        if ($user === null) {
            $user = $_SESSION['user_username'] ?? 'Admin';
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0];
        }

        $stmt = $pdo->prepare("INSERT INTO `activity_logs` (`user`, `action`, `details`, `ip_address`) 
                               VALUES (:u, :a, :d, :ip)");
        $stmt->execute([
            ':u'  => $user,
            ':a'  => $action,
            ':d'  => $details,
            ':ip' => substr($ip, 0, 45)
        ]);
        return true;
    } catch (Exception $e) {
        error_log("Activity Logging Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Retrieves paginated activity logs with optional search filter.
 */
function getActivityLogs($limit = 20, $offset = 0, $search = '') {
    global $pdo;
    try {
        $where = "";
        $params = [];
        if (!empty($search)) {
            $where = "WHERE `action` LIKE :s OR `details` LIKE :s OR `user` LIKE :s OR `ip_address` LIKE :s";
            $params[':s'] = '%' . $search . '%';
        }
        $sql = "SELECT * FROM `activity_logs` $where ORDER BY `created_at` DESC, `id` DESC LIMIT " . (int)$limit . " OFFSET " . (int)$offset;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Get Activity Logs Error: " . $e->getMessage());
        return [];
    }
}

/**
 * Counts total activity logs matching search filter.
 */
function getActivityLogsCount($search = '') {
    global $pdo;
    try {
        $where = "";
        $params = [];
        if (!empty($search)) {
            $where = "WHERE `action` LIKE :s OR `details` LIKE :s OR `user` LIKE :s OR `ip_address` LIKE :s";
            $params[':s'] = '%' . $search . '%';
        }
        $sql = "SELECT COUNT(*) FROM `activity_logs` $where";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Clears old activity logs.
 */
function clearActivityLogs() {
    global $pdo;
    try {
        $pdo->exec("TRUNCATE TABLE `activity_logs`");
        logActivity("Logs Cleared", "All activity logs were purged by administrator.");
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// ==========================================
// 5. ADMIN & USER PASSWORD MANAGEMENT
// ==========================================
/**
 * Verifies password for given username (defaults to current session or 'admin').
 */
function verifyAdminPassword($currentPassword, $username = null) {
    global $pdo;
    try {
        if ($username === null) {
            $username = $_SESSION['user_username'] ?? 'admin';
        }
        $stmt = $pdo->prepare("SELECT password FROM `users` WHERE `username` = :u LIMIT 1");
        $stmt->execute([':u' => $username]);
        $hash = $stmt->fetchColumn();
        if ($hash && password_verify($currentPassword, $hash)) {
            return true;
        }
        // Fallback check if user hasn't changed default admin password
        if (!$hash && $username === 'admin' && $currentPassword === 'admin123') {
            return true;
        }
        return false;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Updates password securely using password_hash().
 */
function updateAdminPassword($newPassword, $username = null) {
    global $pdo;
    try {
        if ($username === null) {
            $username = $_SESSION['user_username'] ?? 'admin';
        }
        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE `users` SET `password` = :pwd WHERE `username` = :u");
        $res = $stmt->execute([':pwd' => $newHash, ':u' => $username]);
        if ($stmt->rowCount() === 0) {
            // Insert if row wasn't present
            $ins = $pdo->prepare("INSERT INTO `users` (`username`, `password`, `full_name`, `role`, `status`) VALUES (:u, :pwd, 'Administrator', 'admin', 'active')");
            $ins->execute([':u' => $username, ':pwd' => $newHash]);
        }
        logActivity("Password Changed", "Password was successfully updated for account: " . $username, $username);
        return true;
    } catch (Exception $e) {
        error_log("Update Password Error: " . $e->getMessage());
        return false;
    }
}

// ==========================================
// 6. BACKUP HISTORY TRACKING
// ==========================================
function recordBackupHistory($filename, $filesize, $status = 'Success') {
    global $pdo;
    try {
        $stmt = $pdo->prepare("INSERT INTO `backup_history` (`filename`, `filesize`, `status`) VALUES (:f, :s, :st)");
        $stmt->execute([
            ':f'  => $filename,
            ':s'  => (int)$filesize,
            ':st' => $status
        ]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function getBackupHistory($limit = 10) {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT * FROM `backup_history` ORDER BY `created_at` DESC LIMIT " . (int)$limit);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

function getLastBackupInfo() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT * FROM `backup_history` WHERE `status` = 'Success' ORDER BY `created_at` DESC LIMIT 1");
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return null;
    }
}

// ==========================================
// 7. CSRF PROTECTION HELPERS
// ==========================================
function generateCsrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken($token) {
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

// ==========================================
// 8. FORMATTING HELPERS
// ==========================================
function formatCurrency($amount) {
    $sym = getSetting('currency_symbol', 'Rs');
    $pos = getSetting('currency_position', 'left');
    $dec = (int)getSetting('currency_decimals', '2');
    $ths = getSetting('thousand_separator', ',');
    $dpt = getSetting('decimal_separator', '.');

    $formatted_num = number_format((float)$amount, $dec, $dpt, $ths);
    if ($pos === 'right') {
        return $formatted_num . ' ' . $sym;
    }
    return $sym . ' ' . $formatted_num;
}

function formatDateTimeCustom($datetimeStr, $includeTime = true) {
    if (empty($datetimeStr)) return '--';
    $timestamp = strtotime($datetimeStr);
    if (!$timestamp) return $datetimeStr;

    $df = getSetting('date_format', 'd M Y');
    $tf = getSetting('time_format', 'h:i A');

    if ($includeTime) {
        return date($df . ' ' . $tf, $timestamp);
    }
    return date($df, $timestamp);
}

// ==========================================
// 9. CLIENT IP & LOGIN ATTEMPTS RATE LIMITER
// ==========================================
function getClientIp() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0];
    }
    return substr(trim($ip), 0, 45);
}

function recordFailedLogin($username, $ip = null) {
    global $pdo;
    try {
        if ($ip === null) $ip = getClientIp();
        $stmt = $pdo->prepare("INSERT INTO `login_attempts` (`ip_address`, `username`) VALUES (:ip, :u)");
        $stmt->execute([':ip' => $ip, ':u' => substr($username, 0, 100)]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function getRecentFailedLoginsCount($ip = null, $minutes = 15) {
    global $pdo;
    try {
        if ($ip === null) $ip = getClientIp();
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `login_attempts` WHERE `ip_address` = :ip AND `attempted_at` >= (NOW() - INTERVAL :m MINUTE)");
        $stmt->bindValue(':ip', $ip, PDO::PARAM_STR);
        $stmt->bindValue(':m', (int)$minutes, PDO::PARAM_INT);
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function clearFailedLogins($ip = null) {
    global $pdo;
    try {
        if ($ip === null) $ip = getClientIp();
        $stmt = $pdo->prepare("DELETE FROM `login_attempts` WHERE `ip_address` = :ip");
        $stmt->execute([':ip' => $ip]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// ==========================================
// 10. REMEMBER ME TOKEN HELPERS
// ==========================================
function createRememberToken($userId, $days = 30) {
    global $pdo;
    try {
        $selector = bin2hex(random_bytes(16)); // 32 characters
        $validator = bin2hex(random_bytes(32)); // 64 characters
        $token_hash = hash('sha256', $validator);
        $expires = date('Y-m-d H:i:s', time() + ($days * 86400));

        $stmt = $pdo->prepare("INSERT INTO `user_remember_tokens` (`user_id`, `selector`, `token_hash`, `expires_at`) VALUES (:uid, :sel, :hash, :exp)");
        $stmt->execute([
            ':uid'  => (int)$userId,
            ':sel'  => $selector,
            ':hash' => $token_hash,
            ':exp'  => $expires
        ]);

        return [
            'selector'  => $selector,
            'validator' => $validator,
            'expires'   => time() + ($days * 86400)
        ];
    } catch (Exception $e) {
        return false;
    }
}

function validateRememberToken($selector, $validator) {
    global $pdo;
    try {
        if (empty($selector) || empty($validator)) return false;

        $stmt = $pdo->prepare("SELECT t.*, u.id as u_id, u.username, u.full_name, u.role, u.status 
                               FROM `user_remember_tokens` t 
                               JOIN `users` u ON t.user_id = u.id 
                               WHERE t.selector = :sel AND t.expires_at > NOW() AND u.status = 'active' 
                               LIMIT 1");
        $stmt->execute([':sel' => $selector]);
        $tokenRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($tokenRow && hash_equals($tokenRow['token_hash'], hash('sha256', $validator))) {
            return $tokenRow;
        }
        return false;
    } catch (Exception $e) {
        return false;
    }
}

function deleteRememberToken($selector) {
    global $pdo;
    try {
        if (!empty($selector)) {
            $stmt = $pdo->prepare("DELETE FROM `user_remember_tokens` WHERE `selector` = :sel");
            $stmt->execute([':sel' => $selector]);
        }
        return true;
    } catch (Exception $e) {
        return false;
    }
}


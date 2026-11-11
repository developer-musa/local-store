<?php
/**
 * Settings Center - Complete Configuration & Management System
 * Abbas Wholesale / Irshad Super Store
 */

// Authentication barrier & Admin authorization check
require_once __DIR__ . '/auth.php';
requireRole(['admin']);

require_once __DIR__ . '/settings_helper.php';

$success_msg = "";
$error_msg   = "";

// ==========================================
// 1. BACKUP DATABASE ACTION (.sql DOWNLOAD)
// ==========================================
if (isset($_GET['action']) && $_GET['action'] === 'backup') {
    try {
        // Disable output buffering
        while (ob_get_level()) {
            ob_end_clean();
        }

        // Fetch all tables in current database
        $stmt_tables = $pdo->query("SHOW TABLES");
        $tables = $stmt_tables->fetchAll(PDO::FETCH_COLUMN);

        $sql_dump = "-- ========================================================\n";
        $sql_dump .= "-- " . getSetting('business_name', 'Abbas Wholesale') . " - Database Backup\n";
        $sql_dump .= "-- Database: `" . $db_name . "`\n";
        $sql_dump .= "-- Generated: " . date('Y-m-d H:i:s') . "\n";
        $sql_dump .= "-- Server Timezone: " . date_default_timezone_get() . "\n";
        $sql_dump .= "-- ========================================================\n\n";
        $sql_dump .= "SET FOREIGN_KEY_CHECKS=0;\n";
        $sql_dump .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
        $sql_dump .= "SET time_zone = \"+05:00\";\n\n";

        foreach ($tables as $table) {
            $sql_dump .= "-- --------------------------------------------------------\n";
            $sql_dump .= "-- Table structure for table `" . $table . "`\n";
            $sql_dump .= "-- --------------------------------------------------------\n";
            $sql_dump .= "DROP TABLE IF EXISTS `" . $table . "`;\n";

            $stmt_create = $pdo->query("SHOW CREATE TABLE `" . $table . "`")->fetch(PDO::FETCH_NUM);
            if (!empty($stmt_create[1])) {
                $sql_dump .= $stmt_create[1] . ";\n\n";
            }

            // Fetch all records for this table
            $stmt_rows = $pdo->query("SELECT * FROM `" . $table . "`");
            $rows = $stmt_rows->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($rows)) {
                $sql_dump .= "-- Dumping data for table `" . $table . "`\n";
                $columns = array_keys($rows[0]);
                $quoted_cols = array_map(function($c) { return "`" . $c . "`"; }, $columns);
                $cols_list = implode(", ", $quoted_cols);

                // Chunk into batches of 50 rows for optimal memory and SQL efficiency
                $batches = array_chunk($rows, 50);
                foreach ($batches as $batch) {
                    $sql_dump .= "INSERT INTO `" . $table . "` (" . $cols_list . ") VALUES\n";
                    $row_strings = [];
                    foreach ($batch as $row) {
                        $vals = [];
                        foreach ($row as $v) {
                            if (is_null($v)) {
                                $vals[] = "NULL";
                            } else {
                                $vals[] = $pdo->quote($v);
                            }
                        }
                        $row_strings[] = "(" . implode(", ", $vals) . ")";
                    }
                    $sql_dump .= implode(",\n", $row_strings) . ";\n";
                }
                $sql_dump .= "\n";
            }
        }

        $sql_dump .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $sql_dump .= "-- End of Database Backup\n";

        // Download filename format: store_backup_YYYY-MM-DD.sql
        $filename = $db_name . "_backup_" . date('Y-m-d') . ".sql";
        $filesize = strlen($sql_dump);

        // Record backup in history and activity logs
        recordBackupHistory($filename, $filesize, 'Success');
        logActivity("Database Backup", "Downloaded database backup: " . $filename . " (" . round($filesize / 1024, 1) . " KB)");

        // Send HTTP Download Headers
        header('Content-Description: File Transfer');
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Transfer-Encoding: binary');
        header('Expires: 0');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');
        header('Content-Length: ' . $filesize);

        echo $sql_dump;
        exit;

    } catch (Exception $e) {
        $error_msg = "Database Backup Error: " . $e->getMessage();
    }
}

// ==========================================
// 2. RESTORE DATABASE ACTION (.sql UPLOAD)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'restore') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!verifyCsrfToken($csrf)) {
        header("Location: settings.php?tab=backup&err=" . urlencode("Security token expired or invalid. Please try again."));
        exit;
    }

    if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
        $upload_err_code = $_FILES['backup_file']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($upload_err_code === UPLOAD_ERR_INI_SIZE || $upload_err_code === UPLOAD_ERR_FORM_SIZE) {
            header("Location: settings.php?tab=backup&err=" . urlencode("The selected backup file exceeds the allowed upload size."));
            exit;
        } else {
            header("Location: settings.php?tab=backup&err=" . urlencode("Please select a valid .sql database backup file to restore."));
            exit;
        }
    } else {
        $file_name = $_FILES['backup_file']['name'];
        $file_tmp  = $_FILES['backup_file']['tmp_name'];
        $file_size = $_FILES['backup_file']['size'];
        $file_ext  = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));

        if ($file_ext !== 'sql') {
            header("Location: settings.php?tab=backup&err=" . urlencode("Invalid file type. Only .sql database backup files are accepted."));
            exit;
        } elseif ($file_size <= 0) {
            header("Location: settings.php?tab=backup&err=" . urlencode("The uploaded file is empty."));
            exit;
        } else {
            $file_content = file_get_contents($file_tmp);
            if ($file_content === false || strlen(trim($file_content)) === 0) {
                header("Location: settings.php?tab=backup&err=" . urlencode("Failed to read the uploaded backup file."));
                exit;
            } elseif (preg_match('/<\?php|<\?=|<script\b/i', $file_content)) {
                header("Location: settings.php?tab=backup&err=" . urlencode("Security Error: The uploaded file contains disallowed script code."));
                exit;
            } else {
                try {
                    $restore_pdo = new PDO("mysql:host=$host;dbname=$db_name;charset=utf8mb4", $username, $password, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::MYSQL_ATTR_MULTI_STATEMENTS => true
                    ]);

                    $restore_pdo->exec($file_content);

                    recordBackupHistory($file_name, $file_size, 'Restored');
                    logActivity("Database Restored", "Restored database from file: " . $file_name);

                    header("Location: settings.php?tab=backup&msg=" . urlencode("Database restored successfully from " . $file_name . "."));
                    exit;

                } catch (PDOException $e) {
                    header("Location: settings.php?tab=backup&err=" . urlencode("Database Restoration Failed: " . $e->getMessage()));
                    exit;
                } catch (Exception $e) {
                    header("Location: settings.php?tab=backup&err=" . urlencode("Error during database restoration: " . $e->getMessage()));
                    exit;
                }
            }
        }
    }
}

// Flash notifications
if (isset($_GET['msg'])) {
    $success_msg = $_GET['msg'];
}
if (isset($_GET['err'])) {
    $error_msg = $_GET['err'];
}

// Determine active tab
$active_tab = $_GET['tab'] ?? 'business';
$valid_tabs = [
    'business', 'invoice', 'currency', 'appearance', 'inventory', 
    'customer', 'datetime', 'notifications', 'security', 'backup', 
    'logs', 'system', 'maintenance'
];
if (!in_array($active_tab, $valid_tabs)) {
    $active_tab = 'business';
}

// Load all settings
$settings = getAllSettings();
$csrf_token = generateCsrfToken();

// Database live overview metrics
$db_tables_count = 0;
$db_records_count = 0;
$db_size_bytes = 0;
$tables_info = [];

try {
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $db_tables_count = count($tables);

    $size_query = $pdo->query("
        SELECT table_name AS name, engine, table_collation, table_rows, 
               (data_length + index_length) AS total_size,
               data_length, index_length
        FROM information_schema.TABLES 
        WHERE table_schema = " . $pdo->quote($db_name) . "
        ORDER BY table_name ASC
    ");
    $table_stats = $size_query->fetchAll(PDO::FETCH_ASSOC);

    foreach ($table_stats as $ts) {
        $actual_count = (int)$pdo->query("SELECT COUNT(*) FROM `" . $ts['name'] . "`")->fetchColumn();
        $db_records_count += $actual_count;
        $db_size_bytes += (int)($ts['total_size'] ?? 0);
        $tables_info[] = [
            'name'      => $ts['name'],
            'engine'    => $ts['engine'] ?? 'InnoDB',
            'collation' => $ts['table_collation'] ?? 'utf8mb4_unicode_ci',
            'rows'      => $actual_count,
            'size'      => (int)($ts['total_size'] ?? 0)
        ];
    }
} catch (Exception $e) {
    // Fallback if information_schema query restricted
    try {
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $db_tables_count = count($tables);
        foreach ($tables as $tbl) {
            $count = (int)$pdo->query("SELECT COUNT(*) FROM `" . $tbl . "`")->fetchColumn();
            $db_records_count += $count;
            $tables_info[] = [
                'name'      => $tbl,
                'engine'    => 'InnoDB',
                'collation' => 'utf8mb4_unicode_ci',
                'rows'      => $count,
                'size'      => 16384
            ];
        }
    } catch (Exception $ex) {}
}

// Activity Logs Pagination & Search
$log_search = trim($_GET['log_search'] ?? '');
$log_page   = max(1, (int)($_GET['log_page'] ?? 1));
$log_limit  = 12;
$log_total  = getActivityLogsCount($log_search);
$log_pages  = max(1, (int)ceil($log_total / $log_limit));
if ($log_page > $log_pages) $log_page = $log_pages;
$log_offset = ($log_page - 1) * $log_limit;
$activity_logs = getActivityLogs($log_limit, $log_offset, $log_search);

// Backup history
$backup_history = getBackupHistory(8);
$last_backup    = getLastBackupInfo();

// System diagnostics
$php_version    = phpversion();
$mysql_version  = '';
try {
    $mysql_version = $pdo->query('SELECT VERSION()')->fetchColumn();
} catch (Exception $e) {
    $mysql_version = 'Unknown';
}
$server_software = $_SERVER['SERVER_SOFTWARE'] ?? 'Apache';
$upload_max_size = ini_get('upload_max_filesize');
$post_max_size   = ini_get('post_max_size');
$memory_limit    = ini_get('memory_limit');
$max_exec_time   = ini_get('max_execution_time') . 's';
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
    <title>MUSA KHAN/ 3465340082</title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">

    <style>
        :root {
            --settings-primary: <?= htmlspecialchars($settings['primary_color'] ?? '#4f46e5') ?>;
            --settings-primary-subtle: rgba(79, 70, 229, 0.08);
        }

        body {
            background-color: #f8fafc;
        }

        .settings-wrapper {
            max-width: 1400px;
            margin: 0 auto;
            padding: 1.5rem 1rem 3rem 1rem;
        }

        /* Top Page Header */
        .settings-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 1rem;
            margin-bottom: 2rem;
            background: #ffffff;
            padding: 1.25rem 1.75rem;
            border-radius: 18px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 15px -3px rgba(15, 23, 42, 0.04);
        }

        .settings-topbar-title {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .settings-badge-icon {
            width: 50px;
            height: 50px;
            border-radius: 14px;
            background: linear-gradient(135deg, var(--settings-primary), #3b82f6);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            box-shadow: 0 6px 16px rgba(79, 70, 229, 0.25);
            flex-shrink: 0;
        }

        .settings-topbar h2 {
            font-size: 1.65rem;
            font-weight: 800;
            color: #FFFFFF;
            margin: 0 0 3px 0;
            letter-spacing: -0.02em;
        }

        .settings-topbar p {
            font-size: 0.9rem;
            color: #64748b;
            margin: 0;
            font-weight: 500;
        }

        /* Left Navigation Pills */
        .settings-nav-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            box-shadow: 0 4px 15px -3px rgba(15, 23, 42, 0.04);
            overflow: hidden;
            position: sticky;
            top: 85px;
        }

        .settings-nav-card-header {
            padding: 1rem 1.25rem;
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #64748b;
        }

        .nav-settings-pills {
            padding: 0.5rem;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .nav-settings-pills .nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0.7rem 1rem;
            font-size: 0.925rem;
            font-weight: 600;
            color: #64748b;
            border-radius: 12px;
            border: none;
            transition: all 0.18s ease;
            text-align: left;
            width: 100%;
        }

        .nav-settings-pills .nav-link i {
            font-size: 1.15rem;
            width: 24px;
            text-align: center;
            color: #64748b;
            transition: color 0.18s ease;
        }

        .nav-settings-pills .nav-link:hover {
            background: #f8fafc;
            color: #FFFFFF;
        }

        .nav-settings-pills .nav-link:hover i {
            color: var(--settings-primary);
        }

        .nav-settings-pills .nav-link.active {
            background: var(--settings-primary);
            color: #ffffff;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.28);
        }

        .nav-settings-pills .nav-link.active i {
            color: #ffffff;
        }

        .nav-divider {
            height: 1px;
            background: #f8fafc;
            margin: 0.35rem 0.75rem;
        }

        /* Sidebar System Mini Box */
        .sidebar-status-box {
            padding: 1rem 1.25rem;
            background: #f8fafc;
            border-top: 1px solid #f1f5f9;
            font-size: 0.8rem;
        }

        .sidebar-status-item {
            display: flex;
            justify-content: space-between;
            margin-bottom: 4px;
            color: #64748b;
        }

        .sidebar-status-item strong {
            color: #FFFFFF;
            font-family: monospace;
        }

        /* Settings Card & Content */
        .settings-panel-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            box-shadow: 0 4px 20px -3px rgba(15, 23, 42, 0.05);
            overflow: hidden;
            margin-bottom: 1.5rem;
        }

        .settings-panel-header {
            padding: 1.35rem 1.75rem;
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        .settings-panel-title-wrap {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .settings-panel-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            background: var(--settings-primary-subtle);
            color: var(--settings-primary);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.35rem;
            flex-shrink: 0;
        }

        .settings-panel-title {
            font-size: 1.2rem;
            font-weight: 800;
            color: #FFFFFF;
            margin: 0 0 2px 0;
            letter-spacing: -0.01em;
        }

        .settings-panel-subtitle {
            font-size: 0.85rem;
            color: #64748b;
            margin: 0;
        }

        .settings-panel-body {
            padding: 1.75rem;
        }

        .settings-panel-footer {
            padding: 1.1rem 1.75rem;
            background: #ffffff;
            border-top: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 12px;
        }

        /* Form Styles */
        .form-label {
            font-weight: 700;
            font-size: 0.875rem;
            color: #334155;
            margin-bottom: 0.4rem;
        }

        .form-control, .form-select {
            border-radius: 12px;
            border: 1.5px solid #e2e8f0;
            padding: 0.65rem 0.95rem;
            font-size: 0.925rem;
            color: #FFFFFF;
            transition: all 0.2s ease;
        }

        .form-control:focus, .form-select:focus {
            border-color: var(--settings-primary);
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.12);
        }

        .form-text {
            font-size: 0.8rem;
            color: #64748b;
            margin-top: 0.35rem;
        }

        .form-switch-card {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1rem 1.25rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            transition: all 0.2s ease;
        }

        .form-switch-card:hover {
            border-color: #cbd5e1;
            background: #ffffff;
        }

        .form-switch .form-check-input {
            width: 2.75rem;
            height: 1.4rem;
            cursor: pointer;
        }

        .form-switch .form-check-input:checked {
            background-color: var(--settings-primary);
            border-color: var(--settings-primary);
        }

        /* Buttons */
        .btn-save-settings {
            background: var(--settings-primary);
            color: #ffffff;
            font-weight: 700;
            font-size: 0.925rem;
            padding: 0.7rem 1.5rem;
            border-radius: 12px;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.25);
            transition: all 0.2s ease;
        }

        .btn-save-settings:hover {
            background: #4338ca;
            color: #ffffff;
            transform: translateY(-1px);
            box-shadow: 0 6px 16px rgba(79, 70, 229, 0.35);
        }

        /* Live Receipt Preview Card */
        .receipt-preview-box {
            background: #ffffff;
            border: 2px dashed #cbd5e1;
            border-radius: 14px;
            padding: 1.25rem;
            font-family: 'Courier New', Courier, monospace;
            font-size: 0.85rem;
            color: #FFFFFF;
            max-width: 320px;
            margin: 0 auto;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.08);
            line-height: 1.4;
        }

        .receipt-divider {
            border-top: 1px dashed #94a3b8;
            margin: 8px 0;
        }

        /* Live Currency Preview Badge */
        .currency-preview-card {
            background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);
            border: 1px solid #bfdbfe;
            border-radius: 16px;
            padding: 1.25rem;
            text-align: center;
        }

        .currency-preview-val {
            font-size: 1.75rem;
            font-weight: 800;
            color: #1d4ed8;
            font-family: monospace;
            margin-top: 4px;
        }

        /* Database Strip */
        .db-info-strip {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 1rem;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.1rem 1.25rem;
            margin-bottom: 1.75rem;
        }

        .db-info-item {
            display: flex;
            flex-direction: column;
            gap: 3px;
        }

        .db-info-label {
            font-size: 0.75rem;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .db-info-value {
            font-size: 1.15rem;
            font-weight: 800;
            color: #FFFFFF;
        }

        /* Backup Action Cards */
        .action-cards-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 1.5rem;
        }

        @media (max-width: 768px) {
            .action-cards-grid {
                grid-template-columns: 1fr;
            }
        }

        .action-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 1.5rem;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            transition: all 0.25s ease;
            position: relative;
            overflow: hidden;
        }

        .action-box::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
        }

        .action-box.backup-box::before {
            background: linear-gradient(90deg, #2563eb, #3b82f6);
        }

        .action-box.restore-box::before {
            background: linear-gradient(90deg, #ea580c, #f97316);
        }

        .action-box:hover {
            transform: translateY(-3px);
            box-shadow: 0 12px 24px -4px rgba(15, 23, 42, 0.08);
            border-color: #cbd5e1;
        }

        .action-box-icon {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            margin-bottom: 1rem;
        }

        .backup-box .action-box-icon {
            background: #eff6ff;
            color: #2563eb;
            border: 1px solid #dbeafe;
        }

        .restore-box .action-box-icon {
            background: #fff7ed;
            color: #ea580c;
            border: 1px solid #ffedd5;
        }

        .btn-backup {
            background: #2563eb;
            color: #ffffff;
            font-weight: 700;
            font-size: 0.95rem;
            padding: 0.75rem 1.4rem;
            border-radius: 12px;
            border: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25);
            width: 100%;
            transition: all 0.2s ease;
        }

        .btn-backup:hover {
            background: #1d4ed8;
            color: #ffffff;
            box-shadow: 0 6px 16px rgba(37, 99, 235, 0.35);
        }

        .btn-restore {
            background: #ea580c;
            color: #ffffff;
            font-weight: 700;
            font-size: 0.95rem;
            padding: 0.75rem 1.4rem;
            border-radius: 12px;
            border: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            text-decoration: none;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(234, 88, 12, 0.25);
            width: 100%;
            transition: all 0.2s ease;
        }

        .btn-restore:hover {
            background: #c2410c;
            color: #ffffff;
            box-shadow: 0 6px 16px rgba(234, 88, 12, 0.35);
        }

        /* Diagnostics Grid */
        .diag-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 1rem;
        }

        .diag-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.1rem;
        }

        .diag-box-label {
            font-size: 0.75rem;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 4px;
        }

        .diag-box-value {
            font-size: 1.05rem;
            font-weight: 700;
            color: #FFFFFF;
            word-break: break-all;
        }

        /* Modals */
        .modal-content {
            border-radius: 20px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);
            overflow: hidden;
        }

        .color-swatch {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            cursor: pointer;
            border: 2px solid #ffffff;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15);
            display: inline-block;
            transition: transform 0.15s ease;
        }

        .color-swatch:hover {
            transform: scale(1.15);
        }
    </style>
</head>
<body>

    <!-- Include Global Navbar -->
    <?php require_once __DIR__ . '/navbar.php'; ?>

    <main class="settings-wrapper">

        <!-- Top Page Header -->
        <div class="settings-topbar">
            <div class="settings-topbar-title">
                <div class="settings-badge-icon">
                    <i class="bi bi-gear-wide-connected"></i>
                </div>
                <div>
                    <h2>Settings Center</h2>
                    <p>Comprehensive system settings, store branding, invoices, backups, and security controls.</p>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 rounded-pill fw-semibold">
                    <i class="bi bi-check-circle-fill me-1"></i> Database Online
                </span>
                <a href="settings.php?action=backup" class="btn btn-outline-primary btn-sm px-3 py-2 rounded-pill fw-bold d-inline-flex align-items-center gap-1">
                    <i class="bi bi-cloud-arrow-down"></i> Quick Backup
                </a>
            </div>
        </div>

        <!-- Flash Success Notification -->
        <?php if (!empty($success_msg)): ?>
            <div class="alert alert-success d-flex align-items-center justify-content-between mb-4 border-0 shadow-sm" role="alert" style="border-radius: 14px; background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0;">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill fs-5 text-success"></i>
                    <strong><?= htmlspecialchars($success_msg) ?></strong>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Flash Error Notification -->
        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger d-flex align-items-center justify-content-between mb-4 border-0 shadow-sm" role="alert" style="border-radius: 14px; background: #fef2f2; color: #991b1b; border: 1px solid #fecaca;">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-exclamation-triangle-fill fs-5 text-danger"></i>
                    <span><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></span>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Layout Grid: Left Navigation + Right Content Panes -->
        <div class="row g-4">
            
            <!-- LEFT NAVIGATION PILLS -->
            <div class="col-xl-3 col-lg-4 col-md-12">
                <div class="settings-nav-card">
                    <div class="settings-nav-card-header">
                        Configuration Sections
                    </div>
                    <div class="nav-settings-pills nav nav-pills" id="settingsPillsTab" role="tablist" aria-orientation="vertical">
                        <button class="nav-link <?= $active_tab === 'business' ? 'active' : '' ?>" id="tab-btn-business" data-bs-toggle="pill" data-bs-target="#tab-pane-business" type="button" role="tab">
                            <i class="bi bi-shop"></i> Business Information
                        </button>
                        <button class="nav-link <?= $active_tab === 'invoice' ? 'active' : '' ?>" id="tab-btn-invoice" data-bs-toggle="pill" data-bs-target="#tab-pane-invoice" type="button" role="tab">
                            <i class="bi bi-receipt-cutoff"></i> Invoice &amp; Receipt
                        </button>
                        <button class="nav-link <?= $active_tab === 'currency' ? 'active' : '' ?>" id="tab-btn-currency" data-bs-toggle="pill" data-bs-target="#tab-pane-currency" type="button" role="tab">
                            <i class="bi bi-cash-coin"></i> Currency &amp; Pricing
                        </button>
                        <button class="nav-link <?= $active_tab === 'appearance' ? 'active' : '' ?>" id="tab-btn-appearance" data-bs-toggle="pill" data-bs-target="#tab-pane-appearance" type="button" role="tab">
                            <i class="bi bi-palette-fill"></i> Appearance &amp; Theme
                        </button>
                        <button class="nav-link <?= $active_tab === 'inventory' ? 'active' : '' ?>" id="tab-btn-inventory" data-bs-toggle="pill" data-bs-target="#tab-pane-inventory" type="button" role="tab">
                            <i class="bi bi-boxes"></i> Inventory Settings
                        </button>
                        <button class="nav-link <?= $active_tab === 'customer' ? 'active' : '' ?>" id="tab-btn-customer" data-bs-toggle="pill" data-bs-target="#tab-pane-customer" type="button" role="tab">
                            <i class="bi bi-people-fill"></i> Customer &amp; Khata
                        </button>
                        <button class="nav-link <?= $active_tab === 'datetime' ? 'active' : '' ?>" id="tab-btn-datetime" data-bs-toggle="pill" data-bs-target="#tab-pane-datetime" type="button" role="tab">
                            <i class="bi bi-clock-history"></i> Date &amp; Time
                        </button>
                        <button class="nav-link <?= $active_tab === 'notifications' ? 'active' : '' ?>" id="tab-btn-notifications" data-bs-toggle="pill" data-bs-target="#tab-pane-notifications" type="button" role="tab">
                            <i class="bi bi-bell-fill"></i> Notifications
                        </button>
                        <button class="nav-link <?= $active_tab === 'security' ? 'active' : '' ?>" id="tab-btn-security" data-bs-toggle="pill" data-bs-target="#tab-pane-security" type="button" role="tab">
                            <i class="bi bi-shield-lock-fill"></i> Security &amp; Password
                        </button>
                        
                        <div class="nav-divider"></div>

                        <button class="nav-link <?= $active_tab === 'backup' ? 'active' : '' ?>" id="tab-btn-backup" data-bs-toggle="pill" data-bs-target="#tab-pane-backup" type="button" role="tab">
                            <i class="bi bi-database-fill-gear"></i> Backup &amp; Restore
                        </button>
                        <button class="nav-link <?= $active_tab === 'logs' ? 'active' : '' ?>" id="tab-btn-logs" data-bs-toggle="pill" data-bs-target="#tab-pane-logs" type="button" role="tab">
                            <i class="bi bi-journal-text"></i> Activity Logs
                        </button>
                        <button class="nav-link <?= $active_tab === 'system' ? 'active' : '' ?>" id="tab-btn-system" data-bs-toggle="pill" data-bs-target="#tab-pane-system" type="button" role="tab">
                            <i class="bi bi-info-circle-fill"></i> System Information
                        </button>
                        <button class="nav-link <?= $active_tab === 'maintenance' ? 'active' : '' ?>" id="tab-btn-maintenance" data-bs-toggle="pill" data-bs-target="#tab-pane-maintenance" type="button" role="tab">
                            <i class="bi bi-tools"></i> Maintenance &amp; Reset
                        </button>
                    </div>

                    <!-- Mini Live DB Info in Sidebar -->
                    <div class="sidebar-status-box">
                        <div class="sidebar-status-item">
                            <span>Database:</span>
                            <strong><?= htmlspecialchars($db_name) ?></strong>
                        </div>
                        <div class="sidebar-status-item">
                            <span>Total Tables:</span>
                            <strong><?= number_format($db_tables_count) ?></strong>
                        </div>
                        <div class="sidebar-status-item">
                            <span>Total Records:</span>
                            <strong><?= number_format($db_records_count) ?></strong>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT CONTENT TAB PANES -->
            <div class="col-xl-9 col-lg-8 col-md-12">
                <div class="tab-content" id="settingsPillsTabContent">

                    <!-- ==========================================
                         TAB 1: BUSINESS INFORMATION
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'business' ? 'show active' : '' ?>" id="tab-pane-business" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_business">
                            <input type="hidden" name="current_tab" value="business">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-shop"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Business Information</h3>
                                            <p class="settings-panel-subtitle">Primary store identity, receipt branding, and customer contact details.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Store Profile</span>
                                </div>
                                
                                <div class="settings-panel-body">
                                    <div class="row g-3">
                                        <div class="col-md-7">
                                            <label class="form-label">Store / Business Name <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" name="business_name" value="<?= htmlspecialchars($settings['business_name'] ?? 'Abbas Wholesale') ?>" required>
                                            <div class="form-text">Displayed on the navbar, dashboard header, and all printed customer receipts.</div>
                                        </div>
                                        <div class="col-md-5">
                                            <label class="form-label">Proprietor / Owner Name</label>
                                            <input type="text" class="form-control" name="business_owner" value="<?= htmlspecialchars($settings['business_owner'] ?? '') ?>">
                                            <div class="form-text">Business legal owner name.</div>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label">Tagline / Slogan</label>
                                            <input type="text" class="form-control" name="business_tagline" value="<?= htmlspecialchars($settings['business_tagline'] ?? '') ?>">
                                            <div class="form-text">Short slogan appearing under the store name on invoices.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Phone / WhatsApp Number</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-light"><i class="bi bi-telephone"></i></span>
                                                <input type="text" class="form-control" name="business_phone" value="<?= htmlspecialchars($settings['business_phone'] ?? '') ?>" placeholder="0300-1234567">
                                            </div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Email Address</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-light"><i class="bi bi-envelope"></i></span>
                                                <input type="email" class="form-control" name="business_email" value="<?= htmlspecialchars($settings['business_email'] ?? '') ?>" placeholder="info@store.com">
                                            </div>
                                        </div>
                                        <div class="col-md-8">
                                            <label class="form-label">Physical Address</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-light"><i class="bi bi-geo-alt"></i></span>
                                                <input type="text" class="form-control" name="business_address" value="<?= htmlspecialchars($settings['business_address'] ?? '') ?>" placeholder="Shop #, Market, City">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">NTN / Tax ID (Optional)</label>
                                            <input type="text" class="form-control" name="business_tax_number" value="<?= htmlspecialchars($settings['business_tax_number'] ?? '') ?>" placeholder="NTN-1234567-8">
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Business Information
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 2: INVOICE & RECEIPT SETTINGS
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'invoice' ? 'show active' : '' ?>" id="tab-pane-invoice" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_invoice">
                            <input type="hidden" name="current_tab" value="invoice">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-receipt-cutoff"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Invoice &amp; Receipt Configuration</h3>
                                            <p class="settings-panel-subtitle">Thermal receipt formatting, invoice numbering sequences, and field visibility toggles.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">POS Receipts</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        
                                        <!-- Form Inputs Left -->
                                        <div class="col-lg-7">
                                            <div class="row g-3 mb-4">
                                                <div class="col-md-6">
                                                    <label class="form-label">Invoice Prefix</label>
                                                    <input type="text" class="form-control" id="invPrefixInput" name="invoice_prefix" value="<?= htmlspecialchars($settings['invoice_prefix'] ?? 'INV-') ?>">
                                                    <div class="form-text">e.g. <code>INV-</code> or <code>REC-</code></div>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Starting Invoice #</label>
                                                    <input type="number" class="form-control" id="invNumInput" name="invoice_starting_number" value="<?= (int)($settings['invoice_starting_number'] ?? 1001) ?>" min="1">
                                                    <div class="form-text">Next invoice start sequence</div>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Receipt Paper Width</label>
                                                    <select class="form-select" name="receipt_paper_width">
                                                        <option value="80mm" <?= ($settings['receipt_paper_width'] ?? '80mm') === '80mm' ? 'selected' : '' ?>>80mm Standard Thermal POS</option>
                                                        <option value="58mm" <?= ($settings['receipt_paper_width'] ?? '') === '58mm' ? 'selected' : '' ?>>58mm Mini Portable Thermal</option>
                                                        <option value="A4" <?= ($settings['receipt_paper_width'] ?? '') === 'A4' ? 'selected' : '' ?>>A4 Full Sheet Standard</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Auto-Print on Sale</label>
                                                    <select class="form-select" name="invoice_auto_print">
                                                        <option value="0" <?= ($settings['invoice_auto_print'] ?? '0') === '0' ? 'selected' : '' ?>>Manual Print (Prompt User)</option>
                                                        <option value="1" <?= ($settings['invoice_auto_print'] ?? '0') === '1' ? 'selected' : '' ?>>Auto Open Print Dialog</option>
                                                    </select>
                                                </div>
                                                <div class="col-12">
                                                    <label class="form-label">Receipt Footer Note / Return Policy</label>
                                                    <textarea class="form-control" id="invFooterInput" name="invoice_footer_note" rows="3"><?= htmlspecialchars($settings['invoice_footer_note'] ?? 'Thank you for shopping with us! Goods once sold can only be returned within 3 days with original receipt.') ?></textarea>
                                                    <div class="form-text">Prints at the bottom of customer receipts.</div>
                                                </div>
                                            </div>

                                            <h6 class="fw-bold text-dark mb-3">Receipt Header &amp; Footer Toggles</h6>
                                            <div class="d-flex flex-column gap-2">
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Store Phone Number</strong>
                                                        <small class="text-muted">Display contact number on receipt top</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_phone" value="1" <?= ($settings['invoice_show_phone'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Store Address</strong>
                                                        <small class="text-muted">Display physical store address on receipt</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_address" value="1" <?= ($settings['invoice_show_address'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Payment Status (Paid / Partial / Credit)</strong>
                                                        <small class="text-muted">Print payment settlement status badge</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_payment_status" value="1" <?= ($settings['invoice_show_payment_status'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Customer Khata Previous Due</strong>
                                                        <small class="text-muted">Print customer outstanding balance before this purchase</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_previous_due" value="1" <?= ($settings['invoice_show_previous_due'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Current / Total Remaining Due</strong>
                                                        <small class="text-muted">Print net total due including current credit sale</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_current_due" value="1" <?= ($settings['invoice_show_current_due'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Authorized Signature Line</strong>
                                                        <small class="text-muted">Include signoff underline at receipt end</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_signature" value="1" <?= ($settings['invoice_show_signature'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Show Sale Date &amp; Timestamp</strong>
                                                        <small class="text-muted">Print exact sale completion time</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="invoice_show_datetime" value="1" <?= ($settings['invoice_show_datetime'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Live Thermal Receipt Preview Right -->
                                        <div class="col-lg-5">
                                            <div class="text-center mb-2">
                                                <span class="badge bg-secondary-subtle text-secondary fw-semibold px-3 py-1 rounded-pill">
                                                    <i class="bi bi-eye"></i> Live Receipt Layout Preview
                                                </span>
                                            </div>
                                            <div class="receipt-preview-box text-center">
                                                <div class="fw-bold fs-6 text-dark" id="previewStoreName"><?= htmlspecialchars($settings['business_name'] ?? 'Abbas Wholesale') ?></div>
                                                <div class="small text-muted" id="previewStoreTagline"><?= htmlspecialchars($settings['business_tagline'] ?? 'Wholesale & Retail Store') ?></div>
                                                <div class="small text-muted" id="previewStorePhone"><?= htmlspecialchars($settings['business_phone'] ?? '0300-1234567') ?></div>
                                                <div class="receipt-divider"></div>
                                                <div class="d-flex justify-content-between small">
                                                    <span>INVOICE:</span>
                                                    <span class="fw-bold" id="previewInvNum"><?= htmlspecialchars($settings['invoice_prefix'] ?? 'INV-') ?>1001</span>
                                                </div>
                                                <div class="d-flex justify-content-between small">
                                                    <span>DATE:</span>
                                                    <span><?= date('d M Y h:i A') ?></span>
                                                </div>
                                                <div class="receipt-divider"></div>
                                                <div class="d-flex justify-content-between small fw-bold">
                                                    <span>ITEM</span>
                                                    <span>QTY</span>
                                                    <span>TOTAL</span>
                                                </div>
                                                <div class="receipt-divider"></div>
                                                <div class="d-flex justify-content-between small text-start">
                                                    <span>Sample Product A</span>
                                                    <span>2</span>
                                                    <span>Rs 800.00</span>
                                                </div>
                                                <div class="d-flex justify-content-between small text-start">
                                                    <span>Sample Product B</span>
                                                    <span>1</span>
                                                    <span>Rs 450.00</span>
                                                </div>
                                                <div class="receipt-divider"></div>
                                                <div class="d-flex justify-content-between fw-bold">
                                                    <span>GRAND TOTAL:</span>
                                                    <span>Rs 1,250.00</span>
                                                </div>
                                                <div class="d-flex justify-content-between small text-success fw-bold">
                                                    <span>STATUS:</span>
                                                    <span>PAID</span>
                                                </div>
                                                <div class="receipt-divider"></div>
                                                <div class="small text-muted mt-2" id="previewFooterText" style="font-size: 0.75rem;">
                                                    <?= htmlspecialchars($settings['invoice_footer_note'] ?? 'Thank you for shopping!') ?>
                                                </div>
                                                <div class="mt-3 text-muted" style="font-size: 0.7rem;">
                                                    --------------------------------<br>
                                                    Authorized Signature
                                                </div>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Invoice Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 3: CURRENCY & PRICING
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'currency' ? 'show active' : '' ?>" id="tab-pane-currency" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_currency">
                            <input type="hidden" name="current_tab" value="currency">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-cash-coin"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Currency &amp; Monetary Formatting</h3>
                                            <p class="settings-panel-subtitle">Configure currency symbol, decimal places, separators, and symbol placement.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Monetary</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        
                                        <div class="col-lg-8">
                                            <div class="row g-3">
                                                <div class="col-md-6">
                                                    <label class="form-label">Currency Symbol</label>
                                                    <input type="text" class="form-control" id="currSymbolInput" name="currency_symbol" value="<?= htmlspecialchars($settings['currency_symbol'] ?? 'Rs') ?>" required>
                                                    <div class="form-text">e.g. <code>Rs</code>, <code>PKR</code>, <code>$</code>, <code>AED</code>, <code>SAR</code></div>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Currency Code (ISO 4217)</label>
                                                    <input type="text" class="form-control" name="currency_code" value="<?= htmlspecialchars($settings['currency_code'] ?? 'PKR') ?>" maxlength="5" required>
                                                    <div class="form-text">Standard 3-letter code, e.g. <code>PKR</code>, <code>USD</code></div>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Symbol Position</label>
                                                    <select class="form-select" id="currPosSelect" name="currency_position">
                                                        <option value="left" <?= ($settings['currency_position'] ?? 'left') === 'left' ? 'selected' : '' ?>>Left of Amount (e.g. Rs 1,500)</option>
                                                        <option value="right" <?= ($settings['currency_position'] ?? 'left') === 'right' ? 'selected' : '' ?>>Right of Amount (e.g. 1,500 Rs)</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Decimal Places</label>
                                                    <select class="form-select" id="currDecSelect" name="currency_decimals">
                                                        <option value="2" <?= (int)($settings['currency_decimals'] ?? 2) === 2 ? 'selected' : '' ?>>2 Decimals (e.g. 1,500.00)</option>
                                                        <option value="0" <?= (int)($settings['currency_decimals'] ?? 2) === 0 ? 'selected' : '' ?>>0 Decimals (Whole Rupees: e.g. 1,500)</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Thousands Separator</label>
                                                    <select class="form-select" id="currThousSelect" name="thousand_separator">
                                                        <option value="," <?= ($settings['thousand_separator'] ?? ',') === ',' ? 'selected' : '' ?>>Comma ( 1,000,000 )</option>
                                                        <option value="." <?= ($settings['thousand_separator'] ?? ',') === '.' ? 'selected' : '' ?>>Dot ( 1.000.000 )</option>
                                                        <option value=" " <?= ($settings['thousand_separator'] ?? ',') === ' ' ? 'selected' : '' ?>>Space ( 1 000 000 )</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-6">
                                                    <label class="form-label">Decimal Separator</label>
                                                    <select class="form-select" id="currDecimalPtSelect" name="decimal_separator">
                                                        <option value="." <?= ($settings['decimal_separator'] ?? '.') === '.' ? 'selected' : '' ?>>Dot ( 0.50 )</option>
                                                        <option value="," <?= ($settings['decimal_separator'] ?? '.') === ',' ? 'selected' : '' ?>>Comma ( 0,50 )</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="col-lg-4">
                                            <div class="currency-preview-card">
                                                <div class="text-uppercase fw-bold text-muted small letter-spacing-1">Live Format Preview</div>
                                                <div class="currency-preview-val" id="currencyPreviewLive">
                                                    <?= formatCurrency(25450.75) ?>
                                                </div>
                                                <div class="small text-muted mt-2">
                                                    Example: Twenty-Five Thousand Four Hundred Fifty
                                                </div>
                                            </div>

                                            <div class="alert alert-info border-0 mt-3 p-3" style="border-radius: 12px; background: #f0fdf4; border: 1px solid #bbf7d0;">
                                                <div class="d-flex gap-2">
                                                    <i class="bi bi-info-circle-fill text-success fs-5 flex-shrink-0"></i>
                                                    <small class="text-dark">
                                                        Changes made here automatically update currency formatting across the POS cart, customer ledgers, and sales reports.
                                                    </small>
                                                </div>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Currency Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 4: APPEARANCE & THEME
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'appearance' ? 'show active' : '' ?>" id="tab-pane-appearance" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_appearance">
                            <input type="hidden" name="current_tab" value="appearance">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-palette-fill"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Appearance &amp; Theme</h3>
                                            <p class="settings-panel-subtitle">Tailor the visual interface theme, primary accent color, and navigation styles.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">User Interface</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        
                                        <!-- Theme Mode Radio Cards -->
                                        <div class="col-md-6">
                                            <label class="form-label d-block">Interface Color Mode</label>
                                            <div class="d-flex gap-3">
                                                <label class="flex-fill border rounded-3 p-3 d-flex align-items-center gap-3 cursor-pointer bg-light">
                                                    <input type="radio" name="app_theme" value="light" <?= ($settings['app_theme'] ?? 'light') === 'light' ? 'checked' : '' ?>>
                                                    <div>
                                                        <strong class="d-block text-dark"><i class="bi bi-sun text-warning me-1"></i> Clean Light Mode</strong>
                                                        <small class="text-muted">Standard high-contrast daylight theme</small>
                                                    </div>
                                                </label>
                                                <label class="flex-fill border rounded-3 p-3 d-flex align-items-center gap-3 cursor-pointer bg-light">
                                                    <input type="radio" name="app_theme" value="dark" <?= ($settings['app_theme'] ?? '') === 'dark' ? 'checked' : '' ?>>
                                                    <div>
                                                        <strong class="d-block text-dark"><i class="bi bi-moon-stars text-primary me-1"></i> Modern Dark Mode</strong>
                                                        <small class="text-muted">Low-glare night interface</small>
                                                    </div>
                                                </label>
                                            </div>
                                        </div>

                                        <!-- Primary Accent Color Picker -->
                                        <div class="col-md-6">
                                            <label class="form-label">Primary Brand Accent Color</label>
                                            <div class="d-flex align-items-center gap-3 mb-2">
                                                <input type="color" class="form-control form-control-color" id="primaryColorPicker" name="primary_color" value="<?= htmlspecialchars($settings['primary_color'] ?? '#4f46e5') ?>" style="width: 54px; height: 44px; padding: 4px; border-radius: 10px;">
                                                <input type="text" class="form-control" id="primaryColorText" value="<?= htmlspecialchars($settings['primary_color'] ?? '#4f46e5') ?>" style="max-width: 140px; font-family: monospace;">
                                            </div>
                                            <div class="d-flex align-items-center gap-2 mt-2">
                                                <span class="small text-muted me-1">Presets:</span>
                                                <span class="color-swatch" style="background:#4f46e5;" onclick="setColorSwatch('#4f46e5')"></span>
                                                <span class="color-swatch" style="background:#2563eb;" onclick="setColorSwatch('#2563eb')"></span>
                                                <span class="color-swatch" style="background:#059669;" onclick="setColorSwatch('#059669')"></span>
                                                <span class="color-swatch" style="background:#7c3aed;" onclick="setColorSwatch('#7c3aed')"></span>
                                                <span class="color-swatch" style="background:#ea580c;" onclick="setColorSwatch('#ea580c')"></span>
                                                <span class="color-swatch" style="background:#0f172a;" onclick="setColorSwatch('#0f172a')"></span>
                                            </div>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label">Navbar Layout Behavior</label>
                                            <select class="form-select" name="navbar_style">
                                                <option value="standard" <?= ($settings['navbar_style'] ?? 'standard') === 'standard' ? 'selected' : '' ?>>Sticky Top Navbar (Recommended)</option>
                                                <option value="compact" <?= ($settings['navbar_style'] ?? '') === 'compact' ? 'selected' : '' ?>>Compact Minimalist Navbar</option>
                                            </select>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label">Table Density</label>
                                            <div class="form-switch-card">
                                                <div>
                                                    <strong class="d-block text-dark">Compact High-Density Tables</strong>
                                                    <small class="text-muted">Reduces cell padding to show more rows per screen</small>
                                                </div>
                                                <div class="form-check form-switch m-0">
                                                    <input class="form-check-input" type="checkbox" name="compact_tables" value="1" <?= ($settings['compact_tables'] ?? '0') === '1' ? 'checked' : '' ?>>
                                                </div>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Appearance Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 5: INVENTORY SETTINGS
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'inventory' ? 'show active' : '' ?>" id="tab-pane-inventory" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_inventory">
                            <input type="hidden" name="current_tab" value="inventory">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-boxes"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Inventory &amp; Stock Settings</h3>
                                            <p class="settings-panel-subtitle">Thresholds, barcode lookup rules, image upload features, and catalog pagination.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Warehouse</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        <div class="col-md-6">
                                            <label class="form-label">Low Stock Alert Threshold (Units) <span class="text-danger">*</span></label>
                                            <input type="number" class="form-control" name="low_stock_threshold" value="<?= (int)($settings['low_stock_threshold'] ?? 5) ?>" min="1" required>
                                            <div class="form-text">Products with quantities at or below this number trigger alert badges.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Default Product Quantity for New Items</label>
                                            <input type="number" class="form-control" name="default_product_qty" value="<?= (int)($settings['default_product_qty'] ?? 10) ?>" min="0">
                                            <div class="form-text">Pre-filled quantity when opening the "+ Add Product" form.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Catalog Products Per Page</label>
                                            <select class="form-select" name="product_rows_per_page">
                                                <option value="10" <?= (int)($settings['product_rows_per_page'] ?? 25) === 10 ? 'selected' : '' ?>>10 items per page</option>
                                                <option value="25" <?= (int)($settings['product_rows_per_page'] ?? 25) === 25 ? 'selected' : '' ?>>25 items per page (Recommended)</option>
                                                <option value="50" <?= (int)($settings['product_rows_per_page'] ?? 25) === 50 ? 'selected' : '' ?>>50 items per page</option>
                                                <option value="100" <?= (int)($settings['product_rows_per_page'] ?? 25) === 100 ? 'selected' : '' ?>>100 items per page</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Inventory Feature Controls</label>
                                            <div class="d-flex flex-column gap-2">
                                                <div class="form-switch-card py-2">
                                                    <div>
                                                        <strong class="d-block text-dark small">Enable Low Stock Badges &amp; Banners</strong>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_low_stock_alerts" value="1" <?= ($settings['enable_low_stock_alerts'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card py-2">
                                                    <div>
                                                        <strong class="d-block text-dark small">Quick Barcode Scanner Search</strong>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_barcode_search" value="1" <?= ($settings['enable_barcode_search'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card py-2">
                                                    <div>
                                                        <strong class="d-block text-dark small">Product Image Upload Support</strong>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_product_image_upload" value="1" <?= ($settings['enable_product_image_upload'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Inventory Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 6: CUSTOMER & KHATA SETTINGS
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'customer' ? 'show active' : '' ?>" id="tab-pane-customer" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_customer">
                            <input type="hidden" name="current_tab" value="customer">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-people-fill"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Customer &amp; Khata Ledger Settings</h3>
                                            <p class="settings-panel-subtitle">Credit ledger rules, repayment intervals, payment terms, and partial settlement permissions.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Ledgers</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        <div class="col-md-6">
                                            <label class="form-label">Default Credit Payment Terms</label>
                                            <input type="text" class="form-control" name="default_payment_terms" value="<?= htmlspecialchars($settings['default_payment_terms'] ?? 'Net 30 Days') ?>" placeholder="e.g. Net 30 Days, Due on Receipt">
                                            <div class="form-text">Printed on credit invoices and customer balance statements.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Due Payment Reminder Notice (Days)</label>
                                            <input type="number" class="form-control" name="due_reminder_days" value="<?= (int)($settings['due_reminder_days'] ?? 7) ?>" min="1">
                                            <div class="form-text">Highlight customer accounts as due X days ahead of payment deadline.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Default Checkout Payment Method</label>
                                            <select class="form-select" name="default_payment_method">
                                                <option value="cash" <?= ($settings['default_payment_method'] ?? 'cash') === 'cash' ? 'selected' : '' ?>>Cash Payment</option>
                                                <option value="credit" <?= ($settings['default_payment_method'] ?? '') === 'credit' ? 'selected' : '' ?>>Customer Khata / Credit</option>
                                                <option value="bank" <?= ($settings['default_payment_method'] ?? '') === 'bank' ? 'selected' : '' ?>>Bank Transfer</option>
                                                <option value="jazzcash" <?= ($settings['default_payment_method'] ?? '') === 'jazzcash' ? 'selected' : '' ?>>JazzCash / EasyPaisa</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Khata Ledger Date Format</label>
                                            <select class="form-select" name="khata_date_format">
                                                <option value="d M Y" <?= ($settings['khata_date_format'] ?? 'd M Y') === 'd M Y' ? 'selected' : '' ?>>19 Sep 2026 (d M Y)</option>
                                                <option value="Y-m-d" <?= ($settings['khata_date_format'] ?? '') === 'Y-m-d' ? 'selected' : '' ?>>2026-09-19 (ISO Y-m-d)</option>
                                                <option value="d/m/Y" <?= ($settings['khata_date_format'] ?? '') === 'd/m/Y' ? 'selected' : '' ?>>19/09/2026 (d/m/Y)</option>
                                            </select>
                                        </div>

                                        <div class="col-12">
                                            <div class="d-flex flex-column gap-2">
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Allow Customer Credit / Khata System</strong>
                                                        <small class="text-muted">Enables adding customer balances and processing credit checkout sales</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_customer_credit" value="1" <?= ($settings['enable_customer_credit'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Enable Partial Khata Repayments</strong>
                                                        <small class="text-muted">Allow customers to pay installments against their total balance</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_partial_payment" value="1" <?= ($settings['enable_partial_payment'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Enable Product Returns &amp; Ledger Deductions</strong>
                                                        <small class="text-muted">Allow processing customer product returns and crediting customer ledger balance</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_product_returns" value="1" <?= ($settings['enable_product_returns'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Customer &amp; Khata Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 7: DATE & TIME SETTINGS
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'datetime' ? 'show active' : '' ?>" id="tab-pane-datetime" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_datetime">
                            <input type="hidden" name="current_tab" value="datetime">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-clock-history"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Date &amp; Time Settings</h3>
                                            <p class="settings-panel-subtitle">Timezone synchronization, date display styling, and calendar start day.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Regional</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        
                                        <div class="col-md-6">
                                            <label class="form-label">Application Timezone <span class="text-danger">*</span></label>
                                            <select class="form-select" name="app_timezone">
                                                <option value="Asia/Karachi" <?= ($settings['app_timezone'] ?? 'Asia/Karachi') === 'Asia/Karachi' ? 'selected' : '' ?>>Asia/Karachi (Pakistan Standard Time, UTC+5)</option>
                                                <option value="Asia/Dubai" <?= ($settings['app_timezone'] ?? '') === 'Asia/Dubai' ? 'selected' : '' ?>>Asia/Dubai (Gulf Standard Time, UTC+4)</option>
                                                <option value="Asia/Riyadh" <?= ($settings['app_timezone'] ?? '') === 'Asia/Riyadh' ? 'selected' : '' ?>>Asia/Riyadh (Saudi Arabia, UTC+3)</option>
                                                <option value="UTC" <?= ($settings['app_timezone'] ?? '') === 'UTC' ? 'selected' : '' ?>>UTC (Coordinated Universal Time)</option>
                                                <option value="Europe/London" <?= ($settings['app_timezone'] ?? '') === 'Europe/London' ? 'selected' : '' ?>>Europe/London (GMT/BST)</option>
                                                <option value="America/New_York" <?= ($settings['app_timezone'] ?? '') === 'America/New_York' ? 'selected' : '' ?>>America/New York (EST/EDT)</option>
                                            </select>
                                            <div class="form-text">Synchronizes PHP dates and MySQL timestamps.</div>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label">Date Display Format</label>
                                            <select class="form-select" name="date_format">
                                                <option value="d M Y" <?= ($settings['date_format'] ?? 'd M Y') === 'd M Y' ? 'selected' : '' ?>><?= date('d M Y') ?> (d M Y - Recommended)</option>
                                                <option value="Y-m-d" <?= ($settings['date_format'] ?? '') === 'Y-m-d' ? 'selected' : '' ?>><?= date('Y-m-d') ?> (Y-m-d)</option>
                                                <option value="d/m/Y" <?= ($settings['date_format'] ?? '') === 'd/m/Y' ? 'selected' : '' ?>><?= date('d/m/Y') ?> (d/m/Y)</option>
                                                <option value="m/d/Y" <?= ($settings['date_format'] ?? '') === 'm/d/Y' ? 'selected' : '' ?>><?= date('m/d/Y') ?> (m/d/Y)</option>
                                            </select>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label">Time Display Format</label>
                                            <select class="form-select" name="time_format">
                                                <option value="h:i A" <?= ($settings['time_format'] ?? 'h:i A') === 'h:i A' ? 'selected' : '' ?>><?= date('h:i A') ?> (12-Hour AM/PM)</option>
                                                <option value="H:i" <?= ($settings['time_format'] ?? '') === 'H:i' ? 'selected' : '' ?>><?= date('H:i') ?> (24-Hour Military)</option>
                                            </select>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label">First Day of the Week</label>
                                            <select class="form-select" name="first_day_of_week">
                                                <option value="1" <?= ($settings['first_day_of_week'] ?? '1') === '1' ? 'selected' : '' ?>>Monday</option>
                                                <option value="0" <?= ($settings['first_day_of_week'] ?? '') === '0' ? 'selected' : '' ?>>Sunday</option>
                                            </select>
                                        </div>

                                        <div class="col-12">
                                            <div class="p-3 bg-light rounded-3 border d-flex align-items-center justify-content-between">
                                                <div>
                                                    <span class="text-muted small d-block">Current Server System Time:</span>
                                                    <strong class="text-dark fs-5 font-monospace"><?= date('l, d F Y - h:i:s A') ?></strong>
                                                </div>
                                                <span class="badge bg-primary px-3 py-2 rounded-pill font-monospace"><?= date_default_timezone_get() ?></span>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Date &amp; Time Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 8: NOTIFICATION SETTINGS
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'notifications' ? 'show active' : '' ?>" id="tab-pane-notifications" role="tabpanel">
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_notifications">
                            <input type="hidden" name="current_tab" value="notifications">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-bell-fill"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Notification &amp; Alert Settings</h3>
                                            <p class="settings-panel-subtitle">Configure alerts for low inventory, out-of-stock items, overdue customer balances, and large transactions.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">System Alerts</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        
                                        <div class="col-12">
                                            <div class="d-flex flex-column gap-3">
                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Low Stock Inventory Alert</strong>
                                                        <small class="text-muted">Display warnings when any product falls to or below threshold</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="notify_low_stock" value="1" <?= ($settings['notify_low_stock'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>

                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Out-of-Stock Immediate Warning</strong>
                                                        <small class="text-muted">Alert cashiers when an item has reached 0 quantity</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="notify_out_of_stock" value="1" <?= ($settings['notify_out_of_stock'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>

                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Customer Khata Due Payment Reminders</strong>
                                                        <small class="text-muted">Highlight customers who have exceeded the payment terms window</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="notify_customer_due" value="1" <?= ($settings['notify_customer_due'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>

                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Large Transaction Alert</strong>
                                                        <small class="text-muted">Flag exceptionally high transaction amounts for manager verification</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="notify_large_transaction" value="1" <?= ($settings['notify_large_transaction'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>

                                                <div class="form-switch-card">
                                                    <div>
                                                        <strong class="d-block text-dark">Enable Global System Top Banner Alerts</strong>
                                                        <small class="text-muted">Display critical notices at the top of all administration pages</small>
                                                    </div>
                                                    <div class="form-check form-switch m-0">
                                                        <input class="form-check-input" type="checkbox" name="enable_system_alerts" value="1" <?= ($settings['enable_system_alerts'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="col-md-6">
                                            <label class="form-label">Large Transaction Threshold Amount (Rs)</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-light"><?= htmlspecialchars($settings['currency_symbol'] ?? 'Rs') ?></span>
                                                <input type="number" class="form-control" name="large_transaction_amount" value="<?= (float)($settings['large_transaction_amount'] ?? 50000) ?>" min="1000" step="1000">
                                            </div>
                                            <div class="form-text">Single sales exceeding this value trigger alert notification.</div>
                                        </div>

                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-check2-circle"></i> Save Notification Settings
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <!-- ==========================================
                         TAB 9: SECURITY & PASSWORD
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'security' ? 'show active' : '' ?>" id="tab-pane-security" role="tabpanel">
                        
                        <!-- 1. Session & Access Policy Form -->
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="save_security">
                            <input type="hidden" name="current_tab" value="security">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon">
                                            <i class="bi bi-shield-lock-fill"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Security &amp; Session Management</h3>
                                            <p class="settings-panel-subtitle">Session lifetime controls, login rate limiting, and password complexity requirements.</p>
                                        </div>
                                    </div>
                                    <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Access Security</span>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-4">
                                        <div class="col-md-6">
                                            <label class="form-label">Session Inactivity Timeout (Minutes)</label>
                                            <input type="number" class="form-control" name="session_timeout_minutes" value="<?= (int)($settings['session_timeout_minutes'] ?? 60) ?>" min="5" max="1440">
                                            <div class="form-text">Automatically log out idle terminals after this duration.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label">Max Failed Login Attempts</label>
                                            <input type="number" class="form-control" name="max_login_attempts" value="<?= (int)($settings['max_login_attempts'] ?? 5) ?>" min="3" max="20">
                                            <div class="form-text">Temporary lockout threshold to prevent brute force attacks.</div>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-switch-card">
                                                <div>
                                                    <strong class="d-block text-dark">Enforce Strong Passwords</strong>
                                                    <small class="text-muted">Requires at least 8 characters containing letters and numbers</small>
                                                </div>
                                                <div class="form-check form-switch m-0">
                                                    <input class="form-check-input" type="checkbox" name="require_strong_password" value="1" <?= ($settings['require_strong_password'] ?? '1') === '1' ? 'checked' : '' ?>>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn-save-settings">
                                        <i class="bi bi-shield-check"></i> Save Security Preferences
                                    </button>
                                </div>
                            </div>
                        </form>

                        <!-- 2. Admin Password Change Form -->
                        <form method="POST" action="save_settings.php">
                            <input type="hidden" name="action" value="change_password">
                            <input type="hidden" name="current_tab" value="security">
                            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                            <div class="settings-panel-card">
                                <div class="settings-panel-header">
                                    <div class="settings-panel-title-wrap">
                                        <div class="settings-panel-icon" style="background: #eff6ff; color: #2563eb;">
                                            <i class="bi bi-key-fill"></i>
                                        </div>
                                        <div>
                                            <h3 class="settings-panel-title">Change Administrator Password</h3>
                                            <p class="settings-panel-subtitle">Update your master admin account password securely using salted cryptographic hashing.</p>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-panel-body">
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <label class="form-label">Current Password <span class="text-danger">*</span></label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" id="currPwdInput" name="current_password" required>
                                                <button class="btn btn-outline-secondary" type="button" onclick="togglePwdVisibility('currPwdInput')"><i class="bi bi-eye"></i></button>
                                            </div>
                                            <div class="form-text">Default is <code>admin123</code> if never changed.</div>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">New Password <span class="text-danger">*</span></label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" id="newPwdInput" name="new_password" minlength="6" required>
                                                <button class="btn btn-outline-secondary" type="button" onclick="togglePwdVisibility('newPwdInput')"><i class="bi bi-eye"></i></button>
                                            </div>
                                            <div class="form-text">Minimum 6 characters.</div>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label">Confirm New Password <span class="text-danger">*</span></label>
                                            <div class="input-group">
                                                <input type="password" class="form-control" id="confirmPwdInput" name="confirm_password" minlength="6" required>
                                                <button class="btn btn-outline-secondary" type="button" onclick="togglePwdVisibility('confirmPwdInput')"><i class="bi bi-eye"></i></button>
                                            </div>
                                            <div class="form-text">Re-enter identical password.</div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-panel-footer">
                                    <button type="submit" class="btn btn-primary px-4 py-2 rounded-3 fw-bold d-inline-flex align-items-center gap-2">
                                        <i class="bi bi-lock-fill"></i> Update Admin Password
                                    </button>
                                </div>
                            </div>
                        </form>

                    </div>

                    <!-- ==========================================
                         TAB 10: BACKUP & RESTORE
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'backup' ? 'show active' : '' ?>" id="tab-pane-backup" role="tabpanel">
                        <div class="settings-panel-card">
                            <div class="settings-panel-header">
                                <div class="settings-panel-title-wrap">
                                    <div class="settings-panel-icon" style="background: #eff6ff; color: #2563eb;">
                                        <i class="bi bi-database-fill-gear"></i>
                                    </div>
                                    <div>
                                        <h3 class="settings-panel-title">Database Management &amp; Disaster Recovery</h3>
                                        <p class="settings-panel-subtitle">Export complete database backups or restore from an existing SQL backup file.</p>
                                    </div>
                                </div>
                                <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 rounded-pill fw-semibold">
                                    <i class="bi bi-circle-fill me-1" style="font-size: 0.5rem; vertical-align: middle;"></i> Database Connected
                                </span>
                            </div>

                            <div class="settings-panel-body">
                                
                                <!-- Live DB Overview Strip -->
                                <div class="db-info-strip">
                                    <div class="db-info-item">
                                        <span class="db-info-label">Active Database</span>
                                        <span class="db-info-value" style="color: var(--settings-primary); font-family: monospace;">
                                            <i class="bi bi-hdd me-1"></i> <?= htmlspecialchars($db_name) ?>
                                        </span>
                                    </div>
                                    <div class="db-info-item">
                                        <span class="db-info-label">Total Tables</span>
                                        <span class="db-info-value">
                                            <?= number_format($db_tables_count) ?> Tables
                                        </span>
                                    </div>
                                    <div class="db-info-item">
                                        <span class="db-info-label">Total Records</span>
                                        <span class="db-info-value">
                                            <?= number_format($db_records_count) ?> Rows
                                        </span>
                                    </div>
                                    <div class="db-info-item">
                                        <span class="db-info-label">Estimated Size</span>
                                        <span class="db-info-value" style="color: #059669;">
                                            <?= round($db_size_bytes / 1024, 1) ?> KB
                                        </span>
                                    </div>
                                </div>

                                <!-- Action Buttons Grid -->
                                <div class="action-cards-grid mb-4">
                                    
                                    <!-- Backup Box -->
                                    <div class="action-box backup-box">
                                        <div class="action-box-top">
                                            <div class="action-box-icon">
                                                <i class="bi bi-database-down"></i>
                                            </div>
                                            <h4 class="action-box-title">Backup Database</h4>
                                            <p class="action-box-desc">
                                                Generate a complete snapshot of all inventory products, sales, customers, and khata records as a downloadable <code>.sql</code> file.
                                            </p>
                                        </div>
                                        <div>
                                            <a href="settings.php?action=backup" class="btn-backup" id="btnBackupDb">
                                                <i class="bi bi-download"></i> Backup Database
                                            </a>
                                            <div class="text-center mt-2" style="font-size: 0.775rem; color: #64748b;">
                                                File: <code><?= htmlspecialchars($db_name) ?>_backup_<?= date('Y-m-d') ?>.sql</code>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Restore Box -->
                                    <div class="action-box restore-box">
                                        <div class="action-box-top">
                                            <div class="action-box-icon">
                                                <i class="bi bi-arrow-counterclockwise"></i>
                                            </div>
                                            <h4 class="action-box-title">Restore Database</h4>
                                            <p class="action-box-desc">
                                                Restore your database from an existing <code>.sql</code> file. You will be prompted with a confirmation dialog before current records are modified.
                                            </p>
                                        </div>
                                        <div>
                                            <form id="restoreForm" method="POST" action="settings.php" enctype="multipart/form-data">
                                                <input type="hidden" name="action" value="restore">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <input type="file" id="restoreFileInput" name="backup_file" accept=".sql" style="display: none;">
                                                <button type="button" class="btn-restore" id="btnSelectRestoreFile">
                                                    <i class="bi bi-upload"></i> Restore Database
                                                </button>
                                            </form>
                                            <div class="text-center mt-2" style="font-size: 0.775rem; color: #64748b;">
                                                Accepts valid <code>.sql</code> backup files only
                                            </div>
                                        </div>
                                    </div>

                                </div>

                                <!-- Backup History Table -->
                                <div class="mt-4">
                                    <div class="d-flex align-items-center justify-content-between mb-3">
                                        <h5 class="fw-bold text-dark m-0 fs-6">
                                            <i class="bi bi-clock-history me-1 text-primary"></i> Recent Backup History
                                        </h5>
                                        <span class="text-muted small">Showing last <?= count($backup_history) ?> operations</span>
                                    </div>

                                    <?php if (!empty($backup_history)): ?>
                                        <div class="table-responsive rounded-3 border">
                                            <table class="table table-hover align-middle mb-0" style="font-size: 0.875rem;">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Timestamp</th>
                                                        <th>Backup Filename</th>
                                                        <th>File Size</th>
                                                        <th>Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($backup_history as $bh): ?>
                                                        <tr>
                                                            <td class="text-muted"><?= formatDateTimeCustom($bh['created_at']) ?></td>
                                                            <td class="font-monospace fw-semibold text-dark"><?= htmlspecialchars($bh['filename']) ?></td>
                                                            <td><?= round($bh['filesize'] / 1024, 1) ?> KB</td>
                                                            <td>
                                                                <?php if ($bh['status'] === 'Success'): ?>
                                                                    <span class="badge bg-success-subtle text-success px-2 py-1 rounded-pill">Success</span>
                                                                <?php elseif ($bh['status'] === 'Restored'): ?>
                                                                    <span class="badge bg-warning-subtle text-warning px-2 py-1 rounded-pill">Restored</span>
                                                                <?php else: ?>
                                                                    <span class="badge bg-secondary-subtle text-secondary px-2 py-1 rounded-pill"><?= htmlspecialchars($bh['status']) ?></span>
                                                                <?php endif; ?>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="p-3 bg-light rounded-3 text-center text-muted small">
                                            No backup history recorded yet. Click "Backup Database" to generate your first backup.
                                        </div>
                                    <?php endif; ?>
                                </div>

                            </div>
                        </div>
                    </div>

                    <!-- ==========================================
                         TAB 11: ACTIVITY LOGS
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'logs' ? 'show active' : '' ?>" id="tab-pane-logs" role="tabpanel">
                        <div class="settings-panel-card">
                            <div class="settings-panel-header">
                                <div class="settings-panel-title-wrap">
                                    <div class="settings-panel-icon">
                                        <i class="bi bi-journal-text"></i>
                                    </div>
                                    <div>
                                        <h3 class="settings-panel-title">Activity &amp; Audit Logs</h3>
                                        <p class="settings-panel-subtitle">Comprehensive tracking of system actions, settings modifications, and database operations.</p>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-outline-danger btn-sm px-3 rounded-pill fw-bold d-inline-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#clearLogsModal">
                                    <i class="bi bi-trash3"></i> Clear Logs
                                </button>
                            </div>

                            <div class="settings-panel-body">
                                
                                <!-- Search Filter Bar -->
                                <form method="GET" action="settings.php" class="mb-3">
                                    <input type="hidden" name="tab" value="logs">
                                    <div class="input-group">
                                        <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                                        <input type="text" class="form-control" name="log_search" value="<?= htmlspecialchars($log_search) ?>" placeholder="Search logs by action, description, user, or IP address...">
                                        <button class="btn btn-primary px-3" type="submit">Search</button>
                                        <?php if (!empty($log_search)): ?>
                                            <a href="settings.php?tab=logs" class="btn btn-outline-secondary">Reset</a>
                                        <?php endif; ?>
                                    </div>
                                </form>

                                <!-- Logs Table -->
                                <?php if (!empty($activity_logs)): ?>
                                    <div class="table-responsive rounded-3 border mb-3">
                                        <table class="table table-hover align-middle mb-0" style="font-size: 0.875rem;">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Date &amp; Time</th>
                                                    <th>User</th>
                                                    <th>Action</th>
                                                    <th>Details</th>
                                                    <th>IP Address</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($activity_logs as $log): ?>
                                                    <tr>
                                                        <td class="text-muted" style="white-space: nowrap;"><?= formatDateTimeCustom($log['created_at']) ?></td>
                                                        <td>
                                                            <span class="badge bg-secondary-subtle text-secondary px-2 py-1 rounded-pill fw-semibold">
                                                                <i class="bi bi-person-fill me-1"></i><?= htmlspecialchars($log['user']) ?>
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <span class="badge bg-primary-subtle text-primary px-2 py-1 rounded-pill fw-bold">
                                                                <?= htmlspecialchars($log['action']) ?>
                                                            </span>
                                                        </td>
                                                        <td class="text-dark"><?= htmlspecialchars($log['details']) ?></td>
                                                        <td class="font-monospace small text-muted"><?= htmlspecialchars($log['ip_address']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>

                                    <!-- Pagination Controls -->
                                    <?php if ($log_pages > 1): ?>
                                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                                            <small class="text-muted">
                                                Showing page <?= $log_page ?> of <?= $log_pages ?> (Total <?= $log_total ?> logs)
                                            </small>
                                            <nav>
                                                <ul class="pagination pagination-sm m-0">
                                                    <li class="page-item <?= $log_page <= 1 ? 'disabled' : '' ?>">
                                                        <a class="page-link" href="settings.php?tab=logs&log_page=<?= $log_page - 1 ?>&log_search=<?= urlencode($log_search) ?>">Previous</a>
                                                    </li>
                                                    <?php for ($p = max(1, $log_page - 2); $p <= min($log_pages, $log_page + 2); $p++): ?>
                                                        <li class="page-item <?= $p === $log_page ? 'active' : '' ?>">
                                                            <a class="page-link" href="settings.php?tab=logs&log_page=<?= $p ?>&log_search=<?= urlencode($log_search) ?>"><?= $p ?></a>
                                                        </li>
                                                    <?php endfor; ?>
                                                    <li class="page-item <?= $log_page >= $log_pages ? 'disabled' : '' ?>">
                                                        <a class="page-link" href="settings.php?tab=logs&log_page=<?= $log_page + 1 ?>&log_search=<?= urlencode($log_search) ?>">Next</a>
                                                    </li>
                                                </ul>
                                            </nav>
                                        </div>
                                    <?php endif; ?>

                                <?php else: ?>
                                    <div class="p-4 bg-light rounded-3 text-center text-muted">
                                        <i class="bi bi-inbox fs-3 d-block mb-1"></i>
                                        No activity logs found.
                                    </div>
                                <?php endif; ?>

                            </div>
                        </div>
                    </div>

                    <!-- ==========================================
                         TAB 12: SYSTEM INFORMATION
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'system' ? 'show active' : '' ?>" id="tab-pane-system" role="tabpanel">
                        <div class="settings-panel-card">
                            <div class="settings-panel-header">
                                <div class="settings-panel-title-wrap">
                                    <div class="settings-panel-icon">
                                        <i class="bi bi-info-circle-fill"></i>
                                    </div>
                                    <div>
                                        <h3 class="settings-panel-title">System Environment &amp; Server Diagnostics</h3>
                                        <p class="settings-panel-subtitle">Runtime specifications, PHP configurations, database version, and directory permissions.</p>
                                    </div>
                                </div>
                                <span class="badge bg-primary-subtle text-primary fw-semibold px-3 py-2 rounded-pill">Diagnostics</span>
                            </div>

                            <div class="settings-panel-body">
                                
                                <div class="diag-grid mb-4">
                                    <div class="diag-box">
                                        <div class="diag-box-label">Application</div>
                                        <div class="diag-box-value"><?= htmlspecialchars($settings['business_name'] ?? 'Abbas Wholesale') ?> <span class="badge bg-primary text-white ms-1" style="font-size: 0.65rem;">v1.0</span></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">PHP Runtime</div>
                                        <div class="diag-box-value font-monospace"><?= htmlspecialchars($php_version) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Database Server</div>
                                        <div class="diag-box-value font-monospace"><?= htmlspecialchars($mysql_version) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Web Server</div>
                                        <div class="diag-box-value"><?= htmlspecialchars(substr($server_software, 0, 30)) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Active Database</div>
                                        <div class="diag-box-value font-monospace" style="color: var(--settings-primary);"><?= htmlspecialchars($db_name) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Database Tables</div>
                                        <div class="diag-box-value"><?= number_format($db_tables_count) ?> Tables</div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Total Records</div>
                                        <div class="diag-box-value"><?= number_format($db_records_count) ?> Rows</div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Database Size</div>
                                        <div class="diag-box-value"><?= round($db_size_bytes / 1024, 1) ?> KB</div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Upload Max Filesize</div>
                                        <div class="diag-box-value font-monospace"><?= htmlspecialchars($upload_max_size) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Post Max Size</div>
                                        <div class="diag-box-value font-monospace"><?= htmlspecialchars($post_max_size) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Memory Limit</div>
                                        <div class="diag-box-value font-monospace"><?= htmlspecialchars($memory_limit) ?></div>
                                    </div>
                                    <div class="diag-box">
                                        <div class="diag-box-label">Max Execution Time</div>
                                        <div class="diag-box-value font-monospace"><?= htmlspecialchars($max_exec_time) ?></div>
                                    </div>
                                </div>

                                <h6 class="fw-bold text-dark mb-3"><i class="bi bi-folder-check me-1 text-primary"></i> Directory Permission Status</h6>
                                <div class="table-responsive rounded-3 border">
                                    <table class="table table-hover align-middle mb-0" style="font-size: 0.875rem;">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Directory Path</th>
                                                <th>Description</th>
                                                <th>Writable</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php
                                            $dirs = [
                                                ['path' => __DIR__, 'desc' => 'Application Root Directory'],
                                                ['path' => __DIR__ . '/uploads', 'desc' => 'Product Images & Media'],
                                            ];
                                            foreach ($dirs as $d):
                                                $exists = file_exists($d['path']);
                                                $writable = $exists && is_writable($d['path']);
                                            ?>
                                                <tr>
                                                    <td class="font-monospace text-dark"><?= htmlspecialchars($d['path']) ?></td>
                                                    <td class="text-muted"><?= htmlspecialchars($d['desc']) ?></td>
                                                    <td><?= $writable ? '<span class="text-success fw-bold">Yes</span>' : '<span class="text-danger fw-bold">No</span>' ?></td>
                                                    <td>
                                                        <?php if ($writable): ?>
                                                            <span class="badge bg-success-subtle text-success px-2 py-1 rounded-pill">Ready</span>
                                                        <?php else: ?>
                                                            <span class="badge bg-warning-subtle text-warning px-2 py-1 rounded-pill">Check Permissions</span>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>

                            </div>
                        </div>
                    </div>

                    <!-- ==========================================
                         TAB 13: MAINTENANCE & RESET
                         ========================================== -->
                    <div class="tab-pane fade <?= $active_tab === 'maintenance' ? 'show active' : '' ?>" id="tab-pane-maintenance" role="tabpanel">
                        
                        <!-- 1. System Maintenance Tools -->
                        <div class="settings-panel-card mb-4">
                            <div class="settings-panel-header">
                                <div class="settings-panel-title-wrap">
                                    <div class="settings-panel-icon">
                                        <i class="bi bi-tools"></i>
                                    </div>
                                    <div>
                                        <h3 class="settings-panel-title">System Maintenance Tools</h3>
                                        <p class="settings-panel-subtitle">Optimize cache performance, recalculate metrics, and inspect table integrity.</p>
                                    </div>
                                </div>
                            </div>

                            <div class="settings-panel-body">
                                <div class="row g-3">
                                    <div class="col-md-6">
                                        <div class="p-3 border rounded-3 bg-light d-flex flex-column justify-content-between h-100">
                                            <div>
                                                <h6 class="fw-bold text-dark mb-1"><i class="bi bi-lightning-charge-fill text-warning me-1"></i> Flush Application Cache</h6>
                                                <p class="text-muted small mb-3">Clears OPcache and memory buffers to ensure newly saved configurations take effect immediately.</p>
                                            </div>
                                            <form method="POST" action="save_settings.php">
                                                <input type="hidden" name="action" value="maintenance_action">
                                                <input type="hidden" name="maintenance_type" value="clear_cache">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <button type="submit" class="btn btn-outline-primary btn-sm px-3 rounded-pill fw-bold">
                                                    <i class="bi bi-arrow-clockwise"></i> Clear Cache Now
                                                </button>
                                            </form>
                                        </div>
                                    </div>

                                    <div class="col-md-6">
                                        <div class="p-3 border rounded-3 bg-light d-flex flex-column justify-content-between h-100">
                                            <div>
                                                <h6 class="fw-bold text-dark mb-1"><i class="bi bi-calculator-fill text-primary me-1"></i> Recalculate Transaction Balances</h6>
                                                <p class="text-muted small mb-3">Verifies profit calculations and cross-checks customer credit ledgers for data integrity.</p>
                                            </div>
                                            <form method="POST" action="save_settings.php">
                                                <input type="hidden" name="action" value="maintenance_action">
                                                <input type="hidden" name="maintenance_type" value="recalc_stats">
                                                <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
                                                <button type="submit" class="btn btn-outline-primary btn-sm px-3 rounded-pill fw-bold">
                                                    <i class="bi bi-check-all"></i> Recalculate &amp; Verify
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <!-- Database Table Status Diagnostic -->
                                <h6 class="fw-bold text-dark mt-4 mb-3"><i class="bi bi-table me-1 text-primary"></i> Database Tables Status</h6>
                                <div class="table-responsive rounded-3 border">
                                    <table class="table table-hover align-middle mb-0" style="font-size: 0.85rem;">
                                        <thead class="table-light">
                                            <tr>
                                                <th>Table Name</th>
                                                <th>Engine</th>
                                                <th>Collation</th>
                                                <th>Row Count</th>
                                                <th>Data Size</th>
                                                <th>Status</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($tables_info as $ti): ?>
                                                <tr>
                                                    <td class="font-monospace fw-semibold text-dark"><?= htmlspecialchars($ti['name']) ?></td>
                                                    <td><?= htmlspecialchars($ti['engine']) ?></td>
                                                    <td class="small text-muted"><?= htmlspecialchars($ti['collation']) ?></td>
                                                    <td class="fw-bold"><?= number_format($ti['rows']) ?></td>
                                                    <td><?= round($ti['size'] / 1024, 1) ?> KB</td>
                                                    <td><span class="badge bg-success-subtle text-success px-2 py-1 rounded-pill">Healthy</span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>

                            </div>
                        </div>

                        <!-- 2. Danger Zone: Reset Settings -->
                        <div class="settings-panel-card border-danger-subtle">
                            <div class="settings-panel-header bg-danger-subtle border-danger-subtle">
                                <div class="settings-panel-title-wrap">
                                    <div class="settings-panel-icon" style="background: #fee2e2; color: #dc2626;">
                                        <i class="bi bi-arrow-counterclockwise"></i>
                                    </div>
                                    <div>
                                        <h3 class="settings-panel-title text-danger">Reset Settings to Factory Defaults</h3>
                                        <p class="settings-panel-subtitle">Restore initial default configuration preferences without altering your business records.</p>
                                    </div>
                                </div>
                            </div>

                            <div class="settings-panel-body">
                                <div class="alert alert-warning border-0 p-3 mb-3" style="border-radius: 12px; background: #fffbeb; border: 1px solid #fde68a;">
                                    <div class="d-flex gap-2">
                                        <i class="bi bi-shield-check text-success fs-5 flex-shrink-0"></i>
                                        <div class="text-dark small">
                                            <strong>Safe Reset Guarantee:</strong> Resetting only restores default configuration preferences (such as store name, invoice prefix, currency symbol). It will <strong>NEVER</strong> delete or modify your inventory products, sales history, customer records, or khata balances.
                                        </div>
                                    </div>
                                </div>

                                <div class="row g-3 align-items-center">
                                    <div class="col-md-7">
                                        <label class="form-label">Select Reset Scope</label>
                                        <select class="form-select" id="resetScopeSelect">
                                            <option value="all">All Settings (Complete Factory Reset)</option>
                                            <option value="business">Business Information Only</option>
                                            <option value="invoice">Invoice &amp; Receipt Settings Only</option>
                                            <option value="currency">Currency Settings Only</option>
                                            <option value="appearance">Appearance &amp; Theme Only</option>
                                            <option value="inventory">Inventory Rules Only</option>
                                            <option value="customer">Customer &amp; Khata Settings Only</option>
                                            <option value="datetime">Date &amp; Time Only</option>
                                            <option value="notifications">Notification Preferences Only</option>
                                            <option value="security">Security Policies Only</option>
                                        </select>
                                    </div>
                                    <div class="col-md-5 pt-md-4">
                                        <button type="button" class="btn btn-danger w-100 py-2 rounded-3 fw-bold d-inline-flex align-items-center justify-content-center gap-2" data-bs-toggle="modal" data-bs-target="#resetSettingsModal">
                                            <i class="bi bi-exclamation-octagon"></i> Reset Settings
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>

                </div>
            </div>

        </div>

    </main>

    <!-- ==========================================
         MODAL 1: CONFIRM RESTORE DATABASE
         ========================================== -->
    <div class="modal fade" id="restoreConfirmModal" tabindex="-1" aria-labelledby="restoreModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-warning-subtle">
                    <h5 class="modal-title fw-bold text-dark fs-6" id="restoreModalLabel">
                        <i class="bi bi-exclamation-triangle-fill text-warning me-2"></i> Confirm Database Restoration
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-secondary small mb-2 fw-semibold">Selected SQL Backup File:</p>
                    <div class="p-3 bg-light rounded-3 border mb-3 d-flex align-items-center gap-2 font-monospace">
                        <i class="bi bi-file-earmark-code text-primary fs-4"></i>
                        <div class="text-truncate">
                            <strong id="modalFileName" class="d-block text-dark">backup.sql</strong>
                            <small id="modalFileSize" class="text-muted">0 KB</small>
                        </div>
                    </div>
                    <div class="alert alert-danger border-0 p-3 mb-0" style="border-radius: 12px; background: #fef2f2; border: 1px solid #fecaca;">
                        <small class="text-danger fw-bold d-block mb-1"><i class="bi bi-shield-exclamation"></i> Warning: Overwrite Notice</small>
                        <small class="text-dark">
                            Restoring will replace existing database records with the contents of this backup file. Are you sure you want to proceed?
                        </small>
                    </div>
                    <div id="restoreLoadingIndicator" class="mt-3 text-center d-none">
                        <div class="spinner-border spinner-border-sm text-danger me-2" role="status"></div>
                        <span class="text-danger fw-bold small">Restoring database... Please wait and do not refresh.</span>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary btn-sm px-3 rounded-pill" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-danger btn-sm px-4 rounded-pill fw-bold" id="btnConfirmRestoreSubmit">
                        <i class="bi bi-arrow-counterclockwise"></i> Yes, Restore Database
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ==========================================
         MODAL 2: CONFIRM RESET SETTINGS
         ========================================== -->
    <div class="modal fade" id="resetSettingsModal" tabindex="-1" aria-labelledby="resetModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="save_settings.php">
                    <input type="hidden" name="action" value="reset_settings">
                    <input type="hidden" name="reset_scope" id="modalResetScope" value="all">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                    <div class="modal-header bg-danger-subtle">
                        <h5 class="modal-title fw-bold text-danger fs-6" id="resetModalLabel">
                            <i class="bi bi-exclamation-diamond-fill me-2"></i> Confirm Settings Reset
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark small mb-3">
                            You are about to reset configuration preferences for: <strong id="modalResetScopeText" class="text-primary">All Settings</strong> to default factory values.
                        </p>
                        <div class="p-3 bg-light rounded-3 border text-success small">
                            <i class="bi bi-check-circle-fill me-1"></i> Inventory products, sales records, customer accounts, and khata transactions will <strong>NOT</strong> be deleted.
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary btn-sm px-3 rounded-pill" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger btn-sm px-4 rounded-pill fw-bold">
                            <i class="bi bi-arrow-counterclockwise"></i> Yes, Reset Settings
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ==========================================
         MODAL 3: CONFIRM CLEAR ACTIVITY LOGS
         ========================================== -->
    <div class="modal fade" id="clearLogsModal" tabindex="-1" aria-labelledby="clearLogsLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="save_settings.php">
                    <input type="hidden" name="action" value="clear_logs">
                    <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">

                    <div class="modal-header bg-danger-subtle">
                        <h5 class="modal-title fw-bold text-danger fs-6" id="clearLogsLabel">
                            <i class="bi bi-trash3-fill me-2"></i> Confirm Clear Activity Logs
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-dark small mb-0">
                            Are you sure you want to permanently purge all recorded activity audit logs? This action cannot be undone.
                        </p>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary btn-sm px-3 rounded-pill" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger btn-sm px-4 rounded-pill fw-bold">
                            <i class="bi bi-trash3"></i> Yes, Clear All Logs
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

    <script>
        document.addEventListener("DOMContentLoaded", function () {
            
            // 1. TAB SELECTION & URL PERSISTENCE
            const pillsTab = document.getElementById('settingsPillsTab');
            if (pillsTab) {
                pillsTab.querySelectorAll('button[data-bs-toggle="pill"]').forEach(btn => {
                    btn.addEventListener('shown.bs.tab', function (e) {
                        const targetId = e.target.getAttribute('data-bs-target').replace('#tab-pane-', '');
                        // Update browser URL query string without reloading
                        const url = new URL(window.location);
                        url.searchParams.set('tab', targetId);
                        window.history.replaceState({}, '', url);
                    });
                });
            }

            // 2. LIVE CURRENCY PREVIEW
            const currSymbolInput   = document.getElementById('currSymbolInput');
            const currPosSelect     = document.getElementById('currPosSelect');
            const currDecSelect     = document.getElementById('currDecSelect');
            const currThousSelect   = document.getElementById('currThousSelect');
            const currDecimalPtSelect = document.getElementById('currDecimalPtSelect');
            const currencyPreviewLive = document.getElementById('currencyPreviewLive');

            function updateCurrencyPreview() {
                if (!currencyPreviewLive) return;
                const sym = currSymbolInput ? currSymbolInput.value : 'Rs';
                const pos = currPosSelect ? currPosSelect.value : 'left';
                const dec = currDecSelect ? parseInt(currDecSelect.value) : 2;
                const tho = currThousSelect ? currThousSelect.value : ',';
                const dpt = currDecimalPtSelect ? currDecimalPtSelect.value : '.';

                let sampleNum = 25450.75;
                let parts = sampleNum.toFixed(dec).split('.');
                parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, tho);
                let formatted = parts.join(dpt);

                if (pos === 'right') {
                    currencyPreviewLive.textContent = formatted + ' ' + sym;
                } else {
                    currencyPreviewLive.textContent = sym + ' ' + formatted;
                }
            }

            [currSymbolInput, currPosSelect, currDecSelect, currThousSelect, currDecimalPtSelect].forEach(el => {
                if (el) {
                    el.addEventListener('input', updateCurrencyPreview);
                    el.addEventListener('change', updateCurrencyPreview);
                }
            });

            // 3. LIVE RECEIPT PREVIEW
            const invPrefixInput   = document.getElementById('invPrefixInput');
            const invNumInput      = document.getElementById('invNumInput');
            const invFooterInput   = document.getElementById('invFooterInput');
            const previewInvNum    = document.getElementById('previewInvNum');
            const previewFooterText = document.getElementById('previewFooterText');

            if (invPrefixInput && previewInvNum) {
                invPrefixInput.addEventListener('input', function() {
                    const num = invNumInput ? invNumInput.value : '1001';
                    previewInvNum.textContent = this.value + num;
                });
            }
            if (invNumInput && previewInvNum) {
                invNumInput.addEventListener('input', function() {
                    const pre = invPrefixInput ? invPrefixInput.value : 'INV-';
                    previewInvNum.textContent = pre + this.value;
                });
            }
            if (invFooterInput && previewFooterText) {
                invFooterInput.addEventListener('input', function() {
                    previewFooterText.textContent = this.value;
                });
            }

            // 4. RESTORE DATABASE FILE SELECTION & MODAL
            const btnSelectRestoreFile = document.getElementById("btnSelectRestoreFile");
            const restoreFileInput     = document.getElementById("restoreFileInput");
            const restoreForm          = document.getElementById("restoreForm");
            const modalFileName        = document.getElementById("modalFileName");
            const modalFileSize        = document.getElementById("modalFileSize");
            const btnConfirmRestoreSubmit = document.getElementById("btnConfirmRestoreSubmit");
            const restoreLoadingIndicator = document.getElementById("restoreLoadingIndicator");
            const restoreModalEl       = document.getElementById('restoreConfirmModal');
            let restoreModal           = null;
            if (restoreModalEl) {
                restoreModal = new bootstrap.Modal(restoreModalEl);
            }

            if (btnSelectRestoreFile && restoreFileInput) {
                btnSelectRestoreFile.addEventListener("click", function () {
                    restoreFileInput.value = "";
                    restoreFileInput.click();
                });
            }

            if (restoreFileInput) {
                restoreFileInput.addEventListener("change", function () {
                    if (this.files && this.files.length > 0) {
                        const file = this.files[0];
                        const fileName = file.name;
                        const fileExt = fileName.split('.').pop().toLowerCase();

                        if (fileExt !== "sql") {
                            alert("Please select a valid .sql database backup file only.");
                            this.value = "";
                            return;
                        }

                        let sizeText = "";
                        if (file.size < 1024) {
                            sizeText = file.size + " Bytes";
                        } else if (file.size < 1048576) {
                            sizeText = (file.size / 1024).toFixed(1) + " KB";
                        } else {
                            sizeText = (file.size / 1048576).toFixed(2) + " MB";
                        }

                        if (modalFileName) modalFileName.textContent = fileName;
                        if (modalFileSize) modalFileSize.textContent = sizeText;

                        if (restoreModal) restoreModal.show();
                    }
                });
            }

            if (btnConfirmRestoreSubmit && restoreForm) {
                btnConfirmRestoreSubmit.addEventListener("click", function () {
                    this.disabled = true;
                    if (restoreLoadingIndicator) {
                        restoreLoadingIndicator.classList.remove('d-none');
                    }
                    restoreForm.submit();
                });
            }

            // 5. RESET SETTINGS MODAL SCOPE SYNC
            const resetScopeSelect     = document.getElementById('resetScopeSelect');
            const modalResetScope      = document.getElementById('modalResetScope');
            const modalResetScopeText  = document.getElementById('modalResetScopeText');

            if (resetScopeSelect && modalResetScope && modalResetScopeText) {
                resetScopeSelect.addEventListener('change', function() {
                    modalResetScope.value = this.value;
                    modalResetScopeText.textContent = this.options[this.selectedIndex].text;
                });
            }

            // 6. COLOR PICKER SYNC
            const primaryColorPicker = document.getElementById('primaryColorPicker');
            const primaryColorText   = document.getElementById('primaryColorText');
            if (primaryColorPicker && primaryColorText) {
                primaryColorPicker.addEventListener('input', function() {
                    primaryColorText.value = this.value;
                });
                primaryColorText.addEventListener('input', function() {
                    if (/^#[0-9A-Fa-f]{6}$/.test(this.value)) {
                        primaryColorPicker.value = this.value;
                    }
                });
            }
        });

        // Global function for quick color swatches
        function setColorSwatch(color) {
            const picker = document.getElementById('primaryColorPicker');
            const text   = document.getElementById('primaryColorText');
            if (picker) picker.value = color;
            if (text) text.value = color;
        }

        // Global password visibility toggle
        function togglePwdVisibility(inputId) {
            const input = document.getElementById(inputId);
            if (!input) return;
            if (input.type === 'password') {
                input.type = 'text';
            } else {
                input.type = 'password';
            }
        }
    </script>
</body>
</html>

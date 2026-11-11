<?php
/**
 * Zakat (زکوٰۃ) Management Module
 * Abbas Wholesale / Irshad Super Store
 * Fully functional annual Islamic Zakat calculation, liability tracking, and payment ledger.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/config.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$user_role = strtolower($_SESSION['user_role'] ?? 'admin');
$is_admin = ($user_role === 'admin');

// Store settings & branding
$business_name  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
$business_owner = function_exists('getSetting') ? getSetting('business_owner', '') : '';
$business_phone = function_exists('getSetting') ? getSetting('business_phone', '') : '';
$business_addr  = function_exists('getSetting') ? getSetting('business_address', '') : '';

// Flash notifications
$msg   = trim($_GET['msg'] ?? '');
$error = trim($_GET['error'] ?? '');

// Fetch live system metrics for pre-filling / comparison
$sys_metrics = getStoreDashboardMetrics($pdo);
$live_inventory_val = (float)($sys_metrics['total_inventory_value'] ?? 0.00);
$live_cust_due      = (float)($sys_metrics['total_due'] ?? 0.00);
$live_supp_due      = (float)($sys_metrics['total_supplier_due'] ?? 0.00);

// ==========================================
// 1. POST ACTIONS PROCESSING (Server-Side)
// ==========================================
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = trim($_POST['action'] ?? '');

    // Action A: Save or Update Zakat Calculation
    if ($action === 'save_calculation') {
        $zakat_year       = (int)($_POST['zakat_year'] ?? 0);
        $calculation_date = trim($_POST['calculation_date'] ?? date('Y-m-d'));
        $cash_amount      = max(0.00, (float)($_POST['cash_amount'] ?? 0.00));
        $bank_amount      = max(0.00, (float)($_POST['bank_amount'] ?? 0.00));
        $receivable_amount= max(0.00, (float)($_POST['receivable_amount'] ?? 0.00));
        $inventory_value  = max(0.00, (float)($_POST['inventory_value'] ?? 0.00));
        $other_assets     = max(0.00, (float)($_POST['other_assets'] ?? 0.00));
        $supplier_payable = max(0.00, (float)($_POST['supplier_payable'] ?? 0.00));
        $other_liabilities= max(0.00, (float)($_POST['other_liabilities'] ?? 0.00));
        $nisab_threshold  = max(0.00, (float)($_POST['nisab_threshold'] ?? 0.00));
        $notes            = trim($_POST['notes'] ?? '');

        // Validation
        if ($zakat_year < 1900 || $zakat_year > 2100) {
            header("Location: zakat.php?error=invalid_year");
            exit;
        }

        if (empty($calculation_date) || !strtotime($calculation_date)) {
            $calculation_date = date('Y-m-d');
        }

        // Server-Side Accurate Financial Calculation (Never trust totals from client JS)
        $total_assets       = $cash_amount + $bank_amount + $receivable_amount + $inventory_value + $other_assets;
        $total_liabilities  = $supplier_payable + $other_liabilities;
        $net_zakatable      = max(0.00, $total_assets - $total_liabilities);
        $zakat_rate         = 2.50; // Standard Islamic Zakat Rate: 2.5% (1/40th)

        // Compare Net Zakatable Amount with Nisab
        if ($nisab_threshold > 0 && $net_zakatable < $nisab_threshold) {
            $nisab_status = 'below';
            $zakat_due    = 0.00;
        } else {
            $nisab_status = 'reached';
            $zakat_due    = round(($net_zakatable * $zakat_rate) / 100, 2);
        }

        try {
            $pdo->beginTransaction();

            // Upsert Zakat Record
            $sql = "INSERT INTO zakat_records (
                        zakat_year, calculation_date, cash_amount, bank_amount, receivable_amount,
                        inventory_value, other_assets, total_assets, supplier_payable,
                        other_liabilities, total_liabilities, net_zakatable_amount,
                        nisab_threshold, nisab_status, zakat_rate, zakat_due, notes
                    ) VALUES (
                        :zy, :cd, :ca, :ba, :ra, :iv, :oa, :ta, :sp, :ol, :tl, :nza, :nt, :ns, :zr, :zd, :ntxt
                    ) ON DUPLICATE KEY UPDATE 
                        calculation_date = VALUES(calculation_date),
                        cash_amount = VALUES(cash_amount),
                        bank_amount = VALUES(bank_amount),
                        receivable_amount = VALUES(receivable_amount),
                        inventory_value = VALUES(inventory_value),
                        other_assets = VALUES(other_assets),
                        total_assets = VALUES(total_assets),
                        supplier_payable = VALUES(supplier_payable),
                        other_liabilities = VALUES(other_liabilities),
                        total_liabilities = VALUES(total_liabilities),
                        net_zakatable_amount = VALUES(net_zakatable_amount),
                        nisab_threshold = VALUES(nisab_threshold),
                        nisab_status = VALUES(nisab_status),
                        zakat_rate = VALUES(zakat_rate),
                        zakat_due = VALUES(zakat_due),
                        notes = VALUES(notes),
                        updated_at = CURRENT_TIMESTAMP";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':zy'   => $zakat_year,
                ':cd'   => $calculation_date,
                ':ca'   => $cash_amount,
                ':ba'   => $bank_amount,
                ':ra'   => $receivable_amount,
                ':iv'   => $inventory_value,
                ':oa'   => $other_assets,
                ':ta'   => $total_assets,
                ':sp'   => $supplier_payable,
                ':ol'   => $other_liabilities,
                ':tl'   => $total_liabilities,
                ':nza'  => $net_zakatable,
                ':nt'   => $nisab_threshold,
                ':ns'   => $nisab_status,
                ':zr'   => $zakat_rate,
                ':zd'   => $zakat_due,
                ':ntxt' => $notes
            ]);

            $pdo->commit();

            if (function_exists('logActivity')) {
                logActivity(
                    "Zakat Calculation Saved",
                    "Calculated Zakat for year {$zakat_year}: Net Zakatable = Rs. " . number_format($net_zakatable, 2) . ", Zakat Due = Rs. " . number_format($zakat_due, 2),
                    $_SESSION['user_username'] ?? 'User'
                );
            }

            header("Location: zakat.php?year={$zakat_year}&msg=calculation_saved");
            exit;

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            header("Location: zakat.php?year={$zakat_year}&error=" . urlencode($e->getMessage()));
            exit;
        }
    }

    // Action B: Record Zakat Payment
    if ($action === 'record_payment') {
        $record_id      = (int)($_POST['zakat_record_id'] ?? 0);
        $payment_date   = trim($_POST['payment_date'] ?? date('Y-m-d'));
        $amount         = max(0.00, (float)($_POST['amount'] ?? 0.00));
        $payment_method = trim($_POST['payment_method'] ?? 'Cash');
        $recipient_note = trim($_POST['recipient_note'] ?? '');

        if ($record_id <= 0 || $amount <= 0.00) {
            header("Location: zakat.php?error=invalid_payment_amount");
            exit;
        }

        if (empty($payment_date) || !strtotime($payment_date)) {
            $payment_date = date('Y-m-d');
        }

        try {
            $pdo->beginTransaction();

            // Verify Zakat record exists
            $stmt_rec = $pdo->prepare("SELECT id, zakat_year, zakat_due FROM zakat_records WHERE id = :id");
            $stmt_rec->execute([':id' => $record_id]);
            $rec = $stmt_rec->fetch();

            if (!$rec) {
                $pdo->rollBack();
                header("Location: zakat.php?error=record_not_found");
                exit;
            }

            // Insert payment record
            $stmt_pay = $pdo->prepare("INSERT INTO zakat_payments (zakat_record_id, payment_date, amount, payment_method, recipient_note) 
                                       VALUES (:zid, :pdate, :amt, :pmeth, :pnote)");
            $stmt_pay->execute([
                ':zid'   => $record_id,
                ':pdate' => $payment_date,
                ':amt'   => $amount,
                ':pmeth' => $payment_method,
                ':pnote' => $recipient_note
            ]);

            $pdo->commit();

            if (function_exists('logActivity')) {
                logActivity(
                    "Zakat Payment Recorded",
                    "Paid Rs. " . number_format($amount, 2) . " towards Zakat year {$rec['zakat_year']} via {$payment_method} to '{$recipient_note}'",
                    $_SESSION['user_username'] ?? 'User'
                );
            }

            header("Location: zakat.php?year={$rec['zakat_year']}&msg=payment_recorded");
            exit;

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            header("Location: zakat.php?error=" . urlencode($e->getMessage()));
            exit;
        }
    }

    // Action C: Delete Payment
    if ($action === 'delete_payment') {
        $payment_id = (int)($_POST['payment_id'] ?? 0);
        $year_param = (int)($_POST['zakat_year'] ?? date('Y'));

        if ($payment_id > 0) {
            try {
                $stmt_del = $pdo->prepare("DELETE FROM zakat_payments WHERE id = :id");
                $stmt_del->execute([':id' => $payment_id]);

                if (function_exists('logActivity')) {
                    logActivity("Zakat Payment Deleted", "Deleted Zakat payment ID #{$payment_id}", $_SESSION['user_username'] ?? 'User');
                }

                header("Location: zakat.php?year={$year_param}&msg=payment_deleted");
                exit;
            } catch (PDOException $e) {
                header("Location: zakat.php?year={$year_param}&error=" . urlencode($e->getMessage()));
                exit;
            }
        }
    }

    // Action D: Delete Zakat Record
    if ($action === 'delete_record') {
        $record_id = (int)($_POST['record_id'] ?? 0);
        if ($record_id > 0) {
            try {
                $stmt_del = $pdo->prepare("DELETE FROM zakat_records WHERE id = :id");
                $stmt_del->execute([':id' => $record_id]);

                if (function_exists('logActivity')) {
                    logActivity("Zakat Record Deleted", "Deleted Zakat calculation record ID #{$record_id}", $_SESSION['user_username'] ?? 'User');
                }

                header("Location: zakat.php?msg=record_deleted");
                exit;
            } catch (PDOException $e) {
                header("Location: zakat.php?error=" . urlencode($e->getMessage()));
                exit;
            }
        }
    }
}

// ==========================================
// 2. QUERY ACTIVE & HISTORICAL DATA
// ==========================================
$current_calendar_year = (int)date('Y');
$selected_year = isset($_GET['year']) && is_numeric($_GET['year']) ? (int)$_GET['year'] : $current_calendar_year;

// Query current record for selected year
$stmt_curr = $pdo->prepare("SELECT z.*, 
    COALESCE((SELECT SUM(amount) FROM zakat_payments WHERE zakat_record_id = z.id), 0.00) AS total_paid
    FROM zakat_records z 
    WHERE z.zakat_year = :year 
    LIMIT 1");
$stmt_curr->execute([':year' => $selected_year]);
$current_record = $stmt_curr->fetch();

$has_current_record = (bool)$current_record;
$active_record_id   = $has_current_record ? (int)$current_record['id'] : 0;

// Query payments for the active year
$current_payments = [];
if ($has_current_record) {
    $stmt_pay = $pdo->prepare("SELECT * FROM zakat_payments WHERE zakat_record_id = :rid ORDER BY payment_date DESC, id DESC");
    $stmt_pay->execute([':rid' => $active_record_id]);
    $current_payments = $stmt_pay->fetchAll();
}

// Form pre-fill values
if ($has_current_record) {
    $calc_date          = $current_record['calculation_date'];
    $val_cash           = (float)$current_record['cash_amount'];
    $val_bank           = (float)$current_record['bank_amount'];
    $val_receivable     = (float)$current_record['receivable_amount'];
    $val_inventory      = (float)$current_record['inventory_value'];
    $val_other_assets   = (float)$current_record['other_assets'];
    $val_supplier_due   = (float)$current_record['supplier_payable'];
    $val_other_liab     = (float)$current_record['other_liabilities'];
    $val_nisab          = (float)$current_record['nisab_threshold'];
    $val_notes          = $current_record['notes'] ?? '';
    $val_net_zakatable  = (float)$current_record['net_zakatable_amount'];
    $val_zakat_due      = (float)$current_record['zakat_due'];
    $val_total_paid     = (float)$current_record['total_paid'];
    $val_remaining_due  = max(0.00, $val_zakat_due - $val_total_paid);
    $val_nisab_status   = $current_record['nisab_status'];
} else {
    // Brand new calculation for the selected year: pre-fill with live system figures
    $calc_date          = date('Y-m-d');
    $val_cash           = 0.00;
    $val_bank           = 0.00;
    $val_receivable     = $live_cust_due;
    $val_inventory      = $live_inventory_val;
    $val_other_assets   = 0.00;
    $val_supplier_due   = $live_supp_due;
    $val_other_liab     = 0.00;
    $val_nisab          = 150000.00; // Sensible default reference threshold in PKR (editable)
    $val_notes          = '';
    $val_total_assets   = $val_cash + $val_bank + $val_receivable + $val_inventory + $val_other_assets;
    $val_total_liab     = $val_supplier_due + $val_other_liab;
    $val_net_zakatable  = max(0.00, $val_total_assets - $val_total_liab);
    $val_nisab_status   = ($val_nisab > 0 && $val_net_zakatable < $val_nisab) ? 'below' : 'reached';
    $val_zakat_due      = ($val_nisab_status === 'below') ? 0.00 : round(($val_net_zakatable * 2.5) / 100, 2);
    $val_total_paid     = 0.00;
    $val_remaining_due  = $val_zakat_due;
}

// Determine status label and badge class
if ($val_nisab_status === 'below' || ($has_current_record && $val_zakat_due <= 0.0001)) {
    $active_status_label = 'Below Nisab';
    $active_badge_class  = 'badge-below-nisab';
} elseif ($val_remaining_due <= 0.0001 && $has_current_record) {
    $active_status_label = 'Paid / Cleared';
    $active_badge_class  = 'badge-cleared';
} elseif ($val_total_paid > 0.0001) {
    $active_status_label = 'Partially Paid';
    $active_badge_class  = 'badge-partially-paid';
} else {
    $active_status_label = 'Zakat Due';
    $active_badge_class  = 'badge-due';
}

// Query all historical Zakat records
$history_stmt = $pdo->query("SELECT z.*, 
    COALESCE((SELECT SUM(amount) FROM zakat_payments WHERE zakat_record_id = z.id), 0.00) AS total_paid,
    (SELECT COUNT(id) FROM zakat_payments WHERE zakat_record_id = z.id) AS payment_count
    FROM zakat_records z 
    ORDER BY z.zakat_year DESC, z.calculation_date DESC");
$history_records = $history_stmt->fetchAll();

// Lifetime Summary Statistics
$lifetime_zakat_due = 0.00;
$lifetime_paid      = 0.00;
$lifetime_remaining = 0.00;
foreach ($history_records as $hr) {
    $due  = (float)$hr['zakat_due'];
    $paid = (float)$hr['total_paid'];
    $lifetime_zakat_due += $due;
    $lifetime_paid      += $paid;
    $lifetime_remaining += max(0.00, $due - $paid);
}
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
            --zakat-emerald: #059669;
            --zakat-emerald-hover: #047857;
            --zakat-emerald-light: #ecfdf5;
            --zakat-gold: #d97706;
            --zakat-gold-light: #fffbeb;
            --zakat-cyan: #0284c7;
            --zakat-cyan-light: #f0f9ff;
            --zakat-red: #dc2626;
            --zakat-red-light: #fef2f2;
        }

        body {
            background-color: #f8fafc;
            color: #FFFFFF;
        }

        /* Top Header Banner */
        .zakat-hero-header {
            background: linear-gradient(135deg, #064e3b 0%, #047857 50%, #059669 100%);
            border-radius: 20px;
            padding: 2.2rem 2.5rem;
            color: #ffffff;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
            box-shadow: 0 10px 25px -5px rgba(5, 150, 105, 0.3);
        }

        .zakat-hero-header::after {
            content: "زکوٰۃ";
            position: absolute;
            right: 20px;
            bottom: -15px;
            font-size: 8rem;
            font-weight: 900;
            color: rgba(255, 255, 255, 0.07);
            user-select: none;
            pointer-events: none;
            line-height: 1;
        }

        .hero-title-wrap {
            position: relative;
            z-index: 2;
        }

        .hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.18);
            border: 1px solid rgba(255, 255, 255, 0.3);
            backdrop-filter: blur(8px);
            padding: 5px 14px;
            border-radius: 9999px;
            font-size: 0.825rem;
            font-weight: 600;
            margin-bottom: 12px;
            letter-spacing: 0.02em;
        }

        .hero-title {
            font-size: 2rem;
            font-weight: 800;
            letter-spacing: -0.02em;
            margin-bottom: 6px;
        }

        .hero-subtitle {
            font-size: 0.95rem;
            opacity: 0.9;
            max-width: 650px;
            line-height: 1.5;
        }

        /* Stats Cards */
        .zakat-stat-card {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid #e2e8f0;
            padding: 1.35rem 1.4rem;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.03);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            position: relative;
            overflow: hidden;
            height: 100%;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .zakat-stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 20px -3px rgba(15, 23, 42, 0.06);
        }

        .zakat-stat-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: var(--stat-bar, #059669);
        }

        .stat-card-gold { --stat-bar: #d97706; }
        .stat-card-emerald { --stat-bar: #059669; }
        .stat-card-cyan { --stat-bar: #0284c7; }
        .stat-card-red { --stat-bar: #dc2626; }

        .stat-label {
            font-size: 0.8rem;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .stat-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
        }

        .stat-value {
            font-size: 1.65rem;
            font-weight: 800;
            color: #FFFFFF;
            line-height: 1.2;
            margin-bottom: 4px;
        }

        .stat-subtext {
            font-size: 0.8rem;
            color: #64748b;
        }

        /* Status Badges */
        .zakat-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 14px;
            border-radius: 9999px;
            font-size: 0.85rem;
            font-weight: 700;
            letter-spacing: 0.02em;
        }

        .badge-cleared {
            background-color: #ecfdf5;
            color: #059669;
            border: 1px solid #a7f3d0;
        }

        .badge-due {
            background-color: #fef2f2;
            color: #dc2626;
            border: 1px solid #fecaca;
        }

        .badge-partially-paid {
            background-color: #fffbeb;
            color: #d97706;
            border: 1px solid #fde68a;
        }

        .badge-below-nisab {
            background-color: #f0f9ff;
            color: #0284c7;
            border: 1px solid #bae6fd;
        }

        /* Section Container */
        .zakat-card {
            background: #ffffff;
            border-radius: 20px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 20px rgba(15, 23, 42, 0.04);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .zakat-card-header {
            padding: 1.35rem 1.75rem;
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .zakat-card-title {
            font-size: 1.25rem;
            font-weight: 800;
            color: #FFFFFF;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .zakat-card-body {
            padding: 1.75rem;
        }

        /* Form styling */
        .form-section-title {
            font-size: 1.05rem;
            font-weight: 700;
            color: #FFFFFF;
            margin-bottom: 1.25rem;
            padding-bottom: 0.65rem;
            border-bottom: 2px solid #f1f5f9;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .form-floating-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: #64748b;
            margin-bottom: 6px;
            display: block;
        }

        .input-group-text-pkr {
            background: #f8fafc;
            color: #64748b;
            font-weight: 700;
            font-size: 0.875rem;
            border-color: #cbd5e1;
        }

        .form-control-zakat {
            border-radius: 10px;
            border-color: #cbd5e1;
            padding: 0.65rem 0.9rem;
            font-weight: 600;
            color: #FFFFFF;
            font-size: 0.975rem;
        }

        .form-control-zakat:focus {
            border-color: #059669;
            box-shadow: 0 0 0 3px rgba(5, 150, 105, 0.15);
        }

        /* Calculation Summary Box */
        .calc-summary-box {
            background: linear-gradient(145deg, #f8fafc 0%, #f1f5f9 100%);
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 1.5rem;
        }

        .calc-summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px dashed #cbd5e1;
            font-size: 0.925rem;
        }

        .calc-summary-row:last-child {
            border-bottom: none;
        }

        .calc-summary-total {
            font-size: 1.15rem;
            font-weight: 800;
            color: #FFFFFF;
            padding-top: 12px;
            margin-top: 6px;
            border-top: 2px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .zakat-due-highlight {
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            margin-top: 1rem;
        }

        /* Custom Table */
        .table-zakat th {
            background: #f8fafc;
            color: #64748b;
            font-size: 0.775rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 12px 16px;
            border-bottom: 1px solid #f1f5f9;
            white-space: nowrap;
        }

        .table-zakat td {
            padding: 14px 16px;
            vertical-align: middle;
            font-size: 0.9rem;
            border-bottom: 1px solid #f1f5f9;
        }

        .table-zakat tr:hover td {
            background: #f8fafc;
        }

        /* Live Sync Ribbon */
        .live-sync-indicator {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #ecfdf5;
            border: 1px solid #a7f3d0;
            padding: 6px 14px;
            border-radius: 9999px;
            font-size: 0.825rem;
            font-weight: 600;
            color: #065f46;
        }

        .live-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #059669;
            animation: pulse-dot 2s infinite ease-in-out;
        }

        @keyframes pulse-dot {
            0% { transform: scale(0.9); opacity: 0.8; }
            50% { transform: scale(1.3); opacity: 1; }
            100% { transform: scale(0.9); opacity: 0.8; }
        }

        /* Printable statement styles */
        @media print {
            body * {
                visibility: hidden;
            }
            #printableStatement, #printableStatement * {
                visibility: visible;
            }
            #printableStatement {
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
                background: #ffffff;
                padding: 20px;
            }
            .no-print {
                display: none !important;
            }
        }
    </style>
</head>
<body>

    <!-- Global Top Navigation Bar -->
    <?php require_once __DIR__ . '/navbar.php'; ?>

    <!-- Main Container -->
    <main class="container my-4" style="max-width: 1320px;">

        <!-- Flash Alerts -->
        <?php if ($msg === 'calculation_saved'): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm d-flex align-items-center gap-2" role="alert">
                <i class="bi bi-check-circle-fill fs-5"></i>
                <div><strong>Zakat Record Saved!</strong> The Zakat calculation for Year <strong><?= (int)$selected_year ?></strong> has been safely recorded in the database.</div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif ($msg === 'payment_recorded'): ?>
            <div class="alert alert-success alert-dismissible fade show rounded-4 shadow-sm d-flex align-items-center gap-2" role="alert">
                <i class="bi bi-check-circle-fill fs-5"></i>
                <div><strong>Payment Saved!</strong> The Zakat disbursement payment has been recorded and remaining liability updated.</div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif ($msg === 'payment_deleted'): ?>
            <div class="alert alert-info alert-dismissible fade show rounded-4 shadow-sm d-flex align-items-center gap-2" role="alert">
                <i class="bi bi-info-circle-fill fs-5"></i>
                <div><strong>Payment Deleted!</strong> The selected payment voucher has been removed and balance recalculated.</div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif ($msg === 'record_deleted'): ?>
            <div class="alert alert-warning alert-dismissible fade show rounded-4 shadow-sm d-flex align-items-center gap-2" role="alert">
                <i class="bi bi-trash-fill fs-5"></i>
                <div><strong>Record Deleted!</strong> The Zakat calculation record and its payments have been removed.</div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif (!empty($error)): ?>
            <div class="alert alert-danger alert-dismissible fade show rounded-4 shadow-sm d-flex align-items-center gap-2" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                <div><strong>Error:</strong> <?= htmlspecialchars($error) ?></div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Hero Header -->
        <div class="zakat-hero-header">
            <div class="hero-title-wrap">
                <div class="hero-badge">
                    <i class="bi bi-moon-stars-fill"></i>
                    <span>Islamic Business Finance & Obligation (2.5%)</span>
                </div>
                <h1 class="hero-title">Zakat (زکوٰۃ) Management System</h1>
                <p class="hero-subtitle">
                    Calculate, record, and track annual business Zakat liabilities at the authentic rate of 2.5% (Rs. 40 = Rs. 1). Integrated with your live inventory, receivables, and wholesale khata.
                </p>
                <div class="d-flex align-items-center gap-3 mt-3 flex-wrap">
                    <span class="live-sync-indicator">
                        <span class="live-dot"></span>
                        <span>Live Sync: Rs. <?= number_format($live_inventory_val, 2) ?> Stock Value</span>
                    </span>
                    <span class="badge bg-white text-dark rounded-pill px-3 py-2 fw-semibold">
                        <i class="bi bi-calendar-event me-1"></i> Active Year: <?= (int)$selected_year ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- 4 Top Stat Cards -->
        <div class="row g-3 mb-4">
            <!-- 1. Net Zakatable Amount -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="zakat-stat-card stat-card-cyan">
                    <div>
                        <div class="stat-label">
                            <span>Net Zakatable</span>
                            <div class="stat-icon" style="background: #f0f9ff; color: #0284c7;">
                                <i class="bi bi-wallet2"></i>
                            </div>
                        </div>
                        <div class="stat-value">Rs <?= number_format($val_net_zakatable, 2) ?></div>
                    </div>
                    <div class="stat-subtext">Year <?= (int)$selected_year ?> Net Assets</div>
                </div>
            </div>

            <!-- 2. Zakat Due (2.5%) -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="zakat-stat-card stat-card-gold">
                    <div>
                        <div class="stat-label">
                            <span>Zakat Due (2.5%)</span>
                            <div class="stat-icon" style="background: #fffbeb; color: #d97706;">
                                <i class="bi bi-cash-stack"></i>
                            </div>
                        </div>
                        <div class="stat-value">Rs <?= number_format($val_zakat_due, 2) ?></div>
                    </div>
                    <div class="stat-subtext">
                        <?= $val_nisab_status === 'below' ? 'Below Nisab Threshold' : '2.5% of Net Zakatable' ?>
                    </div>
                </div>
            </div>

            <!-- 3. Total Paid -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="zakat-stat-card stat-card-emerald">
                    <div>
                        <div class="stat-label">
                            <span>Paid / Disbursed</span>
                            <div class="stat-icon" style="background: #ecfdf5; color: #059669;">
                                <i class="bi bi-check-all"></i>
                            </div>
                        </div>
                        <div class="stat-value" style="color: #059669;">Rs <?= number_format($val_total_paid, 2) ?></div>
                    </div>
                    <div class="stat-subtext"><?= count($current_payments) ?> Payment Voucher(s)</div>
                </div>
            </div>

            <!-- 4. Remaining Balance & Status -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="zakat-stat-card stat-card-red">
                    <div>
                        <div class="stat-label">
                            <span>Remaining Zakat</span>
                            <div class="stat-icon" style="background: #fef2f2; color: #dc2626;">
                                <i class="bi bi-hourglass-split"></i>
                            </div>
                        </div>
                        <div class="stat-value" style="<?= $val_remaining_due > 0.0001 ? 'color: #dc2626;' : 'color: #059669;' ?>">
                            Rs <?= number_format($val_remaining_due, 2) ?>
                        </div>
                    </div>
                    <div class="d-flex align-items-center justify-content-between mt-1">
                        <span class="zakat-badge <?= $active_badge_class ?>" style="padding: 3px 10px; font-size: 0.775rem;">
                            <?= htmlspecialchars($active_status_label) ?>
                        </span>
                        <?php if ($has_current_record && $val_remaining_due > 0.0001): ?>
                            <button type="button" class="btn btn-sm btn-danger rounded-pill px-3 py-1" data-bs-toggle="modal" data-bs-target="#payZakatModal" style="font-size: 0.8rem; font-weight: 700;">
                                Pay Zakat
                            </button>
                        <?php elseif ($has_current_record): ?>
                            <span class="text-success small fw-bold"><i class="bi bi-check-all"></i> Cleared</span>
                        <?php else: ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2 py-1" onclick="document.getElementById('zakatCalcForm').scrollIntoView({behavior: 'smooth'})" style="font-size: 0.75rem;" title="Calculate and save Zakat for this year first">
                                Pay Zakat
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==========================================
             3. YEAR SELECTOR & CALCULATION ENGINE
             ========================================== -->
        <div class="zakat-card">
            <div class="zakat-card-header">
                <div>
                    <h3 class="zakat-card-title">
                        <i class="bi bi-calculator-fill text-success"></i>
                        <span>Annual Zakat Calculation (سالانہ زکوٰۃ کا حساب)</span>
                    </h3>
                    <div class="text-muted small mt-1">
                        Record calculations for specific Zakat years. Once saved, historical records remain permanently preserved.
                    </div>
                </div>

                <!-- Year Switcher & Live Data Refill -->
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <form method="GET" action="zakat.php" class="d-flex align-items-center gap-2 m-0">
                        <label for="yearSelect" class="small fw-bold text-secondary text-nowrap">Switch Year:</label>
                        <select name="year" id="yearSelect" class="form-select form-select-sm fw-bold rounded-3" style="width: 120px;" onchange="this.form.submit()">
                            <?php for ($y = $current_calendar_year + 1; $y >= 2020; $y--): ?>
                                <option value="<?= $y ?>" <?= $y === $selected_year ? 'selected' : '' ?>><?= $y ?> Year</option>
                            <?php endfor; ?>
                        </select>
                    </form>

                    <button type="button" class="btn btn-sm btn-outline-primary rounded-3 d-inline-flex align-items-center gap-1" id="btnSyncLiveData" title="Pre-fill inventory, receivables, and payables from live business data">
                        <i class="bi bi-arrow-repeat"></i> Sync Live Figures
                    </button>

                    <?php if ($has_current_record): ?>
                        <button type="button" class="btn btn-sm btn-outline-dark rounded-3 d-inline-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#printStatementModal">
                            <i class="bi bi-printer"></i> Print Statement
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="zakat-card-body">

                <!-- Notice if record already exists -->
                <?php if ($has_current_record): ?>
                    <div class="alert alert-light border rounded-3 p-3 mb-4 d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi bi-database-check text-success fs-4"></i>
                            <div>
                                <div class="fw-bold text-dark">A saved calculation exists for Year <?= (int)$selected_year ?></div>
                                <div class="small text-muted">Last calculated on <strong><?= date('d M Y', strtotime($current_record['calculation_date'])) ?></strong>. You can update figures below and save changes, or record payments against it.</div>
                            </div>
                        </div>
                        <span class="zakat-badge <?= $active_badge_class ?>">
                            <?= htmlspecialchars($active_status_label) ?>
                        </span>
                    </div>
                <?php else: ?>
                    <div class="alert alert-info border rounded-3 p-3 mb-4 d-flex align-items-center gap-2">
                        <i class="bi bi-info-circle fs-4"></i>
                        <div>
                            <strong>Creating New Record for Year <?= (int)$selected_year ?>:</strong>
                            Enter cash, bank, and any manual assets/liabilities. Existing product stock (Rs. <?= number_format($live_inventory_val, 2) ?>), customer dues (Rs. <?= number_format($live_cust_due, 2) ?>), and supplier dues (Rs. <?= number_format($live_supp_due, 2) ?>) have been automatically loaded from your live database.
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Calculation Form -->
                <form method="POST" action="zakat.php" id="zakatCalcForm">
                    <input type="hidden" name="action" value="save_calculation">

                    <!-- Row 1: Year & Calculation Date -->
                    <div class="row g-3 mb-4 p-3 bg-light rounded-4 border">
                        <div class="col-12 col-md-4">
                            <label class="form-floating-label" for="formZakatYear">
                                <i class="bi bi-calendar3 me-1 text-primary"></i> Zakat Year (سالِ زکوٰۃ) <span class="text-danger">*</span>
                            </label>
                            <input type="number" class="form-control form-control-zakat" id="formZakatYear" name="zakat_year" value="<?= (int)$selected_year ?>" min="2000" max="2100" required>
                            <div class="small text-muted mt-1">e.g. 2026, 2027</div>
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-floating-label" for="formCalcDate">
                                <i class="bi bi-clock-history me-1 text-primary"></i> Zakat / Calculation Date (تاریخِ حساب) <span class="text-danger">*</span>
                            </label>
                            <input type="date" class="form-control form-control-zakat" id="formCalcDate" name="calculation_date" value="<?= htmlspecialchars($calc_date) ?>" required>
                            <div class="small text-muted mt-1">Date when Zakat calculation was performed</div>
                        </div>

                        <div class="col-12 col-md-4">
                            <label class="form-floating-label" for="formNisab">
                                <i class="bi bi-shield-check me-1 text-warning"></i> Nisab Threshold (نصاب کی حد) <span class="text-danger">*</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text input-group-text-pkr">Rs</span>
                                <input type="number" step="0.01" class="form-control form-control-zakat" id="formNisab" name="nisab_threshold" value="<?= number_format($val_nisab, 2, '.', '') ?>" required>
                            </div>
                            <div class="small text-muted mt-1">Applicable threshold for this year (e.g. Silver Nisab)</div>
                        </div>
                    </div>

                    <!-- Row 2: Assets vs Deductible Liabilities -->
                    <div class="row g-4 mb-4">

                        <!-- Left: Zakatable Assets -->
                        <div class="col-12 col-lg-6">
                            <div class="p-3 bg-white rounded-4 border h-100 shadow-sm" style="border-top: 4px solid #059669 !important;">
                                <h4 class="form-section-title text-success">
                                    <i class="bi bi-plus-circle-fill"></i>
                                    <span>1. Zakatable Assets (اموالِ زکوٰۃ)</span>
                                </h4>

                                <!-- Cash -->
                                <div class="mb-3">
                                    <label class="form-floating-label" for="formCash">
                                        Cash in Hand (نقد رقم)
                                        <i class="bi bi-info-circle text-muted ms-1" title="Cash currently held in business register or safe"></i>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-asset-input" id="formCash" name="cash_amount" value="<?= number_format($val_cash, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Bank Balance -->
                                <div class="mb-3">
                                    <label class="form-floating-label" for="formBank">
                                        Bank Balance (بینک بیلنس)
                                        <i class="bi bi-info-circle text-muted ms-1" title="Business bank account balances"></i>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-asset-input" id="formBank" name="bank_amount" value="<?= number_format($val_bank, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Customer Due / Receivables -->
                                <div class="mb-3">
                                    <label class="form-floating-label d-flex justify-content-between" for="formReceivable">
                                        <span>
                                            Receivable / Customer Due (گاہکوں کے واجبات)
                                            <i class="bi bi-info-circle text-muted ms-1" title="Money customers owe the business that is considered recoverable"></i>
                                        </span>
                                        <span class="badge bg-light text-secondary border">Customer Khata: Rs. <?= number_format($live_cust_due, 2) ?></span>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-asset-input" id="formReceivable" name="receivable_amount" value="<?= number_format($val_receivable, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Business Inventory / Stock -->
                                <div class="mb-3">
                                    <label class="form-floating-label d-flex justify-content-between" for="formInventory">
                                        <span>
                                            Business Inventory / Stock (کاروباری مالِ تجارت)
                                            <i class="bi bi-info-circle text-muted ms-1" title="Total inventory at cost/purchase price. Real live data from products table."></i>
                                        </span>
                                        <span class="badge bg-success-subtle text-success border border-success-subtle">Catalog Stock: Rs. <?= number_format($live_inventory_val, 2) ?></span>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-asset-input" id="formInventory" name="inventory_value" value="<?= number_format($val_inventory, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Other Assets -->
                                <div class="mb-3">
                                    <label class="form-floating-label" for="formOtherAssets">
                                        Other Zakatable Assets (دیگر قابلِ زکوٰۃ اثاثہ جات)
                                        <i class="bi bi-info-circle text-muted ms-1" title="Gold, silver, trade investments, or other business liquid assets"></i>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-asset-input" id="formOtherAssets" name="other_assets" value="<?= number_format($val_other_assets, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Total Assets Preview -->
                                <div class="p-3 bg-light rounded-3 d-flex justify-content-between align-items-center mt-3 border">
                                    <span class="fw-bold text-dark">Total Zakatable Assets:</span>
                                    <span class="fw-bold text-success fs-5" id="previewTotalAssets">Rs 0.00</span>
                                </div>
                            </div>
                        </div>

                        <!-- Right: Deductible Liabilities & Nisab Comparison -->
                        <div class="col-12 col-lg-6">
                            <div class="p-3 bg-white rounded-4 border h-100 shadow-sm" style="border-top: 4px solid #dc2626 !important;">
                                <h4 class="form-section-title text-danger">
                                    <i class="bi bi-dash-circle-fill"></i>
                                    <span>2. Deductible Liabilities (منہائی واجبات)</span>
                                </h4>

                                <!-- Supplier Due / Wholesale Khata -->
                                <div class="mb-3">
                                    <label class="form-floating-label d-flex justify-content-between" for="formSupplierPayable">
                                        <span>
                                            Payable / Supplier Due (سپلائر کے بقایا جات)
                                            <i class="bi bi-info-circle text-muted ms-1" title="Money owed to suppliers for business goods purchases"></i>
                                        </span>
                                        <span class="badge bg-warning-subtle text-warning-emphasis border">Wholesale Khata: Rs. <?= number_format($live_supp_due, 2) ?></span>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-liab-input" id="formSupplierPayable" name="supplier_payable" value="<?= number_format($val_supplier_due, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Other Short-Term Liabilities -->
                                <div class="mb-3">
                                    <label class="form-floating-label" for="formOtherLiabilities">
                                        Other Short-Term Liabilities (دیگر قلیل المدتی قرضے)
                                        <i class="bi bi-info-circle text-muted ms-1" title="Due electricity bills, rent due, unpaid staff salaries, immediate trade debt"></i>
                                    </label>
                                    <div class="input-group">
                                        <span class="input-group-text input-group-text-pkr">Rs</span>
                                        <input type="number" step="0.01" class="form-control form-control-zakat calc-liab-input" id="formOtherLiabilities" name="other_liabilities" value="<?= number_format($val_other_liab, 2, '.', '') ?>" placeholder="0.00">
                                    </div>
                                </div>

                                <!-- Total Liabilities Preview -->
                                <div class="p-3 bg-light rounded-3 d-flex justify-content-between align-items-center mb-3 border">
                                    <span class="fw-bold text-dark">Total Liabilities:</span>
                                    <span class="fw-bold text-danger fs-5" id="previewTotalLiabilities">Rs 0.00</span>
                                </div>

                                <!-- Live Interactive Calculation Breakdown -->
                                <div class="calc-summary-box">
                                    <h5 class="fw-bold text-dark mb-3 d-flex align-items-center gap-2">
                                        <i class="bi bi-speedometer2 text-primary"></i> Live Calculation Breakdown
                                    </h5>

                                    <div class="calc-summary-row">
                                        <span class="text-secondary">Total Zakatable Assets:</span>
                                        <span class="fw-bold text-dark" id="boxAssets">Rs 0.00</span>
                                    </div>
                                    <div class="calc-summary-row">
                                        <span class="text-secondary">Less Deductible Liabilities:</span>
                                        <span class="fw-bold text-danger" id="boxLiabilities">- Rs 0.00</span>
                                    </div>
                                    <div class="calc-summary-row">
                                        <span class="text-secondary">Net Zakatable Amount:</span>
                                        <span class="fw-bold text-primary" id="boxNetZakatable">Rs 0.00</span>
                                    </div>
                                    <div class="calc-summary-row">
                                        <span class="text-secondary">Configured Nisab Threshold:</span>
                                        <span class="fw-bold text-secondary" id="boxNisabThreshold">Rs 0.00</span>
                                    </div>

                                    <!-- Nisab Status Banner -->
                                    <div class="p-2 rounded-3 text-center my-2 fw-bold" id="boxNisabBadge" style="font-size: 0.875rem;">
                                        Checking Nisab...
                                    </div>

                                    <!-- Final Zakat Due Box -->
                                    <div class="calc-summary-total">
                                        <span>Zakat Due (2.5%):</span>
                                        <span class="text-success fs-4" id="boxZakatDue">Rs 0.00</span>
                                    </div>
                                    <div class="small text-muted mt-1 text-end" id="boxFormulaText">
                                        (Net Amount × 2.5 / 100)
                                    </div>
                                </div>

                            </div>
                        </div>

                    </div>

                    <!-- Notes & Audit Remarks -->
                    <div class="mb-4">
                        <label class="form-floating-label" for="formNotes">
                            <i class="bi bi-card-text me-1"></i> Calculation Notes & Remarks (اختیاری وضاحتی نوٹ)
                        </label>
                        <textarea class="form-control form-control-zakat" id="formNotes" name="notes" rows="2" placeholder="e.g. Calculated based on 15 Ramadan valuation, silver rate verified at Rs. 2,850/tola."><?= htmlspecialchars($val_notes) ?></textarea>
                    </div>

                    <!-- Action Buttons -->
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 pt-2 border-top">
                        <div class="text-muted small">
                            <i class="bi bi-shield-lock-fill text-success me-1"></i>
                            Financial Safety: Saving calculation will <strong>NEVER</strong> alter actual cash balances or inventory counts.
                        </div>

                        <div class="d-flex align-items-center gap-2">
                            <?php if ($has_current_record): ?>
                                <button type="button" class="btn btn-outline-danger px-3 py-2 rounded-3 fw-bold" data-bs-toggle="modal" data-bs-target="#deleteRecordModal">
                                    <i class="bi bi-trash"></i> Delete Year <?= (int)$selected_year ?> Record
                                </button>
                            <?php endif; ?>

                            <button type="submit" class="btn btn-success px-4 py-2 rounded-3 fw-bold d-inline-flex align-items-center gap-2 shadow-sm" style="background: #059669; border-color: #059669;">
                                <i class="bi bi-check2-circle fs-5"></i>
                                <span><?= $has_current_record ? "Update Zakat Record for Year {$selected_year}" : "Save Zakat Record for Year {$selected_year}" ?></span>
                            </button>
                        </div>
                    </div>

                </form>

            </div>
        </div>

        <!-- ==========================================
             4. PAYMENT LEDGER FOR ACTIVE YEAR
             ========================================== -->
        <?php if ($has_current_record): ?>
            <div class="zakat-card">
                <div class="zakat-card-header">
                    <div>
                        <h3 class="zakat-card-title">
                            <i class="bi bi-receipt-cutoff text-primary"></i>
                            <span>Zakat Payment & Disbursement Ledger - Year <?= (int)$selected_year ?></span>
                        </h3>
                        <div class="text-muted small mt-1">
                            Track partial or full payments distributed to eligible beneficiaries (مستحقینِ زکوٰۃ).
                        </div>
                    </div>

                    <div class="d-flex align-items-center gap-2">
                        <?php if ($val_remaining_due > 0.0001): ?>
                            <button type="button" class="btn btn-sm btn-primary rounded-3 fw-bold d-inline-flex align-items-center gap-1 shadow-sm" data-bs-toggle="modal" data-bs-target="#payZakatModal" style="background: #059669; border-color: #059669;">
                                <i class="bi bi-plus-circle"></i> Pay Zakat (ادائیگی کریں)
                            </button>
                        <?php else: ?>
                            <span class="zakat-badge badge-cleared">
                                <i class="bi bi-check-circle-fill"></i> Fully Paid & Cleared
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="zakat-card-body p-0">
                    <?php if (empty($current_payments)): ?>
                        <div class="text-center py-5">
                            <i class="bi bi-inbox text-muted" style="font-size: 3rem;"></i>
                            <h5 class="fw-bold text-dark mt-2">No Payments Recorded Yet</h5>
                            <p class="text-muted small mb-3">You have an outstanding Zakat liability of <strong>Rs. <?= number_format($val_zakat_due, 2) ?></strong> for Year <?= (int)$selected_year ?>.</p>
                            <?php if ($val_zakat_due > 0.0001): ?>
                                <button type="button" class="btn btn-sm btn-success rounded-3 px-3 py-2 fw-bold" data-bs-toggle="modal" data-bs-target="#payZakatModal">
                                    Record First Payment Now
                                </button>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-zakat mb-0">
                                <thead>
                                    <tr>
                                        <th>Voucher #</th>
                                        <th>Payment Date</th>
                                        <th>Beneficiary / Recipient Note</th>
                                        <th>Payment Method</th>
                                        <th class="text-end">Amount Paid</th>
                                        <th class="text-center">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php 
                                    $cumulative_paid = 0.00;
                                    foreach ($current_payments as $pm): 
                                        $cumulative_paid += (float)$pm['amount'];
                                    ?>
                                        <tr>
                                            <td class="fw-bold text-secondary">ZPV-<?= str_pad($pm['id'], 5, '0', STR_PAD_LEFT) ?></td>
                                            <td class="fw-bold text-dark">
                                                <i class="bi bi-calendar-check text-success me-1"></i>
                                                <?= date('d M Y', strtotime($pm['payment_date'])) ?>
                                            </td>
                                            <td>
                                                <div class="fw-semibold text-dark"><?= !empty($pm['recipient_note']) ? htmlspecialchars($pm['recipient_note']) : '<span class="text-muted fst-italic">Zakat disbursement</span>' ?></div>
                                            </td>
                                            <td>
                                                <span class="badge bg-light text-dark border px-2 py-1">
                                                    <?= htmlspecialchars($pm['payment_method']) ?>
                                                </span>
                                            </td>
                                            <td class="text-end fw-bold text-success fs-6">
                                                Rs <?= number_format((float)$pm['amount'], 2) ?>
                                            </td>
                                            <td class="text-center">
                                                <form method="POST" action="zakat.php" onsubmit="return confirm('Are you sure you want to delete this payment record of Rs. <?= number_format((float)$pm['amount'], 2) ?>?');" style="display:inline;">
                                                    <input type="hidden" name="action" value="delete_payment">
                                                    <input type="hidden" name="payment_id" value="<?= (int)$pm['id'] ?>">
                                                    <input type="hidden" name="zakat_year" value="<?= (int)$selected_year ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger p-1 px-2 rounded-2" title="Delete payment entry">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot>
                                    <tr class="bg-light">
                                        <td colspan="4" class="fw-bold text-dark text-end">Total Paid for Year <?= (int)$selected_year ?>:</td>
                                        <td class="fw-bold text-success text-end fs-6">Rs <?= number_format($val_total_paid, 2) ?></td>
                                        <td></td>
                                    </tr>
                                    <tr class="bg-light">
                                        <td colspan="4" class="fw-bold text-dark text-end">Remaining Zakat Obligation:</td>
                                        <td class="fw-bold text-danger text-end fs-6">Rs <?= number_format($val_remaining_due, 2) ?></td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- ==========================================
             5. ZAKAT HISTORY (YEARLY RECORDS)
             ========================================== -->
        <div class="zakat-card">
            <div class="zakat-card-header">
                <div>
                    <h3 class="zakat-card-title">
                        <i class="bi bi-clock-history text-secondary"></i>
                        <span>Zakat History (سالانہ تاریخِ زکوٰۃ)</span>
                    </h3>
                    <div class="text-muted small mt-1">
                        Comprehensive ledger of all recorded Zakat years, payments, and settlement status.
                    </div>
                </div>

                <div class="d-flex align-items-center gap-3">
                    <span class="badge bg-light text-dark border px-3 py-2 fw-semibold">
                        Lifetime Calculated: <strong>Rs. <?= number_format($lifetime_zakat_due, 2) ?></strong>
                    </span>
                    <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2 fw-semibold">
                        Lifetime Paid: <strong>Rs. <?= number_format($lifetime_paid, 2) ?></strong>
                    </span>
                </div>
            </div>

            <div class="zakat-card-body p-0">
                <?php if (empty($history_records)): ?>
                    <div class="text-center py-5 text-muted">
                        <i class="bi bi-journal-x" style="font-size: 3rem;"></i>
                        <h5 class="fw-bold text-dark mt-2">No Historical Zakat Records</h5>
                        <p class="small text-muted">Create your first annual calculation using the form above.</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-zakat mb-0">
                            <thead>
                                <tr>
                                    <th>Zakat Year</th>
                                    <th>Calculation Date</th>
                                    <th class="text-end">Net Zakatable Amount</th>
                                    <th class="text-end">Zakat Due (2.5%)</th>
                                    <th class="text-end">Paid</th>
                                    <th class="text-end">Remaining</th>
                                    <th class="text-center">Status</th>
                                    <th class="text-center">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($history_records as $hr): 
                                    $h_year      = (int)$hr['zakat_year'];
                                    $h_due       = (float)$hr['zakat_due'];
                                    $h_paid      = (float)$hr['total_paid'];
                                    $h_remaining = max(0.00, $h_due - $h_paid);
                                    $h_below     = ($hr['nisab_status'] === 'below' || $h_due <= 0.0001);

                                    if ($h_below) {
                                        $h_status_label = 'Below Nisab';
                                        $h_badge = 'badge-below-nisab';
                                    } elseif ($h_remaining <= 0.0001) {
                                        $h_status_label = 'Paid / Cleared';
                                        $h_badge = 'badge-cleared';
                                    } elseif ($h_paid > 0.0001) {
                                        $h_status_label = 'Partially Paid';
                                        $h_badge = 'badge-partially-paid';
                                    } else {
                                        $h_status_label = 'Zakat Due';
                                        $h_badge = 'badge-due';
                                    }
                                ?>
                                    <tr class="<?= $h_year === $selected_year ? 'table-active' : '' ?>">
                                        <td class="fw-bold fs-6">
                                            <span class="badge bg-dark-subtle text-dark border px-2 py-1"><?= $h_year ?></span>
                                            <?php if ($h_year === $selected_year): ?>
                                                <span class="badge bg-primary ms-1" style="font-size: 0.65rem;">Active</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= date('d M Y', strtotime($hr['calculation_date'])) ?></td>
                                        <td class="text-end fw-semibold text-dark">Rs <?= number_format((float)$hr['net_zakatable_amount'], 2) ?></td>
                                        <td class="text-end fw-bold text-dark">Rs <?= number_format($h_due, 2) ?></td>
                                        <td class="text-end fw-bold text-success">Rs <?= number_format($h_paid, 2) ?></td>
                                        <td class="text-end fw-bold <?= $h_remaining > 0.0001 ? 'text-danger' : 'text-success' ?>">
                                            Rs <?= number_format($h_remaining, 2) ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="zakat-badge <?= $h_badge ?>" style="padding: 3px 10px; font-size: 0.775rem;">
                                                <?= $h_status_label ?>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <div class="btn-group btn-group-sm">
                                                <a href="zakat.php?year=<?= $h_year ?>" class="btn btn-outline-primary" title="Open and view/edit this year">
                                                    <i class="bi bi-pencil-square"></i> Open
                                                </a>
                                                <?php if ($h_remaining > 0.0001): ?>
                                                    <button type="button" class="btn btn-outline-success" onclick="openPaymentForYear(<?= (int)$hr['id'] ?>, <?= $h_year ?>, <?= $h_remaining ?>)" title="Pay Zakat for this year">
                                                        <i class="bi bi-cash"></i> Pay Zakat
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ==========================================
             6. ISLAMIC GUIDELINES CARD (FIQH REFERENCE)
             ========================================== -->
        <div class="card border-0 rounded-4 shadow-sm p-4 mb-4" style="background: linear-gradient(135deg, #f0fdf4 0%, #ecfdf5 100%); border: 1px solid #bbf7d0 !important;">
            <div class="d-flex align-items-center gap-3 mb-2">
                <div style="width: 44px; height: 44px; border-radius: 12px; background: #059669; color: #ffffff; display: flex; align-items: center; justify-content: center; font-size: 1.25rem;">
                    <i class="bi bi-book-half"></i>
                </div>
                <div>
                    <h5 class="fw-bold text-dark m-0">Essential Zakat Principles for Wholesale & Retail Business</h5>
                    <div class="small text-muted">Islamic Fiqh Summary (فقہی رہنمائی برائے کاروباری زکوٰۃ)</div>
                </div>
            </div>
            <div class="row g-3 mt-1 small text-secondary">
                <div class="col-12 col-md-4">
                    <div class="p-3 bg-white rounded-3 border h-100">
                        <strong class="text-success d-block mb-1">1. Fixed Rate: 2.5%</strong>
                        Zakat is levied at <strong>2.5% (one fortieth / 1/40)</strong> of net zakatable assets after deducting immediate short-term liabilities (Rs. 40 = Rs. 1 Zakat).
                    </div>
                </div>
                <div class="col-12 col-md-4">
                    <div class="p-3 bg-white rounded-3 border h-100">
                        <strong class="text-success d-block mb-1">2. Inventory Valuation</strong>
                        Business trading goods are valued at <strong>buying / cost price</strong> (or current replacement value), not the selling price.
                    </div>
                </div>
                <div class="col-12 col-md-4">
                    <div class="p-3 bg-white rounded-3 border h-100">
                        <strong class="text-success d-block mb-1">3. Deductible Liabilities</strong>
                        Only immediate business debts (such as Wholesale Khata supplier dues and pending utility bills) are deductible from Zakatable wealth.
                    </div>
                </div>
            </div>
        </div>

    </main>

    <!-- ==========================================
         MODAL 1: PAY ZAKAT MODAL
         ========================================== -->
    <div class="modal fade" id="payZakatModal" tabindex="-1" aria-labelledby="payZakatModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content rounded-4 border-0 shadow">
                <div class="modal-header border-0 pb-0">
                    <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="payZakatModalLabel">
                        <i class="bi bi-cash-stack text-success"></i>
                        <span>Pay Zakat (ادائیگی زکوٰۃ)</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="POST" action="zakat.php">
                    <input type="hidden" name="action" value="record_payment">
                    <input type="hidden" name="zakat_record_id" id="modalRecordId" value="<?= $active_record_id ?>">

                    <div class="modal-body">
                        <!-- Current liability reminder -->
                        <div class="alert alert-light border rounded-3 p-3 mb-3 d-flex justify-content-between align-items-center">
                            <div>
                                <div class="small text-muted">Zakat Year: <strong id="modalYearLabel"><?= (int)$selected_year ?></strong></div>
                                <div class="fw-bold text-dark">Remaining Liability:</div>
                            </div>
                            <div class="fw-bold text-danger fs-5" id="modalRemainingLabel">
                                Rs <?= number_format($val_remaining_due, 2) ?>
                            </div>
                        </div>

                        <!-- Payment Date -->
                        <div class="mb-3">
                            <label class="form-floating-label" for="modalPayDate">
                                Payment Date (تاریخِ ادائیگی) <span class="text-danger">*</span>
                            </label>
                            <input type="date" class="form-control form-control-zakat" id="modalPayDate" name="payment_date" value="<?= date('Y-m-d') ?>" required>
                        </div>

                        <!-- Amount Paid -->
                        <div class="mb-3">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-floating-label m-0" for="modalAmount">
                                    Amount Paid (ادا کردہ رقم) <span class="text-danger">*</span>
                                </label>
                                <button type="button" class="btn btn-link p-0 text-success fw-bold small text-decoration-none" id="btnPayFullRemaining">
                                    Pay Full Remaining
                                </button>
                            </div>
                            <div class="input-group">
                                <span class="input-group-text input-group-text-pkr">Rs</span>
                                <input type="number" step="0.01" class="form-control form-control-zakat fw-bold text-success fs-5" id="modalAmount" name="amount" value="<?= number_format($val_remaining_due, 2, '.', '') ?>" min="0.01" required>
                            </div>
                        </div>

                        <!-- Payment Method -->
                        <div class="mb-3">
                            <label class="form-floating-label" for="modalPayMethod">
                                Payment Method (طریقہ ادائیگی) <span class="text-danger">*</span>
                            </label>
                            <select class="form-select form-control-zakat" id="modalPayMethod" name="payment_method" required>
                                <option value="Cash" selected>Cash in Hand (نقد رقم)</option>
                                <option value="Bank Transfer">Bank Transfer / Online</option>
                                <option value="Easypaisa / JazzCash">Easypaisa / JazzCash</option>
                                <option value="Cheque">Cheque</option>
                                <option value="Other">Other Goods / In-Kind Charity</option>
                            </select>
                        </div>

                        <!-- Recipient / Note -->
                        <div class="mb-3">
                            <label class="form-floating-label" for="modalRecipient">
                                Beneficiary / Recipient / Purpose (مستحق / مدرسہ / ادارہ)
                            </label>
                            <input type="text" class="form-control form-control-zakat" id="modalRecipient" name="recipient_note" placeholder="e.g. Local needy families, Jamia Madrasa, Edhi">
                        </div>

                    </div>

                    <div class="modal-footer border-0 pt-0">
                        <button type="button" class="btn btn-light rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success rounded-3 px-4 fw-bold" style="background: #059669; border-color: #059669;">
                            <i class="bi bi-check-circle me-1"></i> Save Payment
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ==========================================
         MODAL 2: DELETE RECORD MODAL
         ========================================== -->
    <?php if ($has_current_record): ?>
        <div class="modal fade" id="deleteRecordModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content rounded-4 border-0 shadow">
                    <div class="modal-header border-0 pb-0">
                        <h5 class="modal-title fw-bold text-danger d-flex align-items-center gap-2">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <span>Confirm Deletion</span>
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <form method="POST" action="zakat.php">
                        <input type="hidden" name="action" value="delete_record">
                        <input type="hidden" name="record_id" value="<?= $active_record_id ?>">

                        <div class="modal-body">
                            <p class="text-dark mb-2">Are you sure you want to delete the Zakat calculation record for <strong>Year <?= (int)$selected_year ?></strong>?</p>
                            <div class="alert alert-warning small mb-0">
                                This will remove the recorded obligation of <strong>Rs. <?= number_format($val_zakat_due, 2) ?></strong> and all associated payment receipts (<?= count($current_payments) ?> vouchers).
                            </div>
                        </div>

                        <div class="modal-footer border-0 pt-0">
                            <button type="button" class="btn btn-light rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-danger rounded-3 px-4 fw-bold">
                                Yes, Delete Record
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- ==========================================
         MODAL 3: PRINTABLE STATEMENT / CERTIFICATE
         ========================================== -->
    <?php if ($has_current_record): ?>
        <div class="modal fade" id="printStatementModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content rounded-4 border-0 shadow">
                    <div class="modal-header border-0 pb-0 no-print">
                        <h5 class="modal-title fw-bold text-dark">
                            <i class="bi bi-printer text-success"></i> Official Zakat Statement
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <div class="modal-body p-4" id="printableStatement">
                        <!-- Statement Header -->
                        <div class="text-center pb-3 border-bottom mb-4">
                            <h2 class="fw-bold text-dark mb-1"><?= htmlspecialchars($business_name) ?></h2>
                            <div class="text-secondary small"><?= htmlspecialchars($business_addr ?: 'Wholesale & Retail Commercial Hub') ?></div>
                            <?php if ($business_phone): ?>
                                <div class="text-secondary small">Contact: <?= htmlspecialchars($business_phone) ?></div>
                            <?php endif; ?>
                            <div class="mt-2">
                                <span class="badge bg-success px-3 py-2 fs-6">
                                    Annual Zakat Assessment Certificate (سالانہ بیانِ زکوٰۃ) - Year <?= (int)$selected_year ?>
                                </span>
                            </div>
                        </div>

                        <!-- Summary Meta Info -->
                        <div class="row g-2 mb-4 small bg-light p-3 rounded-3 border">
                            <div class="col-6"><strong>Zakat Year:</strong> <?= (int)$selected_year ?></div>
                            <div class="col-6 text-end"><strong>Calculation Date:</strong> <?= date('d M Y', strtotime($current_record['calculation_date'])) ?></div>
                            <div class="col-6"><strong>Business Owner:</strong> <?= htmlspecialchars($business_owner ?: 'Abbas') ?></div>
                            <div class="col-6 text-end"><strong>Zakat Rate:</strong> 2.5% (1/40th)</div>
                        </div>

                        <!-- Itemized Breakdown -->
                        <h6 class="fw-bold text-success border-bottom pb-1 mb-2">1. Zakatable Assets Breakdown</h6>
                        <table class="table table-sm table-bordered mb-3 small">
                            <tbody>
                                <tr>
                                    <td>Cash in Hand</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_cash, 2) ?></td>
                                </tr>
                                <tr>
                                    <td>Bank Balances</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_bank, 2) ?></td>
                                </tr>
                                <tr>
                                    <td>Customer Receivables (Customer Khata)</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_receivable, 2) ?></td>
                                </tr>
                                <tr>
                                    <td>Business Stock / Inventory (At Buying Value)</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_inventory, 2) ?></td>
                                </tr>
                                <tr>
                                    <td>Other Zakatable Assets</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_other_assets, 2) ?></td>
                                </tr>
                                <tr class="table-success fw-bold">
                                    <td>Total Zakatable Assets (A)</td>
                                    <td class="text-end">Rs <?= number_format($val_cash + $val_bank + $val_receivable + $val_inventory + $val_other_assets, 2) ?></td>
                                </tr>
                            </tbody>
                        </table>

                        <h6 class="fw-bold text-danger border-bottom pb-1 mb-2">2. Deductible Liabilities Breakdown</h6>
                        <table class="table table-sm table-bordered mb-3 small">
                            <tbody>
                                <tr>
                                    <td>Supplier Payable (Wholesale Khata)</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_supplier_due, 2) ?></td>
                                </tr>
                                <tr>
                                    <td>Other Short-Term Liabilities</td>
                                    <td class="text-end fw-semibold">Rs <?= number_format($val_other_liab, 2) ?></td>
                                </tr>
                                <tr class="table-danger fw-bold">
                                    <td>Total Deductible Liabilities (B)</td>
                                    <td class="text-end">Rs <?= number_format($val_supplier_due + $val_other_liab, 2) ?></td>
                                </tr>
                            </tbody>
                        </table>

                        <!-- Net & Calculation -->
                        <div class="p-3 bg-light rounded-3 border mb-3">
                            <div class="d-flex justify-content-between mb-1">
                                <span>Net Zakatable Amount (A - B):</span>
                                <strong class="text-primary">Rs <?= number_format($val_net_zakatable, 2) ?></strong>
                            </div>
                            <div class="d-flex justify-content-between mb-1">
                                <span>Nisab Threshold for Year <?= (int)$selected_year ?>:</span>
                                <strong>Rs <?= number_format($val_nisab, 2) ?> (<?= ucfirst($val_nisab_status) ?>)</strong>
                            </div>
                            <div class="d-flex justify-content-between pt-2 border-top fs-6">
                                <strong>Total Zakat Due (2.5%):</strong>
                                <strong class="text-success">Rs <?= number_format($val_zakat_due, 2) ?></strong>
                            </div>
                            <div class="d-flex justify-content-between mt-1">
                                <span>Total Paid So Far:</span>
                                <strong class="text-success">Rs <?= number_format($val_total_paid, 2) ?></strong>
                            </div>
                            <div class="d-flex justify-content-between mt-1 fs-6">
                                <strong>Remaining Balance:</strong>
                                <strong class="<?= $val_remaining_due > 0.0001 ? 'text-danger' : 'text-success' ?>">
                                    Rs <?= number_format($val_remaining_due, 2) ?> (<?= htmlspecialchars($active_status_label) ?>)
                                </strong>
                            </div>
                        </div>

                        <!-- Signature Lines -->
                        <div class="row pt-5 mt-4 text-center small">
                            <div class="col-6">
                                <div class="border-top pt-1 text-muted" style="width: 70%; margin: 0 auto;">Calculated / Prepared By</div>
                            </div>
                            <div class="col-6">
                                <div class="border-top pt-1 text-muted" style="width: 70%; margin: 0 auto;">Authorized Signatory / Owner</div>
                            </div>
                        </div>
                    </div>

                    <div class="modal-footer border-0 pt-0 no-print">
                        <button type="button" class="btn btn-secondary rounded-3" data-bs-dismiss="modal">Close</button>
                        <button type="button" class="btn btn-success rounded-3 fw-bold" onclick="window.print();">
                            <i class="bi bi-printer me-1"></i> Print Certificate
                        </button>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Client-Side Live Calculation & Sync Script -->
    <script>
        // Live system default constants passed securely from PHP
        const LIVE_INVENTORY = <?= json_encode($live_inventory_val) ?>;
        const LIVE_CUST_DUE  = <?= json_encode($live_cust_due) ?>;
        const LIVE_SUPP_DUE  = <?= json_encode($live_supp_due) ?>;

        function parseNum(val) {
            const num = parseFloat(val);
            return isNaN(num) ? 0.00 : Math.max(0.00, num);
        }

        function formatPKR(num) {
            return 'Rs ' + num.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // Live calculation engine
        function recalculateLiveZakat() {
            // Assets
            const cash       = parseNum(document.getElementById('formCash').value);
            const bank       = parseNum(document.getElementById('formBank').value);
            const receivable = parseNum(document.getElementById('formReceivable').value);
            const inventory  = parseNum(document.getElementById('formInventory').value);
            const otherAss   = parseNum(document.getElementById('formOtherAssets').value);

            const totalAssets = cash + bank + receivable + inventory + otherAss;

            // Liabilities
            const suppDue    = parseNum(document.getElementById('formSupplierPayable').value);
            const otherLiab  = parseNum(document.getElementById('formOtherLiabilities').value);

            const totalLiabilities = suppDue + otherLiab;

            // Net Zakatable
            const netZakatable = Math.max(0.00, totalAssets - totalLiabilities);

            // Nisab Threshold
            const nisab = parseNum(document.getElementById('formNisab').value);

            // Update UI Previews
            document.getElementById('previewTotalAssets').textContent = formatPKR(totalAssets);
            document.getElementById('previewTotalLiabilities').textContent = formatPKR(totalLiabilities);

            document.getElementById('boxAssets').textContent = formatPKR(totalAssets);
            document.getElementById('boxLiabilities').textContent = '- ' + formatPKR(totalLiabilities);
            document.getElementById('boxNetZakatable').textContent = formatPKR(netZakatable);
            document.getElementById('boxNisabThreshold').textContent = formatPKR(nisab);

            const badgeBox = document.getElementById('boxNisabBadge');
            const zakatDueBox = document.getElementById('boxZakatDue');
            const formulaText = document.getElementById('boxFormulaText');

            if (nisab > 0 && netZakatable < nisab) {
                // Below Nisab
                badgeBox.className = 'p-2 rounded-3 text-center my-2 fw-bold text-primary bg-primary-subtle border border-primary-subtle';
                badgeBox.innerHTML = '<i class="bi bi-info-circle me-1"></i> Below Nisab Threshold (Zakat is not mandatory)';
                zakatDueBox.textContent = 'Rs 0.00';
                formulaText.textContent = 'Net Zakatable is below the specified Nisab (Rs. 0.00)';
            } else {
                // Nisab Reached: Calculate 2.5%
                const zakatDue = Math.round((netZakatable * 0.025) * 100) / 100;
                badgeBox.className = 'p-2 rounded-3 text-center my-2 fw-bold text-success bg-success-subtle border border-success-subtle';
                badgeBox.innerHTML = '<i class="bi bi-check-circle-fill me-1"></i> Nisab Reached (Zakat is obligatory at 2.5%)';
                zakatDueBox.textContent = formatPKR(zakatDue);
                formulaText.textContent = formatPKR(netZakatable) + ' × 2.5 / 100 = ' + formatPKR(zakatDue);
            }
        }

        // Attach event listeners to all calculation inputs
        document.querySelectorAll('.calc-asset-input, .calc-liab-input, #formNisab').forEach(function(input) {
            input.addEventListener('input', recalculateLiveZakat);
            input.addEventListener('change', recalculateLiveZakat);
        });

        // "Sync Live Figures" Button Handler
        document.getElementById('btnSyncLiveData').addEventListener('click', function() {
            if (confirm('Refill Inventory (Rs. ' + LIVE_INVENTORY + '), Customer Receivables (Rs. ' + LIVE_CUST_DUE + '), and Supplier Payables (Rs. ' + LIVE_SUPP_DUE + ') from live store data?')) {
                document.getElementById('formInventory').value = LIVE_INVENTORY.toFixed(2);
                document.getElementById('formReceivable').value = LIVE_CUST_DUE.toFixed(2);
                document.getElementById('formSupplierPayable').value = LIVE_SUPP_DUE.toFixed(2);
                recalculateLiveZakat();
            }
        });

        // "Pay Full Remaining" shortcut in modal
        const btnPayFull = document.getElementById('btnPayFullRemaining');
        if (btnPayFull) {
            btnPayFull.addEventListener('click', function() {
                const currentRemaining = <?= json_encode((float)$val_remaining_due) ?>;
                document.getElementById('modalAmount').value = currentRemaining.toFixed(2);
            });
        }

        // Open Payment Modal for specific historical year
        function openPaymentForYear(recordId, year, remaining) {
            document.getElementById('modalRecordId').value = recordId;
            document.getElementById('modalYearLabel').textContent = year;
            document.getElementById('modalRemainingLabel').textContent = formatPKR(remaining);
            document.getElementById('modalAmount').value = remaining.toFixed(2);
            const modal = new bootstrap.Modal(document.getElementById('payZakatModal'));
            modal.show();
        }

        // Initial Calculation Trigger on Page Load
        recalculateLiveZakat();
    </script>
</body>
</html>

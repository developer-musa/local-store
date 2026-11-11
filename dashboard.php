<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

// Initialize variables
$total_products = 0;
$total_stock = 0;
$today_sales = 0.00;
$today_profit = 0.00;
$weekly_sales = 0.00;
$weekly_profit = 0.00;
$total_customers = 0;
$total_due = 0.00;
$db_error = "";
$recent_sales = [];
$edit_bills = [];
$slider_products = [];

try {
    // 1. Query Dashboard Summary metrics strictly from DB
    $metrics = getStoreDashboardMetrics($pdo);
    $total_products  = $metrics['total_products'];
    $total_stock     = $metrics['total_stock'];
    $today_sales     = $metrics['today_sales'];
    $today_profit    = $metrics['today_profit'];
    $weekly_sales    = $metrics['weekly_sales'];
    $weekly_profit   = $metrics['weekly_profit'];
    $total_customers = $metrics['total_customers'];
    $total_due       = $metrics['total_due'];
    $total_supplier_due = (float)($metrics['total_supplier_due'] ?? 0.00);
    $zakat_summary   = getZakatDashboardSummary($pdo);

    // Customer Returns summary strictly from returns table for current month
    $stmt_cust_returns = $pdo->query("SELECT 
        COUNT(id) AS month_returns_count,
        COALESCE(SUM(returned_quantity), 0) AS month_returns_qty,
        COALESCE(SUM(return_amount), 0.00) AS month_returns_amount
        FROM returns 
        WHERE MONTH(return_date) = MONTH(CURDATE()) AND YEAR(return_date) = YEAR(CURDATE())");
    $cust_returns_summary = $stmt_cust_returns->fetch();
    $month_return_count  = (int)($cust_returns_summary['month_returns_count'] ?? 0);
    $month_return_qty    = (int)($cust_returns_summary['month_returns_qty'] ?? 0);
    $month_return_amount = (float)($cust_returns_summary['month_returns_amount'] ?? 0.00);

    // Temporary Customer Bills summary
    $temp_bills_summary = getTemporaryBillsSummary($pdo);
    $temp_bills_count   = $temp_bills_summary['active_count'];
    $temp_bills_qty     = $temp_bills_summary['active_qty'];
    $temp_bills_amount  = $temp_bills_summary['active_amount'];

    // 2. Query Recent Sales for activity overview
    $stmt_recent = $pdo->query("SELECT id, product_name, quantity, sale_price, total, discount, profit, customer_name, payment_type, sale_date FROM sales ORDER BY sale_date DESC, id DESC LIMIT 10");
    $recent_sales = $stmt_recent->fetchAll();

    // 3. Query sales bills from the LAST 5 DAYS ONLY for the Edit Bill card
    $stmt_edit_bills = $pdo->prepare("SELECT 
        COALESCE(NULLIF(invoice_number, ''), CONCAT('INV-', LPAD(id, 6, '0'))) AS invoice_number,
        customer_id,
        COALESCE(NULLIF(TRIM(customer_name), ''), 'Walk-in Customer') AS customer_name,
        COALESCE(TRIM(customer_phone), '') AS customer_phone,
        payment_type,
        MIN(sale_date) AS original_sale_date,
        COUNT(id) AS item_count,
        SUM(sale_price * quantity) AS sub_total,
        SUM(discount) AS discount,
        SUM(total) AS grand_total
    FROM sales
    WHERE sale_date >= DATE_SUB(NOW(), INTERVAL 5 DAY)
    GROUP BY invoice_number
    ORDER BY original_sale_date DESC");
    $stmt_edit_bills->execute();
    $raw_edit_bills = $stmt_edit_bills->fetchAll();

    $edit_bills = [];
    $now_ts = time();
    $five_days_total_amount = 0.00;

    foreach ($raw_edit_bills as $b) {
        $sale_ts = strtotime($b['original_sale_date']);
        $diff_sec = $now_ts - $sale_ts;

        // Strict 5 days limit: Skip any bill older than 5 days (5 * 86400 seconds)
        if ($diff_sec > (5 * 86400)) {
            continue;
        }

        $sec_rem = (5 * 86400) - $diff_sec;
        $days_rem = (int)floor($sec_rem / 86400);
        $hrs_rem = (int)floor(($sec_rem % 86400) / 3600);

        $b['time_remaining_badge'] = ($days_rem > 0) ? "{$days_rem}d {$hrs_rem}h left" : "{$hrs_rem}h left";
        $b['formatted_sale_date'] = date('d M Y, h:i A', $sale_ts);
        $b['grand_total'] = (float)$b['grand_total'];
        $five_days_total_amount += $b['grand_total'];

        $edit_bills[] = $b;
    }

    // 4. Query all products for Product Auto Slider (At the bottom of Dashboard)
    $stmt_slider = $pdo->query("SELECT id, name, barcode, sale_price, quantity, image FROM products ORDER BY id DESC");
    $slider_products = $stmt_slider->fetchAll();

} catch (PDOException $e) {
    $db_error = "Database Query Error: " . $e->getMessage();
}

// Flash notification messages
$message = "";
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'added') {
        $message = "Product was successfully added to inventory!";
    } elseif ($_GET['msg'] === 'updated') {
        $message = "Product was successfully updated!";
    } elseif ($_GET['msg'] === 'deleted') {
        $message = "Product was successfully deleted from inventory!";
    }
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
    <title>Dashboard &mdash; <?= htmlspecialchars($brand_title ?? 'Abbas Wholesale') ?></title>
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        /* ===================================================
           PREMIUM DASHBOARD SUMMARY SECTION (SAAS REDESIGN)
           =================================================== */
        .dashboard-summary-section {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            box-shadow: 0 0 35px #f8fafc;
            background: #ffffff;
            border-radius: 22px;
            padding: 2rem;
            box-shadow: 0 10px 30px -5px rgba(15, 23, 42, 0.04), 0 2px 8px -2px rgba(15, 23, 42, 0.02);
            border: 1px solid #e2e8f0;
            margin-bottom: 2rem;
            position: relative;
        }

        .summary-section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 1.75rem;
            padding-bottom: 1.25rem;
            border-bottom: 1px solid #f1f5f9;
            flex-wrap: wrap;
            gap: 14px;
        }

        .summary-title-wrap {
            display: flex;
            align-items: center;
            gap: 14px;
        }

        .summary-header-icon {
            width: 44px;
            height: 44px;
            border-radius: 14px;
            background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.25);
            flex-shrink: 0;
        }

        .summary-section-title {
            font-size: 1.35rem;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.02em;
            margin: 0;
            line-height: 1.2;
        }

        .summary-section-subtitle {
            font-size: 0.85rem;
            color: #64748b;
            margin: 4px 0 0 0;
            font-weight: 500;
        }

        /* Live Sync Pill Badge */
        .live-sync-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            padding: 6px 14px;
            border-radius: 9999px;
            font-size: 0.825rem;
            color: #166534;
            font-weight: 600;
            box-shadow: 0 1px 3px rgba(22, 101, 52, 0.05);
        }

        .pulse-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background-color: #22c55e;
            box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.7);
            animation: pulse-green 2s infinite cubic-bezier(0.4, 0, 0.6, 1);
            flex-shrink: 0;
        }

        @keyframes pulse-green {
            0% {
                transform: scale(0.95);
                box-shadow: 0 0 0 0 rgba(34, 197, 94, 0.7);
            }
            70% {
                transform: scale(1);
                box-shadow: 0 0 0 6px rgba(34, 197, 94, 0);
            }
            100% {
                transform: scale(0.95);
                box-shadow: 0 0 0 0 rgba(34, 197, 94, 0);
            }
        }

        .live-sync-pill .sync-time {
            color: #15803d;
            font-weight: 700;
        }

        /* Responsive Grid: 4 Desktop, 2 Tablet, 1 Mobile (Exactly 8 Cards) */
        .summary-grid-8 {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 1.25rem;
        }

        @media (max-width: 1100px) {
            .summary-grid-8 {
                grid-template-columns: repeat(2, 1fr);
                gap: 1rem;
            }
        }

        @media (max-width: 600px) {
            .summary-grid-8 {
                grid-template-columns: 1fr;
                gap: 0.85rem;
            }
            .dashboard-summary-section {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            box-shadow: 0 0 35px #f8fafc;
                padding: 1.25rem;
                border-radius: 18px;
            }
        }

        /* Modern Premium Summary Card */
        .summary-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 20px;
            padding: 1.35rem 1.4rem;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
            box-shadow: 0 3px 12px rgba(15, 23, 42, 0.03);
            transition: all 0.28s cubic-bezier(0.4, 0, 0.2, 1);
            min-height: 148px;
        }

        /* Top Accent Glow Bar */
        .summary-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3.5px;
            background: var(--card-accent, #4f46e5);
            opacity: 0.85;
            transition: height 0.25s ease, opacity 0.25s ease;
        }

        .summary-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 14px 28px -4px rgba(15, 23, 42, 0.08), 0 4px 10px -2px rgba(15, 23, 42, 0.03);
            border-color: var(--card-border-hover, #cbd5e1);
            background: #ffffff;
        }

        .summary-card:hover::before {
            height: 4.5px;
            opacity: 1;
        }

        /* Card Top Header: Label + Icon */
        .summary-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 0.85rem;
        }

        .summary-card-label {
            font-size: 0.785rem;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            line-height: 1.3;
        }

        /* Modern Centered Rounded Icon Container */
        .summary-icon-box {
            width: 44px;
            height: 44px;
            border-radius: 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            background: var(--icon-bg, #f1f5f9);
            color: var(--icon-color, #475569);
            flex-shrink: 0;
            transition: transform 0.28s ease;
            border: 1px solid var(--icon-border, transparent);
        }

        .summary-card:hover .summary-icon-box {
            transform: scale(1.08) rotate(2deg);
        }

        /* Card Bottom Content: Value & Subtext/Action */
        .summary-card-bottom {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .summary-value {
            font-size: 1.65rem;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.03em;
            line-height: 1.2;
            word-break: break-word;
        }

        .summary-subtext {
            font-size: 0.75rem;
            color: #94a3b8;
            font-weight: 500;
            margin-top: 2px;
        }

        /* Eye Button for Profit Privacy */
        .profit-value-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .profit-mask-text {
            cursor: pointer;
            letter-spacing: 0.08em;
            user-select: none;
            transition: opacity 0.2s ease;
        }

        .profit-mask-text:hover {
            opacity: 0.8;
        }

        .btn-profit-eye {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 32px;
            height: 32px;
            border-radius: 9px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            color: #64748b;
            cursor: pointer;
            padding: 0;
            font-size: 0.95rem;
            transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
            flex-shrink: 0;
        }

        .btn-profit-eye:hover {
            background: #f8fafc;
            color: #FFFFFF;
            border-color: #cbd5e1;
            transform: scale(1.06);
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.07);
        }

        .btn-profit-eye:active {
            transform: scale(0.95);
        }

        /* Professional Financial Color System Specific Classes */
        /* 1. Total Products: Soft Blue/Purple */
        .card-products {
            --card-accent: linear-gradient(90deg, #6366f1, #818cf8);
            --card-border-hover: #c7d2fe;
            --icon-bg: #eef2ff;
            --icon-color: #4f46e5;
            --icon-border: #e0e7ff;
        }

        /* 2. Total Stock: Soft Green */
        .card-stock {
            --card-accent: linear-gradient(90deg, #10b981, #34d399);
            --card-border-hover: #a7f3d0;
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
            --icon-border: #d1fae5;
        }

        /* 3. Today's Sales: Soft Cyan/Blue */
        .card-today-sales {
            --card-accent: linear-gradient(90deg, #0284c7, #38bdf8);
            --card-border-hover: #bae6fd;
            --icon-bg: #f0f9ff;
            --icon-color: #0284c7;
            --icon-border: #e0f2fe;
        }

        /* 4. Today's Profit: Soft Green */
        .card-today-profit {
            --card-accent: linear-gradient(90deg, #059669, #10b981);
            --card-border-hover: #a7f3d0;
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
            --icon-border: #d1fae5;
        }

        /* 5. Weekly Sales: Soft Indigo/Blue */
        .card-weekly-sales {
            --card-accent: linear-gradient(90deg, #4338ca, #6366f1);
            --card-border-hover: #c7d2fe;
            --icon-bg: #eef2ff;
            --icon-color: #4338ca;
            --icon-border: #e0e7ff;
        }

        /* 5. Weekly Profit: Soft Purple */
        .card-weekly-profit {
            --card-accent: linear-gradient(90deg, #7e22ce, #a855f7);
            --card-border-hover: #e9d5ff;
            --icon-bg: #faf5ff;
            --icon-color: #7e22ce;
            --icon-border: #f3e8ff;
        }

        /* 6. Total Customers: Soft Cyan */
        .card-customers {
            --card-accent: linear-gradient(90deg, #0891b2, #06b6d4);
            --card-border-hover: #a5f3fc;
            --icon-bg: #ecfeff;
            --icon-color: #0891b2;
            --icon-border: #cffafe;
        }

        /* 7. Total Due/Credit: Soft Red */
        .card-due {
            --card-accent: linear-gradient(90deg, #dc2626, #f87171);
            --card-border-hover: #fecaca;
            --icon-bg: #fef2f2;
            --icon-color: #dc2626;
            --icon-border: #fee2e2;
        }

        .card-due.due-cleared {
            --card-accent: linear-gradient(90deg, #059669, #34d399);
            --card-border-hover: #a7f3d0;
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
            --icon-border: #d1fae5;
        }

        /* 8. Monthly Sale Record Card */
        .card-monthly-sales {
            --card-accent: linear-gradient(90deg, #4f46e5, #06b6d4);
            --card-border-hover: #c7d2fe;
            --icon-bg: #eef2ff;
            --icon-color: #4f46e5;
            --icon-border: #e0e7ff;
        }

        /* 9. Wholesale Khata Card (Soft Amber/Orange) */
        .card-wholesale-khata {
            --card-accent: linear-gradient(90deg, #ea580c, #f97316);
            --card-border-hover: #fed7aa;
            --icon-bg: #fff7ed;
            --icon-color: #ea580c;
            --icon-border: #ffedd5;
        }

        .card-wholesale-khata.due-cleared {
            --card-accent: linear-gradient(90deg, #059669, #34d399);
            --card-border-hover: #a7f3d0;
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
            --icon-border: #d1fae5;
        }

        /* 10. Zakat (زکوٰۃ) Card */
        .card-zakat {
            --card-accent: linear-gradient(90deg, #059669, #10b981);
            --card-border-hover: #a7f3d0;
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
            --icon-border: #d1fae5;
        }

        .card-zakat.zakat-due-pending {
            --card-accent: linear-gradient(90deg, #d97706, #f59e0b);
            --card-border-hover: #fde68a;
            --icon-bg: #fffbeb;
            --icon-color: #d97706;
            --icon-border: #fef3c7;
        }

        .card-zakat.zakat-cleared {
            --card-accent: linear-gradient(90deg, #0284c7, #38bdf8);
            --card-border-hover: #bae6fd;
            --icon-bg: #f0f9ff;
            --icon-color: #0284c7;
            --icon-border: #e0f2fe;
        }

        /* 11. Customer Return (سیل واپسی) Card */
        .card-customer-return {
            --card-accent: linear-gradient(90deg, #dc2626, #ef4444);
            --card-border-hover: #fca5a5;
            --icon-bg: #fef2f2;
            --icon-color: #dc2626;
            --icon-border: #fee2e2;
        }

        /* 12. Temporary Customer Bill Card */
        .card-temp-bill {
            --card-accent: linear-gradient(90deg, #0284c7, #06b6d4);
            --card-border-hover: #bae6fd;
            --icon-bg: #f0f9ff;
            --icon-color: #0284c7;
            --icon-border: #e0f2fe;
        }

        /* 13. Edit Bill Card (Soft Indigo/Blue) */
        .card-edit-bill {
            --card-accent: linear-gradient(90deg, #4338ca, #6366f1);
            --card-border-hover: #c7d2fe;
            --icon-bg: #eef2ff;
            --icon-color: #4338ca;
            --icon-border: #e0e7ff;
        }

        /* Quick Action Banner */
        .quick-actions-bar {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
            margin-bottom: 2rem;
        }

        .quick-action-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
            color: #FFFFFF;
            font-weight: 700;
            font-size: 0.95rem;
            transition: all 0.2s ease;
            box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }

        .quick-action-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 15px rgba(0,0,0,0.08);
            border-color: #3b82f6;
            color: #2563eb;
        }

        .quick-action-icon {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            flex-shrink: 0;
        }

        /* Full Width Recent Sales Card */
        .dash-card {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 20px rgba(0,0,0,0.05);
            overflow: hidden;
            margin-bottom: 2rem;
        }

        .dash-card-header {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: #f8fafc;
        }

        .dash-card-title {
            font-size: 1.15rem;
            font-weight: 800;
            color: #FFFFFF;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        
        .search-input-box {
            border: red;
            position: relative;
            display: flex;
            align-items: center;
        }
        /* ===================================================
           EDIT BILL CARD (DESIGNED SIMILAR TO WEEKLY SALE)
           =================================================== */
        .edit-bill-card {
            background: #ffffff;
            border-radius: 18px;
            box-shadow: 0 4px 20px rgba(15, 23, 42, 0.05), 0 1px 3px rgba(15, 23, 42, 0.02);
            border: 1px solid #e2e8f0;
            margin-bottom: 2rem;
            position: relative;
            overflow: hidden;
        }

        .edit-bill-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #4338ca, #6366f1);
        }

        .edit-bill-card .card-header {
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
        }

        .table-sales th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            padding: 13px 18px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }

        .table-sales td {
            padding: 13px 18px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.885rem;
        }

        .table-sales tbody tr:hover {
            background-color: #f8fafc;
        }

        .bill-number-badge {
            font-family: monospace;
            font-size: 0.925rem;
            font-weight: 700;
            color: #4338ca;
            background: #eef2ff;
            padding: 5px 12px;
            border-radius: 7px;
            border: 1px solid #e0e7ff;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            transition: all 0.2s;
        }

        .bill-number-badge:hover {
            background: #e0e7ff;
            color: #312e81;
        }

        .btn-edit-bill-action {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: linear-gradient(135deg, #4338ca 0%, #6366f1 100%);
            color: #ffffff;
            border: none;
            border-radius: 8px;
            padding: 7px 15px;
            font-size: 0.825rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: all 0.2s;
            box-shadow: 0 2px 6px rgba(67, 56, 202, 0.25);
            white-space: nowrap;
        }

        .btn-edit-bill-action:hover {
            opacity: 0.92;
            transform: translateY(-1px);
            color: #ffffff;
        }

    
        .summary-card { background: #ffffff !important; border-color: #e2e8f0 !important; }
        .summary-card:hover { background: #22073D !important; border-color: #2563eb !important; }
        .quick-action-card { background: #ffffff !important; border-color: #e2e8f0 !important; color: #FFFFFF !important; }
        .quick-action-card:hover { background: #f8fafc !important; border-color: #2563eb !important; color: #FFFFFF !important; }
        .btn-profit-eye { background: #f8fafc !important; border-color: #1e40af !important; color: #64748b !important; }
        .btn-profit-eye:hover { background: #3B0E62 !important; color: #FFFFFF !important; }


        .dashboard-summary-section {
            background: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 16px !important;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04) !important;
            padding: 24px !important;
        }

        .summary-card {
            background: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 14px !important;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04) !important;
        }

        .summary-card:hover {
            border-color: #cbd5e1 !important;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05) !important;
            transform: translateY(-1px) !important;
        }

        .quick-action-card {
            background: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 12px !important;
            color: #0f172a !important;
            font-weight: 600 !important;
            box-shadow: 0 1px 2px rgba(0,0,0,0.04) !important;
        }

        .quick-action-card:hover {
            background: #f8fafc !important;
            border-color: #2563eb !important;
            color: #2563eb !important;
        }

        .dash-card {
            background: #ffffff !important;
            border: 1px solid #e2e8f0 !important;
            border-radius: 16px !important;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04) !important;
        }

        .dash-card-header {
            background: #ffffff !important;
            border-bottom: 1px solid #f1f5f9 !important;
        }

        .table-sales th {
            background-color: #f8fafc !important;
            color: #475569 !important;
            border-bottom: 1.5px solid #e2e8f0 !important;
        }

        .table-sales td {
            background-color: #ffffff !important;
            color: #0f172a !important;
            border-bottom: 1px solid #f1f5f9 !important;
        }

        .table-sales tbody tr:hover {
            background-color: #f8fafc !important;
        }
</style>
</head>
<body>

    <!-- Top Navigation Bar -->
    <header class="navbar">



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
            <a href="wholesale_khata.php" class="nav-link <?= in_array($current_page, ['wholesale_khata.php', 'supplier_khata.php']) ? 'active' : '' ?>"><i class="bi bi-truck"></i> Wholesale Khata</a>
            <a href="zakat.php" class="nav-link <?= $current_page === 'zakat.php' ? 'active' : '' ?>"><i class="bi bi-moon-stars"></i> Zakat (زکوٰۃ)</a>
            
            <?php if ($is_admin): ?>
                <a href="settings.php" class="nav-link <?= $current_page === 'settings.php' ? 'active' : '' ?>"><i class="bi bi-gear"></i> Settings</a>
            <?php endif; ?>

            <?php if ($is_logged_in): ?>
                <a href="logout.php" class="nav-link text-danger d-inline-flex align-items-center gap-1 fw-bold" title="Logout from system" style="margin-left: 2px;">
                    <i class="bi bi-box-arrow-right"></i> Logout
                </a>
            <?php endif; ?>
        </nav>
    </div>
</header>

    

    <!-- Main Content Container -->
    <main class="container">
                                 
        <!-- ==========================================
             CURRENT SALE (FULL DASHBOARD WIDTH ACTION)
             ========================================== -->
        <div class="mb-4 w-100">
            <a href="current_sale.php" class="btn btn-primary w-100 d-flex align-items-center justify-content-center gap-2 py-3 fw-bold text-decoration-none shadow-sm" style="width: 100%; border-radius: 14px; font-size: 1.15rem; background: linear-gradient(135deg, #4f70b8 0%, #1d4ed8 100%); border: none; letter-spacing: 0.01em; box-shadow: 0 4px 16px rgba(37, 99, 235, 0.25); transition: all 0.2s ease;">
                <i class="bi bi-cart-plus-fill fs-5"></i>
                <span>Current Sale</span>
            </a>
        </div><hr>
            <div class="mb-4 w-100">
            <a href="temporary_bills.php" class="btn btn-primary w-100 d-flex align-items-center justify-content-center gap-2 py-3 fw-bold text-decoration-none shadow-sm" style="width: 100%; border-radius: 14px; font-size: 1.15rem; background: linear-gradient(135deg, #4f70b8 0%, #8e9fce 100%); border: none; letter-spacing: 0.01em; box-shadow: 0 4px 16px rgba(37, 99, 235, 0.25); transition: all 0.2s ease;">
               <i class="bi bi-file-earmark-text"></i>
                <span> Temporary Bill</span>
            </a>
        </div>



        <!-- Flash Success Notification -->
        <?php if (!empty($message)): ?>
            <div class="alert alert-success">
                <span><strong>Success!</strong> <?= htmlspecialchars($message) ?></span>
                <button type="button" class="alert-close">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Database Error Notification -->
        <?php if (!empty($db_error)): ?>
            <div class="alert alert-danger">
                <span><?= htmlspecialchars($db_error) ?></span>
                <button type="button" class="alert-close">&times;</button>
            </div>
        <?php endif; ?>


        <!-- ==========================================
             1. SEPARATE DASHBOARD SUMMARY SECTION
             ========================================== -->
        <section class="dashboard-summary-section">
            <div class="summary-section-header">
                <div class="summary-title-wrap">
                    <div class="summary-header-icon">
                        <i class="bi bi-bar-chart-fill"></i>
                    </div>
                    <div>
                        <h3 class="summary-section-title">Business & Financial Summary</h3>
                        <p class="summary-section-subtitle">Live dynamic calculations from database records</p>
                    </div>
                </div>
                <div class="live-sync-pill">
                    <span class="pulse-dot"></span>
                    <span>Live Sync:</span>
                    <span class="sync-time"><?= date('d M Y, h:i A') ?></span>
                </div>
            </div>

            <!-- 7 Dynamic Summary Cards Grid -->

           
            <div class="summary-grid-8">
                <!-- 1. Total Products (Soft Blue/Purple) -->
                <div class="summary-card card-products">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Total Products</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-box-seam-fill"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsTotalProducts"><?= number_format($total_products) ?></div>
                        <div class="summary-subtext">Active catalog items</div>
                    </div>
                </div>

                <!-- 2. Today's Sales (Soft Cyan/Blue) -->
                <div class="summary-card card-today-sales">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Today's Sales</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-cart-check-fill"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsTodaySales">Rs <?= number_format($today_sales, 2) ?></div>
                        <div class="summary-subtext">Today's gross turnover</div>
                    </div>
                </div>

                <!-- 3. Today's Profit (Soft Green with Privacy Eye Toggle) -->
                <div class="summary-card card-today-profit">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Today's Profit</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-graph-up-arrow"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="profit-value-row">
                            <span class="summary-value profit-mask-text" id="todayProfitText" style="color: #059669;" title="Click to view/hide">••••••</span>
                            <button type="button" id="todayProfitEyeBtn" class="btn-profit-eye" data-profit="Rs <?= number_format($today_profit, 2) ?>" title="Click to view profit" aria-label="Toggle Today's Profit">
                                <span id="todayProfitEyeIcon"><i class="bi bi-eye-fill"></i></span>
                            </button>
                        </div>
                        <div class="summary-subtext">Net earnings today</div>
                    </div>
                </div>

                <!-- 4. Weekly Sales (Soft Indigo/Blue) -->
                <div class="summary-card card-weekly-sales">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Weekly Sales</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-calendar2-week-fill"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsWeeklySales">Rs <?= number_format($weekly_sales, 2) ?></div>
                        <div class="summary-subtext">Current week revenue</div>
                    </div>
                </div>

                <!-- 5. Weekly Profit (Soft Purple with Privacy Eye Toggle) -->
                <div class="summary-card card-weekly-profit">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Weekly Profit</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-pie-chart-fill"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="profit-value-row">
                            <span class="summary-value profit-mask-text" id="weeklyProfitText" style="color: #7e22ce;" title="Click to view/hide">••••••</span>
                            <button type="button" id="weeklyProfitEyeBtn" class="btn-profit-eye" data-profit="Rs <?= number_format($weekly_profit, 2) ?>" title="Click to view profit" aria-label="Toggle Weekly Profit">
                                <span id="weeklyProfitEyeIcon"><i class="bi bi-eye-fill"></i></span>
                            </button>
                        </div>
                        <div class="summary-subtext">Net weekly earnings</div>
                    </div>
                </div>

                <!-- 6. Total Customers (Soft Cyan) -->
                <div class="summary-card card-customers">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Total Customers</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-people-fill"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsTotalCustomers"><?= number_format($total_customers) ?></div>
                        <div class="summary-subtext">Registered customer accounts</div>
                    </div>
                </div>

                <!-- 7. Total Due / Credit (Soft Red) -->
                <div class="summary-card card-due <?= $total_due <= 0.0001 ? 'due-cleared' : '' ?>">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Total Due / Credit</span>
                        <div class="summary-icon-box">
                            <i class="bi <?= $total_due > 0.0001 ? 'bi-journal-x' : 'bi-journal-check' ?>"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsTotalDue" style="<?= $total_due > 0.0001 ? 'color: #dc2626;' : 'color: #059669;' ?>">
                            Rs <?= number_format($total_due, 2) ?>
                        </div>
                        <div class="summary-subtext"><?= $total_due > 0.0001 ? 'Pending receivables' : 'All balances settled' ?></div>
                    </div>
                </div>

                <!-- 8. Monthly Sale Record -->
                <div class="summary-card card-monthly-sales">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Monthly Sale Record</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-calendar3-range-fill"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-subtext" style="font-size: 0.825rem; color: #475569; margin-bottom: 0.85rem; line-height: 1.35;">
                            View monthly sales, profit and daily records
                        </div>
                        <a href="monthly_sales.php" class="btn btn-sm btn-primary w-100 d-inline-flex align-items-center justify-content-center gap-2 fw-semibold" style="border-radius: 9px; padding: 7px 12px; font-size: 0.85rem; background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%); border: none; box-shadow: 0 2px 6px rgba(79, 70, 229, 0.25);">
                            <span>Open Monthly Sale Record</span>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </div>
                </div>

                <!-- 9. Wholesale Khata (Supplier Credit Ledger) -->
                <div class="summary-card card-wholesale-khata <?= $total_supplier_due <= 0.0001 ? 'due-cleared' : '' ?>">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Wholesale Khata</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-truck"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsSupplierDue" style="<?= $total_supplier_due > 0.0001 ? 'color: #ea580c;' : 'color: #059669;' ?>">
                            Rs <?= number_format($total_supplier_due, 2) ?>
                        </div>
                        <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                            Track supplier purchases, payments and outstanding dues
                        </div>
                        <a href="wholesale_khata.php" class="btn btn-sm btn-outline-warning w-100 d-inline-flex align-items-center justify-content-center gap-2 fw-semibold" style="border-radius: 9px; padding: 7px 12px; font-size: 0.85rem; border-color: #ea580c; color: #ea580c; background-color: #fff7ed;">
                            <span>Open Wholesale Khata</span>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </div>
                </div>

                <!-- 10. Zakat (زکوٰۃ) -->
                <div class="summary-card card-zakat <?= (!$zakat_summary['has_record']) ? '' : (($zakat_summary['status'] === 'paid' || $zakat_summary['status'] === 'below_nisab') ? 'zakat-cleared' : 'zakat-due-pending') ?>">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Zakat (زکوٰۃ)</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-moon-stars"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <?php if (!$zakat_summary['has_record']): ?>
                            <div class="summary-value" id="statsZakatDue" style="color: #64748b; font-size: 1.25rem;">Not Calculated</div>
                        <?php elseif ($zakat_summary['status'] === 'below_nisab'): ?>
                            <div class="summary-value" id="statsZakatDue" style="color: #0284c7; font-size: 1.25rem;">Below Nisab</div>
                        <?php elseif ($zakat_summary['status'] === 'paid'): ?>
                            <div class="summary-value" id="statsZakatDue" style="color: #059669;">Rs 0.00</div>
                        <?php else: ?>
                            <div class="summary-value" id="statsZakatDue" style="color: #ea580c;">Rs <?= number_format($zakat_summary['remaining_due'], 2) ?></div>
                        <?php endif; ?>
                        <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                            Calculate and track annual Zakat
                        </div>
                        <a href="zakat.php" class="btn btn-sm btn-outline-success w-100 d-inline-flex align-items-center justify-content-center gap-2 fw-semibold" style="border-radius: 9px; padding: 7px 12px; font-size: 0.85rem; border-color: #059669; color: #059669; background-color: #ecfdf5;">
                            <span>Open Zakat</span>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </div>
                </div>

                <!-- 11. Customer Return (سیل واپسی) -->
                <div class="summary-card card-customer-return" onclick="window.location.href='customer_sale_return.php'" style="cursor: pointer;">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Customer Return</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-arrow-return-left"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <?php if ($month_return_count > 0): ?>
                            <div class="summary-value" id="statsCustomerReturns" style="color: #dc2626;">Rs <?= number_format($month_return_amount, 2) ?></div>
                            <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                                <?= $month_return_count ?> return(s) (<?= $month_return_qty ?> units) this month
                            </div>
                        <?php else: ?>
                            <div class="summary-value" id="statsCustomerReturns" style="color: #059669; font-size: 1.25rem;">0 Returns</div>
                            <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                                Process customer returns & restock
                            </div>
                        <?php endif; ?>
                        <a href="customer_sale_return.php" class="btn btn-sm btn-outline-danger w-100 d-inline-flex align-items-center justify-content-center gap-2 fw-semibold" style="border-radius: 9px; padding: 7px 12px; font-size: 0.85rem; border-color: #dc2626; color: #dc2626; background-color: #fef2f2;" onclick="event.stopPropagation();">
                            <span>Open Customer Return</span>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </div>
                </div>

                <!-- 12. Temporary Customer Bill (عارضی بل / کوٹیشن) -->
                <div class="summary-card card-temp-bill" onclick="window.location.href='temporary_bills.php'" style="cursor: pointer;">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Temporary Customer Bill</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-file-earmark-text"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <?php if ($temp_bills_count > 0): ?>
                            <div class="summary-value" id="statsTempBills" style="color: #0284c7;">Rs <?= number_format($temp_bills_amount, 2) ?></div>
                            <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                                <?= $temp_bills_count ?> active estimate(s) (<?= $temp_bills_qty ?> items)
                            </div>
                        <?php else: ?>
                            <div class="summary-value" id="statsTempBills" style="color: #059669; font-size: 1.25rem;">0 Estimates</div>
                            <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                                Create quotations & temporary bills
                            </div>
                        <?php endif; ?>
                        <a href="temporary_bills.php" class="btn btn-sm btn-outline-info w-100 d-inline-flex align-items-center justify-content-center gap-2 fw-semibold" style="border-radius: 9px; padding: 7px 12px; font-size: 0.85rem; border-color: #0284c7; color: #0284c7; background-color: #f0f9ff;" onclick="event.stopPropagation();">
                            <span>Open Temporary Bill</span>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </div>
                </div>

                <!-- 13. Edit Bill (Last 5 Days) -->
                <div class="summary-card card-edit-bill" onclick="window.location.href='edit_bill.php'" style="cursor: pointer;">
                    <div class="summary-card-top">
                        <span class="summary-card-label">Edit Bill</span>
                        <div class="summary-icon-box">
                            <i class="bi bi-receipt-cutoff"></i>
                        </div>
                    </div>
                    <div class="summary-card-bottom">
                        <div class="summary-value" id="statsEditBills" style="color: #4338ca;">
                            <?= number_format(count($edit_bills)) ?> Bills
                        </div>
                        <div class="summary-subtext" style="font-size: 0.8rem; color: #64748b; margin-bottom: 0.75rem; line-height: 1.3;">
                            Edit sales bills from the last 5 days
                        </div>
                        <a href="edit_bill.php" class="btn btn-sm btn-primary w-100 d-inline-flex align-items-center justify-content-center gap-2 fw-semibold" style="border-radius: 9px; padding: 7px 12px; font-size: 0.85rem; background: linear-gradient(135deg, #4338ca 0%, #6366f1 100%); border: none; box-shadow: 0 2px 6px rgba(67, 56, 202, 0.25);" onclick="event.stopPropagation();">
                            <span>Edit Bill</span>
                            <i class="bi bi-arrow-right"></i>
                        </a>
                    </div>
                </div>

            </div>
        </section>


        <!-- ==========================================
             2. QUICK ACTION SHORTCUTS
             ========================================== -->
        <div class="quick-actions-bar">
            <a href="temporary_bills.php" class="quick-action-card" style="border-left: 4px solid #0284c7;">
                <div class="quick-action-icon" style="background: #f0f9ff; color: #0284c7;">📝</div>
                <div>
                    <div>Temporary Bill</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Quotations & estimates</div>
                </div>
            </a>
            <a href="customer_sale_return.php" class="quick-action-card" style="border-left: 4px solid #ef4444;">
                <div class="quick-action-icon" style="background: #fef2f2; color: #dc2626;">↩️</div>
                <div>
                    <div>Customer Return</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Sale return & restock</div>
                </div>
            </a>
            <a href="wholesale_khata.php" class="quick-action-card" style="border-left: 4px solid #ea580c;">
                <div class="quick-action-icon" style="background: #fff7ed; color: #ea580c;">🚚</div>
                <div>
                    <div>Wholesale Khata</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Supplier purchases & dues</div>
                </div>
            </a>
            <a href="current_sale.php" class="quick-action-card" style="border-left: 4px solid #3b82f6;">
                <div class="quick-action-icon" style="background: #eff6ff; color: #3b82f6;">🛒</div>
                <div>
                    <div>Current Sale (POS)</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Make a new sale</div>
                </div>
            </a>
            <a href="products.php" class="quick-action-card" style="border-left: 4px solid #10b981;">
                <div class="quick-action-icon" style="background: #ecfdf5; color: #10b981;">📦</div>
                <div>
                    <div>Product Catalog</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">View & search items</div>
                </div>
            </a>
            <a href="customer_credits.php" class="quick-action-card" style="border-left: 4px solid #f59e0b;">
                <div class="quick-action-icon" style="background: #fffbeb; color: #f59e0b;">📖</div>
                <div>
                    <div>Customer Khata</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Credit & payments</div>
                </div>
            </a>
            <a href="today_sales.php" class="quick-action-card" style="border-left: 4px solid #6366f1;">
                <div class="quick-action-icon" style="background: #eef2ff; color: #6366f1;">📅</div>
                <div>
                    <div>Today's Sales</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Daily records & returns</div>
                </div>
            </a>
            <a href="weekly_sales.php" class="quick-action-card" style="border-left: 4px solid #8b5cf6;">
                <div class="quick-action-icon" style="background: #f5f3ff; color: #8b5cf6;">📊</div>
                <div>
                    <div>Weekly Sales</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Mon-Sun analytics</div>
                </div>
            </a>
            <a href="edit_bill.php" class="quick-action-card" style="border-left: 4px solid #4338ca;">
                <div class="quick-action-icon" style="background: #eef2ff; color: #4338ca;">🧾</div>
                <div>
                    <div>Edit Bill</div>
                    <div style="font-size: 0.775rem; color: #64748b; font-weight: 400;">Last 5 days bills</div>
                </div>
            </a>
        </div>

        <!-- ==========================================
             3. PRODUCT SHOWCASE AUTO-SLIDER / CAROUSEL (VERY BOTTOM - LAST SECTION)
             ========================================== -->
        <?php if (!empty($slider_products)): ?>
            <section class="product-slider-section">
                <div class="slider-section-header">
                    <div>
                        <h3 class="slider-section-title">
                            <span>🛍️</span> Products Showcase
                        </h3>
                        <div style="font-size: 0.825rem; color: #64748b; margin-top: 2px;">
                            Auto-sliding inventory catalog • Auto changes every 5 seconds
                        </div>
                    </div>
                    <div class="slider-controls">
                        <span class="slider-status-badge">
                            <i class="bi bi-arrow-repeat"></i> Auto-Slide (5s)
                        </span>
                        <button type="button" class="slider-btn" id="sliderPrevBtn" title="Previous Products" aria-label="Previous">❮</button>
                        <button type="button" class="slider-btn" id="sliderNextBtn" title="Next Products" aria-label="Next">❯</button>
                    </div>
                </div>

                <!-- Slider Viewport & Track -->
                <div class="slider-viewport" id="productSliderViewport">
                    <div class="slider-track" id="productSliderTrack">
                        <?php foreach ($slider_products as $sp): 
                            $sqty = (int)$sp['quantity'];
                            $s_isOut = ($sqty <= 0);
                            $s_isLow = ($sqty > 0 && $sqty <= 5);
                        ?>
                            <div class="slider-card" data-id="<?= (int)$sp['id'] ?>">
                                <div class="slider-card-img-wrap">
                                    <?php if (!empty($sp['image']) && file_exists(__DIR__ . '/uploads/' . $sp['image'])): ?>
                                        <img src="uploads/<?= htmlspecialchars($sp['image']) ?>" alt="<?= htmlspecialchars($sp['name']) ?>" class="slider-card-img">
                                    <?php else: ?>
                                        <div class="slider-card-placeholder">📦</div>
                                    <?php endif; ?>

                                    <span class="slider-badge <?= $s_isOut ? 'slider-badge-out' : ($s_isLow ? 'slider-badge-low' : 'slider-badge-in') ?>">
                                        <?= $s_isOut ? 'Out of Stock' : ($s_isLow ? 'Low Stock (' . $sqty . ')' : 'In Stock (' . $sqty . ')') ?>
                                    </span>
                                </div>

                                <div class="slider-card-body">
                                    <h4 class="slider-card-title" title="<?= htmlspecialchars($sp['name']) ?>">
                                        <?= htmlspecialchars($sp['name']) ?>
                                    </h4>

                                    <?php if (!empty($sp['barcode'])): ?>
                                        <div class="slider-card-barcode">
                                            📟 <?= htmlspecialchars($sp['barcode']) ?>
                                        </div>
                                    <?php endif; ?>

                                    <div class="slider-card-meta">
                                        <div>
                                            <div style="font-size: 0.725rem; color: #64748b;">Sale Price</div>
                                            <div class="slider-card-price">Rs <?= number_format((float)$sp['sale_price'], 2) ?></div>
                                        </div>
                                        <div style="text-align: right;">
                                            <div class="slider-card-stock">
                                                Qty: <strong style="color: <?= $s_isOut ? '#dc2626' : '#1e293b' ?>;"><?= number_format($sqty) ?></strong>
                                            </div>
                                            <a href="current_sale.php" class="btn-secondary" style="margin-top: 4px; padding: 4px 8px; font-size: 0.75rem; text-decoration: none; display: inline-flex; align-items: center; gap: 3px;" title="Go to Current Sale">
                                                🛒 Sell
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Navigation Indicator Dots -->
                <div class="slider-dots" id="productSliderDots"></div>
            </section>
        <?php endif; ?>

    </main>

    <script src="script.js?v=<?= time() ?>"></script>
</body>
</html>

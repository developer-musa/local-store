<?php
/**
 * Dedicated Monthly Sale Record Page
 * Abbas Wholesale / Irshad Super Store
 * 
 * Provides monthly financial details, daily sales breakdown grouped by date,
 * profit privacy controls, and date-specific line item inspections.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/config.php';

// Initialize variables
$db_error = "";
$sales_records = [];
$daily_breakdown = [];

// Determine selected month (Format: YYYY-MM, Default: Current month in Asia/Karachi)
$selected_ym = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', trim($_GET['month'])) 
    ? trim($_GET['month']) 
    : date('Y-m');

$month_timestamp = strtotime($selected_ym . '-01');
$month_title      = date('F Y', $month_timestamp); // e.g. September 2026
$month_start_dt   = $selected_ym . '-01 00:00:00';
$month_end_dt     = date('Y-m-01 00:00:00', strtotime($month_start_dt . ' +1 month'));

$prev_ym = date('Y-m', strtotime($month_start_dt . ' -1 month'));
$next_ym = date('Y-m', strtotime($month_start_dt . ' +1 month'));

// Monthly Summary Metrics
$total_sales_month      = 0.00;
$total_purchases_month  = 0.00;
$total_profit_month     = 0.00;
$total_invoices_month   = 0;
$total_customers_month  = 0;
$total_due_credit_month = 0.00;
$total_items_month      = 0;

// List of available months from sales table for the selector dropdown
$available_months = [];

try {
    // 1. Fetch all distinct months present in the sales database
    $stmt_m = $pdo->query("SELECT DISTINCT DATE_FORMAT(sale_date, '%Y-%m') AS ym FROM sales ORDER BY ym DESC");
    $db_months = $stmt_m->fetchAll(PDO::FETCH_COLUMN);

    // Ensure selected month and current month are present in the list
    $cur_ym = date('Y-m');
    $month_list = array_unique(array_filter(array_merge([$cur_ym, $selected_ym], $db_months)));
    rsort($month_list);
    $available_months = $month_list;

    // 2. Query Monthly Financial Summary
    // Total Sales, Total Purchases (Cost of Goods Sold), Total Profit, Total Invoices, Total Customers
    $summary_sql = "SELECT 
        COALESCE(SUM(total), 0.00) AS monthly_sales,
        COALESCE(SUM(profit), 0.00) AS monthly_profit,
        COALESCE(SUM(buying_price * quantity), 0.00) AS monthly_purchases,
        COALESCE(SUM(quantity), 0) AS total_items,
        COUNT(DISTINCT COALESCE(NULLIF(invoice_number, ''), CONCAT('INV-', LPAD(id, 6, '0')))) AS total_invoices,
        COUNT(DISTINCT CASE 
            WHEN customer_id IS NOT NULL AND customer_id > 0 THEN CONCAT('id_', customer_id)
            WHEN customer_name IS NOT NULL AND TRIM(customer_name) != '' THEN CONCAT('name_', TRIM(LOWER(customer_name)))
            ELSE NULL 
        END) AS total_customers_served
    FROM sales
    WHERE sale_date >= :m_start 
      AND sale_date < :m_end
      AND return_status != 'full'";

    $stmt_sum = $pdo->prepare($summary_sql);
    $stmt_sum->execute([
        ':m_start' => $month_start_dt,
        ':m_end'   => $month_end_dt
    ]);
    $month_summary = $stmt_sum->fetch();

    if ($month_summary) {
        $total_sales_month     = (float)$month_summary['monthly_sales'];
        $total_profit_month    = (float)$month_summary['monthly_profit'];
        $total_purchases_month = (float)$month_summary['monthly_purchases'];
        $total_invoices_month  = (int)$month_summary['total_invoices'];
        $total_customers_month = (int)$month_summary['total_customers_served'];
        $total_items_month     = (int)$month_summary['total_items'];
    }

    // 3. Query Monthly Due / Credit
    // Calculate credit granted during this month and payments received during this month
    $month_start_date = substr($month_start_dt, 0, 10);
    $month_end_date   = substr($month_end_dt, 0, 10);

    $cr_sql = "SELECT COALESCE(SUM((quantity - returned_quantity) * sale_price), 0.00) 
               FROM credit_transactions 
               WHERE transaction_date >= :d_start AND transaction_date < :d_end";
    $cr_stmt = $pdo->prepare($cr_sql);
    $cr_stmt->execute([':d_start' => $month_start_date, ':d_end' => $month_end_date]);
    $month_credit_created = (float)$cr_stmt->fetchColumn();

    $pm_sql = "SELECT COALESCE(SUM(amount), 0.00) 
               FROM credit_payments 
               WHERE payment_date >= :d_start AND payment_date < :d_end";
    $pm_stmt = $pdo->prepare($pm_sql);
    $pm_stmt->execute([':d_start' => $month_start_date, ':d_end' => $month_end_date]);
    $month_credit_paid = (float)$pm_stmt->fetchColumn();

    $month_net_due = max(0.00, $month_credit_created - $month_credit_paid);

    // If month credit created is 0, also fetch current overall store due for informative context
    $overall_due_sql = "SELECT 
        COALESCE(SUM(GREATEST(0.00, customer_credit - customer_paid)), 0.00) AS total_due
    FROM (
        SELECT 
            c.id,
            COALESCE(cr.tot_credit, 0.00) AS customer_credit,
            COALESCE(pm.tot_paid, 0.00) AS customer_paid
        FROM customers c
        LEFT JOIN (
            SELECT customer_id, SUM((quantity - returned_quantity) * sale_price) AS tot_credit
            FROM credit_transactions
            GROUP BY customer_id
        ) cr ON c.id = cr.customer_id
        LEFT JOIN (
            SELECT customer_id, SUM(amount) AS tot_paid
            FROM credit_payments
            GROUP BY customer_id
        ) pm ON c.id = pm.customer_id
    ) cust_balances";
    $store_overall_due = (float)$pdo->query($overall_due_sql)->fetchColumn();

    // Use monthly net due if active credit transactions occurred, else show current store due
    $total_due_credit_month = ($month_credit_created > 0) ? $month_net_due : $store_overall_due;

    // 4. Daily Sales Breakdown (Grouped by Date - each date appears once)
    $daily_sql = "SELECT 
        DATE(sale_date) AS sale_day,
        COUNT(DISTINCT COALESCE(NULLIF(invoice_number, ''), CONCAT('INV-', LPAD(id, 6, '0')))) AS invoice_count,
        COALESCE(SUM(quantity), 0) AS total_items,
        COALESCE(SUM(total), 0.00) AS daily_sales,
        COALESCE(SUM(profit), 0.00) AS daily_profit
    FROM sales
    WHERE sale_date >= :m_start 
      AND sale_date < :m_end
      AND return_status != 'full'
    GROUP BY DATE(sale_date)
    ORDER BY sale_day DESC";

    $stmt_daily = $pdo->prepare($daily_sql);
    $stmt_daily->execute([
        ':m_start' => $month_start_dt,
        ':m_end'   => $month_end_dt
    ]);
    $daily_breakdown = $stmt_daily->fetchAll();

} catch (PDOException $e) {
    $db_error = "Database Query Error: " . $e->getMessage();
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
        /* ===================================================
           DEDICATED MONTHLY SALES RECORD STYLES
           =================================================== */
        body {
            background-color: #f8fafc;
            color: #FFFFFF;
        }

        .page-header-container {
            background: #ffffff;
            border-radius: 18px;
            padding: 1.5rem 1.75rem;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.03);
            margin-bottom: 1.75rem;
        }

        .page-heading-title {
            font-size: 1.6rem;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.025em;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .page-heading-subtitle {
            font-size: 0.885rem;
            color: #64748b;
            margin: 4px 0 0 0;
            font-weight: 500;
        }

        /* Month Selector Control */
        .month-selector-card {
            background: #f8fafc;
            padding: 6px 8px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .month-nav-btn {
            width: 34px;
            height: 34px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            color: #64748b;
            text-decoration: none;
            font-size: 0.9rem;
            transition: all 0.2s ease;
        }

        .month-nav-btn:hover {
            background: #4f46e5;
            color: #ffffff;
            border-color: #4f46e5;
            transform: translateY(-1px);
        }

        .month-select-dropdown {
            font-size: 0.9rem;
            font-weight: 700;
            color: #FFFFFF;
            background-color: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 6px 12px;
            cursor: pointer;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
            min-width: 170px;
        }

        .month-select-dropdown:focus {
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.15);
            outline: none;
        }

        /* 6 Monthly Summary Cards Grid */
        .summary-grid-6 {
            display: grid;
            grid-template-columns: repeat(6, 1fr);
            gap: 1rem;
            margin-bottom: 2rem;
        }

        @media (max-width: 1280px) {
            .summary-grid-6 {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        @media (max-width: 768px) {
            .summary-grid-6 {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 480px) {
            .summary-grid-6 {
                grid-template-columns: 1fr;
            }
        }

        /* Summary Card Design */
        .monthly-stat-card {
            background: #ffffff;
            border: 1px solid #e8ecf2;
            border-radius: 16px;
            padding: 1.25rem 1.2rem;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
            transition: all 0.25s ease;
            min-height: 140px;
        }

        .monthly-stat-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3.5px;
            background: var(--stat-accent, #4f46e5);
            opacity: 0.9;
        }

        .monthly-stat-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 22px -4px rgba(15, 23, 42, 0.08);
            border-color: #cbd5e1;
        }

        .stat-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 0.65rem;
        }

        .stat-card-label {
            font-size: 0.765rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #64748b;
        }

        .stat-card-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            background: var(--icon-bg, #eff6ff);
            color: var(--icon-color, #2563eb);
            flex-shrink: 0;
        }

        .stat-card-val {
            font-size: 1.45rem;
            font-weight: 800;
            color: #FFFFFF;
            letter-spacing: -0.02em;
            line-height: 1.2;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .stat-card-sub {
            font-size: 0.725rem;
            color: #94a3b8;
            font-weight: 500;
            margin-top: 4px;
        }

        /* Color Accents */
        .card-tot-sales {
            --stat-accent: linear-gradient(90deg, #2563eb, #38bdf8);
            --icon-bg: #eff6ff;
            --icon-color: #2563eb;
        }

        .card-tot-purchases {
            --stat-accent: linear-gradient(90deg, #6366f1, #818cf8);
            --icon-bg: #eef2ff;
            --icon-color: #4f46e5;
        }

        .card-tot-profit {
            --stat-accent: linear-gradient(90deg, #059669, #10b981);
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
        }

        .card-tot-invoices {
            --stat-accent: linear-gradient(90deg, #7c3aed, #a855f7);
            --icon-bg: #faf5ff;
            --icon-color: #7c3aed;
        }

        .card-tot-customers {
            --stat-accent: linear-gradient(90deg, #0891b2, #06b6d4);
            --icon-bg: #ecfeff;
            --icon-color: #0891b2;
        }

        .card-tot-due {
            --stat-accent: linear-gradient(90deg, #dc2626, #f87171);
            --icon-bg: #fef2f2;
            --icon-color: #dc2626;
        }

        .card-tot-due.due-cleared {
            --stat-accent: linear-gradient(90deg, #059669, #34d399);
            --icon-bg: #ecfdf5;
            --icon-color: #059669;
        }

        /* Profit Privacy Button & Mask */
        .btn-profit-eye {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            border-radius: 7px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            color: #64748b;
            padding: 0;
            font-size: 0.85rem;
            cursor: pointer;
            transition: all 0.18s ease;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
            flex-shrink: 0;
        }

        .btn-profit-eye:hover {
            background: #f8fafc;
            color: #FFFFFF;
            border-color: #94a3b8;
            transform: scale(1.08);
        }

        .profit-mask {
            letter-spacing: 0.08em;
            color: #059669;
            font-weight: 700;
            user-select: none;
        }

        .profit-unmasked {
            color: #059669;
            font-weight: 700;
        }

        /* Daily Breakdown Card & Table */
        .daily-breakdown-card {
            background: #ffffff;
            border-radius: 18px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 20px rgba(15, 23, 42, 0.04);
            overflow: hidden;
            margin-bottom: 2.5rem;
        }

        .breakdown-card-header {
            padding: 1.25rem 1.75rem;
            background: #ffffff;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
        }

        .breakdown-card-title {
            font-size: 1.2rem;
            font-weight: 800;
            color: #FFFFFF;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .breakdown-card-subtitle {
            font-size: 0.825rem;
            color: #64748b;
            margin: 2px 0 0 0;
            font-weight: 500;
        }

        .table-daily-breakdown th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            padding: 14px 16px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }

        .table-daily-breakdown td {
            padding: 14px 16px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.9rem;
        }

        .table-daily-breakdown tbody tr:hover {
            background-color: #f8fafc;
        }

        /* Date Column */
        .date-main {
            font-weight: 700;
            color: #FFFFFF;
            font-size: 0.95rem;
        }

        .date-weekday {
            font-size: 0.775rem;
            font-weight: 600;
            color: #6366f1;
            display: inline-block;
            background: #eef2ff;
            padding: 2px 8px;
            border-radius: 6px;
            margin-top: 2px;
        }

        /* Invoices Column */
        .inv-count {
            font-weight: 700;
            color: #FFFFFF;
        }

        .items-sold-sub {
            font-size: 0.775rem;
            color: #64748b;
            margin-top: 2px;
        }

        /* Total Sale Column */
        .total-sale-text {
            font-weight: 800;
            color: #FFFFFF;
            font-size: 0.95rem;
        }

        /* Profit Column */
        .profit-cell-wrap {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            justify-content: flex-end;
        }

        /* Action Column */
        .btn-view-details {
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.825rem;
            padding: 5px 12px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s ease;
        }

        .btn-view-details:hover {
            transform: translateY(-1px);
            box-shadow: 0 3px 8px rgba(79, 70, 229, 0.2);
        }

        /* Monthly Totals Row */
        .monthly-totals-tfoot {
            background: linear-gradient(180deg, #f8fafc 0%, #edf2f7 100%);
            border-top: 2px solid #cbd5e1;
        }

        .monthly-totals-tfoot td {
            padding: 16px;
            font-weight: 800;
            border-bottom: none;
        }

        .monthly-totals-heading {
            font-size: 1rem;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* Modal Details Styling */
        .modal-header-accent {
            background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);
            color: #ffffff;
            border-bottom: none;
            padding: 1.25rem 1.5rem;
        }

        .modal-daily-summary-strip {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 12px 16px;
            margin-bottom: 1.25rem;
            display: flex;
            justify-content: space-around;
            flex-wrap: wrap;
            gap: 12px;
        }

        .strip-item {
            text-align: center;
        }

        .strip-label {
            font-size: 0.75rem;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
        }

        .strip-val {
            font-size: 1.1rem;
            font-weight: 800;
            color: #FFFFFF;
        }

        .table-details-modal th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 700;
            font-size: 0.75rem;
            text-transform: uppercase;
            padding: 10px 12px;
        }

        .table-details-modal td {
            padding: 10px 12px;
            font-size: 0.85rem;
            vertical-align: middle;
        }
    </style>
</head>
<body>

    <!-- Include Standard Top Navigation Bar -->
    <?php require_once __DIR__ . '/navbar.php'; ?>

    <!-- Main Page Content Container -->
    <main class="container py-4" style="max-width: 1400px;">

        <!-- Database Error Banner if any -->
        <?php if (!empty($db_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <?= htmlspecialchars($db_error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- ==========================================
             1. PAGE HEADER & DYNAMIC MONTH SELECTOR
             ========================================== -->
        <div class="page-header-container">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                
                <!-- Left: Title & Subtitle -->
                <div>
                    <h2 class="page-heading-title">
                        <i class="bi bi-calendar3-range text-primary"></i> Monthly Sale Record
                    </h2>
                    <p class="page-heading-subtitle">
                        View daily sales, invoices, total sales and profit for the selected month.
                    </p>
                </div>

                <!-- Right: Month Selector & Quick Month Navigation -->
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <div class="month-selector-card">
                        <!-- Prev Month Button -->
                        <a href="monthly_sales.php?month=<?= urlencode($prev_ym) ?>" class="month-nav-btn" title="Previous Month (<?= date('M Y', strtotime($prev_ym . '-01')) ?>)">
                            <i class="bi bi-chevron-left"></i>
                        </a>

                        <!-- Dropdown Selector -->
                        <form method="GET" action="monthly_sales.php" id="monthSelectForm" class="m-0 p-0">
                            <select name="month" id="monthSelector" class="form-select month-select-dropdown" onchange="this.form.submit()">
                                <?php foreach ($available_months as $ym_opt): 
                                    $opt_label = date('F Y', strtotime($ym_opt . '-01'));
                                    $is_selected = ($ym_opt === $selected_ym);
                                ?>
                                    <option value="<?= htmlspecialchars($ym_opt) ?>" <?= $is_selected ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($opt_label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </form>

                        <!-- Next Month Button -->
                        <a href="monthly_sales.php?month=<?= urlencode($next_ym) ?>" class="month-nav-btn" title="Next Month (<?= date('M Y', strtotime($next_ym . '-01')) ?>)">
                            <i class="bi bi-chevron-right"></i>
                        </a>
                    </div>

                    <!-- Quick Return to Dashboard -->
                    <a href="dashboard.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" style="height: 38px; border-radius: 10px; font-weight: 600;">
                        <i class="bi bi-speedometer2"></i> Dashboard
                    </a>
                </div>
            </div>
        </div>

        <!-- ==========================================
             2. MONTHLY SUMMARY CARDS (6 CARDS)
             ========================================== -->
        <div class="summary-grid-6">

            <!-- Card 1: Total Sales -->
            <div class="monthly-stat-card card-tot-sales">
                <div class="stat-card-top">
                    <span class="stat-card-label">Total Sales</span>
                    <div class="stat-card-icon">
                        <i class="bi bi-cash-stack"></i>
                    </div>
                </div>
                <div>
                    <div class="stat-card-val text-primary" id="summaryTotalSales">
                        Rs. <?= number_format($total_sales_month, 2) ?>
                    </div>
                    <div class="stat-card-sub">Gross revenue for <?= htmlspecialchars($month_title) ?></div>
                </div>
            </div>

            <!-- Card 2: Total Purchases -->
            <div class="monthly-stat-card card-tot-purchases">
                <div class="stat-card-top">
                    <span class="stat-card-label">Total Purchases</span>
                    <div class="stat-card-icon">
                        <i class="bi bi-cart-check"></i>
                    </div>
                </div>
                <div>
                    <div class="stat-card-val" style="color: #4f46e5;" id="summaryTotalPurchases">
                        Rs. <?= number_format($total_purchases_month, 2) ?>
                    </div>
                    <div class="stat-card-sub">Cost of goods sold (purchase cost)</div>
                </div>
            </div>

            <!-- Card 3: Total Profit (Hidden by default with Eye Toggle) -->
            <div class="monthly-stat-card card-tot-profit">
                <div class="stat-card-top">
                    <span class="stat-card-label">Total Profit</span>
                    <div class="stat-card-icon">
                        <i class="bi bi-graph-up-arrow"></i>
                    </div>
                </div>
                <div>
                    <div class="stat-card-val" style="color: #059669;">
                        <span class="profit-target" data-profit="Rs. <?= number_format($total_profit_month, 2) ?>" data-masked="Rs. •••••">
                            <span class="profit-display">Rs. •••••</span>
                        </span>
                        <button type="button" class="btn-profit-eye ms-auto" title="Click to view/hide profit" aria-label="Toggle Total Profit">
                            <i class="bi bi-eye-fill"></i>
                        </button>
                    </div>
                    <div class="stat-card-sub">Net profit margin for this month</div>
                </div>
            </div>

            <!-- Card 4: Total Invoices -->
            <div class="monthly-stat-card card-tot-invoices">
                <div class="stat-card-top">
                    <span class="stat-card-label">Total Invoices</span>
                    <div class="stat-card-icon">
                        <i class="bi bi-receipt-cutoff"></i>
                    </div>
                </div>
                <div>
                    <div class="stat-card-val" style="color: #7c3aed;" id="summaryTotalInvoices">
                        <?= number_format($total_invoices_month) ?>
                    </div>
                    <div class="stat-card-sub">Generated invoices in month</div>
                </div>
            </div>

            <!-- Card 5: Total Customers -->
            <div class="monthly-stat-card card-tot-customers">
                <div class="stat-card-top">
                    <span class="stat-card-label">Total Customers</span>
                    <div class="stat-card-icon">
                        <i class="bi bi-people-fill"></i>
                    </div>
                </div>
                <div>
                    <div class="stat-card-val" style="color: #0891b2;" id="summaryTotalCustomers">
                        <?= number_format($total_customers_month) ?>
                    </div>
                    <div class="stat-card-sub">Unique customers served</div>
                </div>
            </div>

            <!-- Card 6: Total Due / Credit -->
            <div class="monthly-stat-card card-tot-due <?= $total_due_credit_month <= 0.0001 ? 'due-cleared' : '' ?>">
                <div class="stat-card-top">
                    <span class="stat-card-label">Total Due / Credit</span>
                    <div class="stat-card-icon">
                        <i class="bi <?= $total_due_credit_month > 0.0001 ? 'bi-journal-x' : 'bi-journal-check' ?>"></i>
                    </div>
                </div>
                <div>
                    <div class="stat-card-val" style="<?= $total_due_credit_month > 0.0001 ? 'color: #dc2626;' : 'color: #059669;' ?>" id="summaryTotalDue">
                        Rs. <?= number_format($total_due_credit_month, 2) ?>
                    </div>
                    <div class="stat-card-sub"><?= $total_due_credit_month > 0.0001 ? 'Pending receivables' : 'All balances settled' ?></div>
                </div>
            </div>

        </div>

        <!-- ==========================================
             3. DAILY SALES BREAKDOWN TABLE CARD
             ========================================== -->
        <div class="daily-breakdown-card">
            
            <!-- Table Header Bar -->
            <div class="breakdown-card-header">
                <div>
                    <h3 class="breakdown-card-title">
                        <i class="bi bi-calendar-check text-primary"></i> Daily Sales Breakdown (Grouped by Date)
                    </h3>
                    <p class="breakdown-card-subtitle">
                        Each date appears once with combined sales and profits for <?= htmlspecialchars($month_title) ?>.
                    </p>
                </div>

                <!-- Action Controls: Show All Profits Toggle & Print -->
                <div class="d-flex align-items-center gap-2">
                    <button type="button" id="btnToggleAllProfits" class="btn btn-sm btn-outline-success d-inline-flex align-items-center gap-2 fw-semibold" style="border-radius: 9px; padding: 6px 14px;">
                        <i class="bi bi-eye-fill" id="toggleAllProfitsIcon"></i>
                        <span id="toggleAllProfitsText">Show All Profits</span>
                    </button>
                    <button type="button" onclick="window.print()" class="btn btn-sm btn-light border d-inline-flex align-items-center gap-1" style="border-radius: 9px; padding: 6px 12px;" title="Print Monthly Report">
                        <i class="bi bi-printer"></i> Print
                    </button>
                </div>
            </div>

            <!-- Table Body -->
            <div class="table-responsive">
                <table class="table table-daily-breakdown mb-0">
                    <thead>
                        <tr>
                            <th scope="col" style="width: 60px;" class="text-center">#</th>
                            <th scope="col" style="width: 220px;">DATE</th>
                            <th scope="col" style="width: 180px;">INVOICES</th>
                            <th scope="col" style="width: 200px;" class="text-end">TOTAL SALE</th>
                            <th scope="col" style="width: 220px;" class="text-end">PROFIT</th>
                            <th scope="col" style="width: 140px;" class="text-center">ACTION</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($daily_breakdown)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-5">
                                    <div class="py-4">
                                        <div style="font-size: 3rem;" class="mb-2">📅</div>
                                        <h5 class="fw-bold text-dark">No Sales Records for <?= htmlspecialchars($month_title) ?></h5>
                                        <p class="text-muted small mb-3">No sales transactions were registered during this calendar month.</p>
                                        <a href="current_sale.php" class="btn btn-primary btn-sm">
                                            <i class="bi bi-cart-plus me-1"></i> Make a Sale
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php 
                            $row_num = 1;
                            foreach ($daily_breakdown as $day_row): 
                                $day_ts = strtotime($day_row['sale_day']);
                                $date_formatted = date('d M Y', $day_ts); // e.g. 21 Sep 2026
                                $weekday = date('l', $day_ts);           // e.g. Monday
                                $inv_cnt = (int)$day_row['invoice_count'];
                                $items_cnt = (int)$day_row['total_items'];
                                $d_sales = (float)$day_row['daily_sales'];
                                $d_profit = (float)$day_row['daily_profit'];
                            ?>
                                <tr>
                                    <!-- 1. Row Number -->
                                    <td class="text-center fw-semibold text-muted small"><?= $row_num++ ?></td>

                                    <!-- 2. DATE (Date + Weekday below) -->
                                    <td>
                                        <div class="date-main"><?= htmlspecialchars($date_formatted) ?></div>
                                        <div class="date-weekday"><?= htmlspecialchars($weekday) ?></div>
                                    </td>

                                    <!-- 3. INVOICES (Invoice count + Items sold below) -->
                                    <td>
                                        <div class="inv-count">
                                            <?= $inv_cnt ?> <?= ($inv_cnt === 1) ? 'Invoice' : 'Invoices' ?>
                                        </div>
                                        <div class="items-sold-sub">
                                            <?= number_format($items_cnt) ?> <?= ($items_cnt === 1) ? 'item sold' : 'items sold' ?>
                                        </div>
                                    </td>

                                    <!-- 4. TOTAL SALE -->
                                    <td class="text-end">
                                        <span class="total-sale-text">
                                            Rs. <?= number_format($d_sales, 2) ?>
                                        </span>
                                    </td>

                                    <!-- 5. PROFIT (Hidden by default with eye toggle button) -->
                                    <td class="text-end">
                                        <div class="profit-cell-wrap">
                                            <span class="profit-target" data-profit="Rs. <?= number_format($d_profit, 2) ?>" data-masked="Rs. •••••">
                                                <span class="profit-display">Rs. •••••</span>
                                            </span>
                                            <button type="button" class="btn-profit-eye" title="Click to view/hide profit" aria-label="Toggle Daily Profit">
                                                <i class="bi bi-eye-fill"></i>
                                            </button>
                                        </div>
                                    </td>

                                    <!-- 6. ACTION (View Details Button) -->
                                    <td class="text-center">
                                        <button 
                                            type="button" 
                                            class="btn btn-outline-primary btn-sm btn-view-details"
                                            data-date="<?= htmlspecialchars($day_row['sale_day']) ?>"
                                            data-date-title="<?= htmlspecialchars($date_formatted . ' (' . $weekday . ')') ?>"
                                            data-daily-sales="Rs. <?= number_format($d_sales, 2) ?>"
                                            data-daily-profit="Rs. <?= number_format($d_profit, 2) ?>"
                                            data-daily-invoices="<?= $inv_cnt ?>"
                                            data-daily-items="<?= $items_cnt ?>"
                                        >
                                            <i class="bi bi-eye"></i> View Details
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>

                    <!-- ==========================================
                         4. MONTHLY TOTALS (At bottom of table)
                         ========================================== -->
                    <?php if (!empty($daily_breakdown)): ?>
                        <tfoot class="monthly-totals-tfoot">
                            <tr>
                                <td colspan="3">
                                    <div class="monthly-totals-heading">
                                        <i class="bi bi-calculator-fill text-primary"></i>
                                        <span>Month Totals (<?= htmlspecialchars($month_title) ?>)</span>
                                    </div>
                                </td>
                                <td class="text-end">
                                    <div class="small text-muted" style="font-size: 0.725rem; text-transform: uppercase;">Total Sales</div>
                                    <div class="text-dark fs-6 fw-bold">
                                        Rs. <?= number_format($total_sales_month, 2) ?>
                                    </div>
                                </td>
                                <td class="text-end">
                                    <div class="small text-muted" style="font-size: 0.725rem; text-transform: uppercase;">Total Profit</div>
                                    <div class="profit-cell-wrap">
                                        <span class="profit-target" data-profit="Rs. <?= number_format($total_profit_month, 2) ?>" data-masked="Rs. •••••">
                                            <span class="profit-display fs-6 fw-bold">Rs. •••••</span>
                                        </span>
                                        <button type="button" class="btn-profit-eye" title="Click to view/hide profit" aria-label="Toggle Month Total Profit">
                                            <i class="bi bi-eye-fill"></i>
                                        </button>
                                    </div>
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    <?php endif; ?>
                </table>
            </div>

        </div>

    </main>

    <!-- ==========================================
         5. VIEW DETAILS MODAL
         ========================================== -->
    <div class="modal fade" id="dateDetailsModal" tabindex="-1" aria-labelledby="dateDetailsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 16px; overflow: hidden;">
                
                <!-- Modal Header -->
                <div class="modal-header modal-header-accent">
                    <div>
                        <h5 class="modal-title fw-bold fs-6 d-flex align-items-center gap-2" id="dateDetailsModalLabel">
                            <i class="bi bi-receipt"></i> Sales Details for <span id="modalDateLabel">--</span>
                        </h5>
                        <div class="small text-white-50" style="font-size: 0.8rem;">
                            Complete invoice line items and transaction breakdown
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <!-- Modal Body -->
                <div class="modal-body p-4">

                    <!-- Day Summary Quick Strip -->
                    <div class="modal-daily-summary-strip">
                        <div class="strip-item">
                            <div class="strip-label">Invoices</div>
                            <div class="strip-val text-primary" id="modalStripInvoices">0</div>
                        </div>
                        <div class="strip-item border-start ps-3">
                            <div class="strip-label">Items Sold</div>
                            <div class="strip-val" style="color: #4f46e5;" id="modalStripItems">0</div>
                        </div>
                        <div class="strip-item border-start ps-3">
                            <div class="strip-label">Total Sales</div>
                            <div class="strip-val text-success" id="modalStripSales">Rs. 0.00</div>
                        </div>
                        <div class="strip-item border-start ps-3">
                            <div class="strip-label">Total Profit</div>
                            <div class="strip-val" style="color: #059669;">
                                <span class="profit-target" id="modalStripProfitTarget" data-profit="Rs. 0.00" data-masked="Rs. •••••">
                                    <span class="profit-display">Rs. •••••</span>
                                </span>
                                <button type="button" class="btn-profit-eye ms-1" id="modalStripProfitEye" title="Toggle profit">
                                    <i class="bi bi-eye-fill"></i>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Loading Spinner -->
                    <div id="modalLoadingSpinner" class="text-center py-5">
                        <div class="spinner-border text-primary" role="status" style="width: 2.5rem; height: 2.5rem;">
                            <span class="visually-hidden">Loading details...</span>
                        </div>
                        <div class="text-muted small mt-2">Loading sales records from database...</div>
                    </div>

                    <!-- Error Alert -->
                    <div id="modalErrorAlert" class="alert alert-danger d-none" role="alert">
                        <i class="bi bi-exclamation-circle-fill me-2"></i>
                        <span id="modalErrorMessage">Unable to load details for this date.</span>
                    </div>

                    <!-- Items Table -->
                    <div id="modalTableWrap" class="table-responsive d-none">
                        <table class="table table-details-modal table-hover align-middle border mb-0">
                            <thead>
                                <tr>
                                    <th scope="col" style="width: 130px;">Invoice #</th>
                                    <th scope="col">Customer</th>
                                    <th scope="col">Product Name</th>
                                    <th scope="col" class="text-center" style="width: 80px;">Qty</th>
                                    <th scope="col" class="text-end" style="width: 110px;">Sale Price</th>
                                    <th scope="col" class="text-end" style="width: 120px;">Total</th>
                                    <th scope="col" class="text-end" style="width: 140px;">Profit</th>
                                    <th scope="col" class="text-center" style="width: 120px;">Time</th>
                                </tr>
                            </thead>
                            <tbody id="modalItemsTbody">
                                <!-- Populated dynamically by JavaScript -->
                            </tbody>
                        </table>
                    </div>

                </div>

                <!-- Modal Footer -->
                <div class="modal-footer bg-light py-2 px-4 d-flex justify-content-between">
                    <button type="button" id="modalToggleAllProfitsBtn" class="btn btn-outline-success btn-sm d-inline-flex align-items-center gap-1">
                        <i class="bi bi-eye-fill"></i> Toggle Modal Profits
                    </button>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button>
                </div>

            </div>
        </div>
    </div>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

    <!-- Profit Privacy & Dynamic View Details Script -->
    <script>
        document.addEventListener("DOMContentLoaded", function () {
            
            // ==========================================
            // 1. PROFIT PRIVACY ENGINE (Hide / Show)
            // ==========================================
            let areAllProfitsVisible = false;

            /**
             * Toggles a single profit display element between masked and revealed state
             * @param {HTMLElement} btn The eye button clicked
             */
            function toggleSingleProfit(btn) {
                // Find parent container holding profit-target
                const container = btn.closest(".stat-card-val, .profit-cell-wrap, .strip-val") || btn.parentElement;
                if (!container) return;

                const target = container.querySelector(".profit-target");
                if (!target) return;

                const display = target.querySelector(".profit-display");
                const icon = btn.querySelector("i") || btn;
                const actualVal = target.getAttribute("data-profit") || "Rs. 0.00";
                const maskedVal = target.getAttribute("data-masked") || "Rs. •••••";

                const isCurrentlyMasked = (display.textContent.trim() === maskedVal.trim());

                if (isCurrentlyMasked) {
                    display.textContent = actualVal;
                    display.classList.add("profit-unmasked");
                    if (icon.classList) {
                        icon.classList.remove("bi-eye-fill");
                        icon.classList.add("bi-eye-slash-fill");
                    }
                    btn.setAttribute("title", "Click to hide profit");
                } else {
                    display.textContent = maskedVal;
                    display.classList.remove("profit-unmasked");
                    if (icon.classList) {
                        icon.classList.remove("bi-eye-slash-fill");
                        icon.classList.add("bi-eye-fill");
                    }
                    btn.setAttribute("title", "Click to show profit");
                }
            }

            // Bind single profit toggle for all eye buttons on page
            document.addEventListener("click", function (e) {
                const btn = e.target.closest(".btn-profit-eye");
                if (btn) {
                    e.preventDefault();
                    toggleSingleProfit(btn);
                }
            });

            // "Show All Profits" / "Hide All Profits" Global Toggle Button
            const btnToggleAllProfits = document.getElementById("btnToggleAllProfits");
            const toggleAllProfitsIcon = document.getElementById("toggleAllProfitsIcon");
            const toggleAllProfitsText = document.getElementById("toggleAllProfitsText");

            if (btnToggleAllProfits) {
                btnToggleAllProfits.addEventListener("click", function () {
                    areAllProfitsVisible = !areAllProfitsVisible;

                    document.querySelectorAll(".profit-target").forEach(target => {
                        const display = target.querySelector(".profit-display");
                        const parent = target.closest(".stat-card-val, .profit-cell-wrap, .strip-val") || target.parentElement;
                        const btn = parent ? parent.querySelector(".btn-profit-eye") : null;
                        const icon = btn ? btn.querySelector("i") : null;

                        const actualVal = target.getAttribute("data-profit") || "Rs. 0.00";
                        const maskedVal = target.getAttribute("data-masked") || "Rs. •••••";

                        if (areAllProfitsVisible) {
                            display.textContent = actualVal;
                            display.classList.add("profit-unmasked");
                            if (icon) {
                                icon.classList.remove("bi-eye-fill");
                                icon.classList.add("bi-eye-slash-fill");
                            }
                            if (btn) btn.setAttribute("title", "Click to hide profit");
                        } else {
                            display.textContent = maskedVal;
                            display.classList.remove("profit-unmasked");
                            if (icon) {
                                icon.classList.remove("bi-eye-slash-fill");
                                icon.classList.add("bi-eye-fill");
                            }
                            if (btn) btn.setAttribute("title", "Click to show profit");
                        }
                    });

                    if (areAllProfitsVisible) {
                        toggleAllProfitsText.textContent = "Hide All Profits";
                        toggleAllProfitsIcon.className = "bi bi-eye-slash-fill";
                        btnToggleAllProfits.className = "btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-2 fw-semibold";
                    } else {
                        toggleAllProfitsText.textContent = "Show All Profits";
                        toggleAllProfitsIcon.className = "bi bi-eye-fill";
                        btnToggleAllProfits.className = "btn btn-sm btn-outline-success d-inline-flex align-items-center gap-2 fw-semibold";
                    }
                });
            }

            // Modal specific toggle all profits button
            const modalToggleAllProfitsBtn = document.getElementById("modalToggleAllProfitsBtn");
            let modalProfitsVisible = false;
            if (modalToggleAllProfitsBtn) {
                modalToggleAllProfitsBtn.addEventListener("click", function () {
                    modalProfitsVisible = !modalProfitsVisible;
                    const modalEl = document.getElementById("dateDetailsModal");
                    if (!modalEl) return;

                    modalEl.querySelectorAll(".profit-target").forEach(target => {
                        const display = target.querySelector(".profit-display");
                        const parent = target.closest(".stat-card-val, .profit-cell-wrap, .strip-val, td") || target.parentElement;
                        const btn = parent ? parent.querySelector(".btn-profit-eye") : null;
                        const icon = btn ? btn.querySelector("i") : null;

                        const actualVal = target.getAttribute("data-profit") || "Rs. 0.00";
                        const maskedVal = target.getAttribute("data-masked") || "Rs. •••••";

                        if (modalProfitsVisible) {
                            display.textContent = actualVal;
                            display.classList.add("profit-unmasked");
                            if (icon) {
                                icon.classList.remove("bi-eye-fill");
                                icon.classList.add("bi-eye-slash-fill");
                            }
                        } else {
                            display.textContent = maskedVal;
                            display.classList.remove("profit-unmasked");
                            if (icon) {
                                icon.classList.remove("bi-eye-slash-fill");
                                icon.classList.add("bi-eye-fill");
                            }
                        }
                    });
                });
            }


            // ==========================================
            // 2. DYNAMIC VIEW DETAILS MODAL CONTROLLER
            // ==========================================
            const modalEl = document.getElementById("dateDetailsModal");
            const dateModal = modalEl ? new bootstrap.Modal(modalEl) : null;

            const modalDateLabel = document.getElementById("modalDateLabel");
            const modalStripInvoices = document.getElementById("modalStripInvoices");
            const modalStripItems = document.getElementById("modalStripItems");
            const modalStripSales = document.getElementById("modalStripSales");
            const modalStripProfitTarget = document.getElementById("modalStripProfitTarget");
            const modalLoadingSpinner = document.getElementById("modalLoadingSpinner");
            const modalErrorAlert = document.getElementById("modalErrorAlert");
            const modalErrorMessage = document.getElementById("modalErrorMessage");
            const modalTableWrap = document.getElementById("modalTableWrap");
            const modalItemsTbody = document.getElementById("modalItemsTbody");

            document.querySelectorAll(".btn-view-details").forEach(btn => {
                btn.addEventListener("click", function () {
                    const dateVal = this.getAttribute("data-date");
                    const dateTitle = this.getAttribute("data-date-title");
                    const dailySales = this.getAttribute("data-daily-sales");
                    const dailyProfit = this.getAttribute("data-daily-profit");
                    const dailyInvoices = this.getAttribute("data-daily-invoices");
                    const dailyItems = this.getAttribute("data-daily-items");

                    if (!dateVal || !dateModal) return;

                    // Set header & summary strip
                    modalDateLabel.textContent = dateTitle || dateVal;
                    modalStripInvoices.textContent = dailyInvoices || "0";
                    modalStripItems.textContent = dailyItems || "0";
                    modalStripSales.textContent = dailySales || "Rs. 0.00";
                    
                    modalStripProfitTarget.setAttribute("data-profit", dailyProfit || "Rs. 0.00");
                    modalStripProfitTarget.setAttribute("data-masked", "Rs. •••••");
                    const stripDisplay = modalStripProfitTarget.querySelector(".profit-display");
                    if (stripDisplay) {
                        stripDisplay.textContent = areAllProfitsVisible ? (dailyProfit || "Rs. 0.00") : "Rs. •••••";
                    }

                    // Reset modal state
                    modalLoadingSpinner.classList.remove("d-none");
                    modalErrorAlert.classList.add("d-none");
                    modalTableWrap.classList.add("d-none");
                    modalItemsTbody.innerHTML = "";

                    dateModal.show();

                    // Fetch details via existing endpoint: get_daily_sales_details.php?date=YYYY-MM-DD
                    fetch("get_daily_sales_details.php?date=" + encodeURIComponent(dateVal), {
                        headers: { "Accept": "application/json" }
                    })
                    .then(response => {
                        if (!response.ok) {
                            throw new Error("Server responded with HTTP " + response.status);
                        }
                        return response.json();
                    })
                    .then(data => {
                        modalLoadingSpinner.classList.add("d-none");

                        if (!data.success) {
                            modalErrorMessage.textContent = data.message || "Failed to load sales details.";
                            modalErrorAlert.classList.remove("d-none");
                            return;
                        }

                        const items = data.items || data.invoices || [];
                        if (items.length === 0) {
                            modalItemsTbody.innerHTML = `<tr><td colspan="8" class="text-center py-4 text-muted">No line items found for this date.</td></tr>`;
                            modalTableWrap.classList.remove("d-none");
                            return;
                        }

                        let html = "";
                        items.forEach(item => {
                            const invNum = item.invoice_number || "N/A";
                            const custName = item.customer_name && item.customer_name.trim() !== "" ? item.customer_name : "Walk-in Customer";
                            const custPhone = item.customer_phone ? `<div class="small text-muted">${item.customer_phone}</div>` : "";
                            const prodName = item.product_name || "Item";
                            const qty = item.quantity || 1;
                            const salePrice = item.sale_price_fmt || ("Rs. " + parseFloat(item.sale_price).toFixed(2));
                            const totalAmt = item.total_fmt || ("Rs. " + parseFloat(item.total_amount).toFixed(2));
                            const profitAmt = item.profit_fmt || ("Rs. " + parseFloat(item.profit).toFixed(2));
                            const saleTime = item.date_formatted || item.sale_date_raw || "--";

                            const isRevealed = areAllProfitsVisible || modalProfitsVisible;

                            html += `
                                <tr>
                                    <td>
                                        <span class="badge bg-light text-primary border font-monospace" style="font-size: 0.8rem;">
                                            ${invNum}
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark">${custName}</div>
                                        ${custPhone}
                                    </td>
                                    <td>
                                        <strong class="text-dark">${prodName}</strong>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-secondary-subtle text-secondary px-2 py-1">${qty}</span>
                                    </td>
                                    <td class="text-end text-muted">${salePrice}</td>
                                    <td class="text-end fw-bold text-dark">${totalAmt}</td>
                                    <td class="text-end">
                                        <div class="profit-cell-wrap">
                                            <span class="profit-target" data-profit="${profitAmt}" data-masked="Rs. •••••">
                                                <span class="profit-display ${isRevealed ? 'profit-unmasked' : ''}">${isRevealed ? profitAmt : 'Rs. •••••'}</span>
                                            </span>
                                            <button type="button" class="btn-profit-eye" title="Click to view/hide profit" aria-label="Toggle Profit">
                                                <i class="bi ${isRevealed ? 'bi-eye-slash-fill' : 'bi-eye-fill'}"></i>
                                            </button>
                                        </div>
                                    </td>
                                    <td class="text-center small text-muted">
                                        ${saleTime}
                                    </td>
                                </tr>
                            `;
                        });

                        modalItemsTbody.innerHTML = html;
                        modalTableWrap.classList.remove("d-none");
                    })
                    .catch(err => {
                        modalLoadingSpinner.classList.add("d-none");
                        modalErrorMessage.textContent = "Error fetching sales details: " + err.message;
                        modalErrorAlert.classList.remove("d-none");
                    });
                });
            });

        });
    </script>
</body>
</html>

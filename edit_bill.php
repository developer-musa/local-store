<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

// Initialize variables
$db_error = "";
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$limit = 15;
$offset = ($page - 1) * $limit;

// Strict 5-Day Window (exact 5 * 86400 seconds floor)
$five_days_ago_ts = time() - (5 * 86400);
$five_days_ago_dt = date('Y-m-d H:i:s', $five_days_ago_ts);

$total_bills_5days    = 0;
$total_qty_5days      = 0;
$total_sale_5days     = 0.00;
$total_profit_5days   = 0.00;
$total_records        = 0;
$total_pages          = 1;
$bills_records        = [];
$expired_bill_found   = null;

try {
    // 1. Summary statistics for LAST 5 DAYS ONLY
    $summary_sql = "SELECT 
        COUNT(DISTINCT invoice_number) AS total_bills,
        COALESCE(SUM(quantity), 0) AS total_quantity,
        COALESCE(SUM(total), 0) AS total_sale_amount,
        COALESCE(SUM(profit), 0) AS total_profit
    FROM sales 
    WHERE sale_date >= :f_start";
    
    $summary_stmt = $pdo->prepare($summary_sql);
    $summary_stmt->execute([':f_start' => $five_days_ago_dt]);
    $summary = $summary_stmt->fetch();

    $total_bills_5days    = (int)($summary['total_bills'] ?? 0);
    $total_qty_5days      = (int)($summary['total_quantity'] ?? 0);
    $total_sale_5days     = (float)($summary['total_sale_amount'] ?? 0.00);
    $total_profit_5days   = (float)($summary['total_profit'] ?? 0.00);

    // 2. Build filtered query for Table List and Pagination (STRICT 5-DAY LIMIT)
    $where_clauses = ["sale_date >= :f_start"];
    $params = [':f_start' => $five_days_ago_dt];

    if ($search !== '') {
        $where_clauses[] = "(invoice_number LIKE :search OR customer_name LIKE :search OR customer_phone LIKE :search)";
        $params[':search'] = "%" . $search . "%";
    }

    $where_sql = "WHERE " . implode(" AND ", $where_clauses);

    // Count matching distinct bills
    $count_sql = "SELECT COUNT(DISTINCT invoice_number) FROM sales $where_sql";
    $count_stmt = $pdo->prepare($count_sql);
    foreach ($params as $key => $val) {
        $count_stmt->bindValue($key, $val);
    }
    $count_stmt->execute();
    $total_records = (int)$count_stmt->fetchColumn();

    // Check if user searched for a bill older than 5 days
    if ($search !== '' && $total_records === 0) {
        $older_stmt = $pdo->prepare("SELECT invoice_number, MIN(sale_date) AS orig_date FROM sales WHERE invoice_number LIKE :search GROUP BY invoice_number LIMIT 1");
        $older_stmt->execute([':search' => "%" . $search . "%"]);
        $older_match = $older_stmt->fetch();
        if ($older_match) {
            $expired_bill_found = [
                'invoice' => $older_match['invoice_number'],
                'date'    => date('d-M-Y, h:i A', strtotime($older_match['orig_date']))
            ];
        }
    }

    $total_pages = $total_records > 0 ? (int)ceil($total_records / $limit) : 1;
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $limit;
    if ($offset < 0) $offset = 0;

    // Fetch paginated sales bills from last 5 days
    $data_sql = "SELECT 
        invoice_number,
        customer_id,
        COALESCE(NULLIF(TRIM(customer_name), ''), 'Walk-in Customer') AS customer_name,
        COALESCE(TRIM(customer_phone), '') AS customer_phone,
        COALESCE(TRIM(customer_address), '') AS customer_address,
        payment_type,
        MIN(sale_date) AS original_sale_date,
        COUNT(id) AS line_items_count,
        COALESCE(SUM(quantity), 0) AS total_quantity,
        COALESCE(SUM(sale_price * quantity), 0) AS sub_total,
        COALESCE(SUM(discount), 0) AS total_discount,
        COALESCE(SUM(total), 0) AS grand_total,
        COALESCE(SUM(profit), 0) AS total_profit
    FROM sales 
    $where_sql 
    GROUP BY invoice_number 
    ORDER BY original_sale_date DESC 
    LIMIT :limit OFFSET :offset";

    $data_stmt = $pdo->prepare($data_sql);
    foreach ($params as $key => $val) {
        $data_stmt->bindValue($key, $val);
    }
    $data_stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $data_stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $data_stmt->execute();
    $bills_records = $data_stmt->fetchAll();

} catch (PDOException $e) {
    $db_error = "Database Query Error: " . $e->getMessage();
}

$five_days_range_formatted = date('d M Y', $five_days_ago_ts) . ' - ' . date('d M Y');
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
    <title>Edit Bill (Last 5 Days) - <?= htmlspecialchars(function_exists('getSetting') ? getSetting('business_name', 'Store') : 'Store') ?></title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .page-badge-5days {
            background-color: #f5f3ff;
            color: #6d28d9;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.875rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border: 1px solid #ddd6fe;
        }
        .table-sales th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            padding: 12px 14px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }
        .table-sales td {
            padding: 12px 14px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.885rem;
        }
        .table-sales tbody tr:hover {
            background-color: #f8fafc;
        }
        .customer-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-weight: 500;
            color: #334155;
        }
        .customer-walkin {
            color: #94a3b8;
            font-style: italic;
        }
        .qty-badge {
            background: #f8fafc;
            color: #FFFFFF;
            font-weight: 700;
            padding: 4px 9px;
            border-radius: 6px;
            font-size: 0.85rem;
            display: inline-block;
        }
        .price-text {
            font-weight: 600;
            color: #64748b;
        }
        .total-text {
            font-weight: 700;
            color: #047857;
        }
        .time-badge {
            color: #64748b;
            font-size: 0.825rem;
        }
        .profit-blur {
            filter: blur(5px);
            user-select: none;
            transition: filter 0.2s ease;
        }
        .bill-number-tag {
            font-family: monospace;
            font-size: 0.95rem;
            font-weight: 700;
            color: #4338ca;
            background: #eef2ff;
            padding: 4px 10px;
            border-radius: 6px;
            border: 1px solid #e0e7ff;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
            transition: all 0.2s;
        }
        .bill-number-tag:hover {
            background: #e0e7ff;
            color: #312e81;
        }
        .btn-edit-action {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: linear-gradient(135deg, #4338ca 0%, #6366f1 100%);
            color: #ffffff;
            border: none;
            border-radius: 7px;
            padding: 6px 14px;
            font-size: 0.825rem;
            font-weight: 700;
            text-decoration: none;
            transition: all 0.2s;
            box-shadow: 0 2px 6px rgba(67, 56, 202, 0.25);
            white-space: nowrap;
        }
        .btn-edit-action:hover {
            opacity: 0.92;
            transform: translateY(-1px);
            color: #ffffff;
        }
    </style>
</head>
<body>
<?php
/**
 * Global Navigation Bar Component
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
    <main class="container py-4">

        <!-- Notification Alert Container -->
        <div id="alertContainer"></div>

        <!-- Database Error Notification -->
        <?php if (!empty($db_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <?= htmlspecialchars($db_error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Expired Bill Warning (Attempt to search a bill older than 5 days) -->
        <?php if (!empty($expired_bill_found)): ?>
            <div class="alert alert-warning alert-dismissible fade show shadow-sm" role="alert" style="border-left: 5px solid #f59e0b; border-radius: 10px;">
                <div class="d-flex align-items-start gap-2">
                    <i class="bi bi-shield-lock-fill fs-4 text-warning"></i>
                    <div>
                        <h6 class="alert-heading fw-bold mb-1">Bill Is Older Than 5 Days &amp; Strictly Non-Editable</h6>
                        <p class="mb-0 small text-dark">
                            Bill <strong>#<?= htmlspecialchars($expired_bill_found['invoice']) ?></strong> was created on <strong><?= htmlspecialchars($expired_bill_found['date']) ?></strong>.
                            Under store policy, bills older than 5 days cannot be searched or modified in POS.
                        </p>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h2 class="page-title mb-0">Edit Sales Bill</h2>
                    <span class="page-badge-5days">
                        <i class="bi bi-clock-history"></i> Last 5 Days Only (<?= $five_days_range_formatted ?>)
                    </span>
                </div>
                <p class="text-muted mb-0" style="font-size: 0.9rem;">
                    Search and edit sales bills from the past 5 days. Modify products, quantities, prices, or reprint bills directly in POS.
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="dashboard.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>
                <a href="today_sales.php" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-calendar-check"></i> Today's Sales
                </a>
                <a href="weekly_sales.php" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-calendar3"></i> Weekly Sales
                </a>
                <a href="current_sale.php" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-cart-plus"></i> New Sale
                </a>
            </div>
        </div>

        <!-- 4 Summary Metric Cards for Last 5 Days -->
        <div class="row g-3 mb-4">
            <!-- Card 1: Total Editable Bills -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon indigo">🧾</div>
                    <div class="stat-info">
                        <div class="stat-label">Total Bills (Last 5 Days)</div>
                        <div class="stat-value" style="color: #4338ca;" id="metricTotalBills"><?= number_format($total_bills_5days) ?></div>
                        <small class="text-muted" style="font-size: 0.75rem;">Eligible for editing</small>
                    </div>
                </div>
            </div>

            <!-- Card 2: Total Quantity Sold -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon green">📊</div>
                    <div class="stat-info">
                        <div class="stat-label">Total Quantity Sold</div>
                        <div class="stat-value text-success">
                            <span id="metricTotalQuantity"><?= number_format($total_qty_5days) ?></span> 
                            <span style="font-size: 0.9rem; font-weight: 500; color: #64748b;">units</span>
                        </div>
                        <small class="text-muted" style="font-size: 0.75rem;">5-day products quantity</small>
                    </div>
                </div>
            </div>

            <!-- Card 3: Total Sales Amount -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon teal">💰</div>
                    <div class="stat-info">
                        <div class="stat-label">Total Sales (Last 5 Days)</div>
                        <div class="stat-value" style="color: #0f766e;" id="metricTotalSales">Rs <?= number_format($total_sale_5days, 2) ?></div>
                        <small class="text-muted" style="font-size: 0.75rem;">Gross revenue last 5 days</small>
                    </div>
                </div>
            </div>

            <!-- Card 4: Total 5-Day Profit (With toggle eye) -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon purple">💹</div>
                    <div class="stat-info w-100">
                        <div class="stat-label">Total 5-Day Profit</div>
                        <div class="d-flex align-items-center justify-content-between mt-1">
                            <span class="stat-value" id="editProfitDisplay" style="color: #7e22ce; font-size: 1.35rem;">
                                Rs <?= number_format($total_profit_5days, 2) ?>
                            </span>
                            <button type="button" id="btnToggleProfitEdit" class="btn btn-sm btn-light border" style="padding: 2px 8px;" title="Toggle Profit Visibility">
                                <span id="profitEyeIconEdit">👁️</span>
                            </button>
                        </div>
                        <small class="text-muted" style="font-size: 0.75rem;">Net profit margin</small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Sales Bills Data Table Card -->
        <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h5 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="bi bi-receipt-cutoff text-primary"></i> Editable Sales Bills Register
                    </h5>
                    <span class="text-muted small">
                        Showing <?= $total_records > 0 ? min($offset + 1, $total_records) : 0 ?> - <?= min($offset + $limit, $total_records) ?> of <?= number_format($total_records) ?> bills eligible to edit (Last 5 Days Only)
                    </span>
                </div>

                <!-- Search Bill Number Form -->
                <form method="GET" action="edit_bill.php" class="d-flex align-items-center gap-2 flex-grow-1 flex-sm-grow-0" style="max-width: 480px; width: 100%;" id="billSearchForm">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0 text-muted">
                            <i class="bi bi-search"></i>
                        </span>
                        <input 
                            type="text" 
                            name="search" 
                            id="billSearchInput"
                            class="form-control border-start-0 ps-0" 
                            placeholder="Search Bill Number (e.g. INV-...) or Customer..." 
                            value="<?= htmlspecialchars($search) ?>"
                            autocomplete="off"
                        >
                        <?php if ($search !== ''): ?>
                            <a href="edit_bill.php" class="btn btn-outline-secondary" title="Clear Search">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary" title="Search Bills List">
                            Search
                        </button>
                        <button type="button" id="btnDirectOpenPos" class="btn btn-success d-inline-flex align-items-center gap-1" title="Open entered bill directly in POS">
                            <i class="bi bi-pencil-square"></i> Open in POS
                        </button>
                    </div>
                </form>
            </div>

            <!-- Table Body -->
            <div class="table-responsive">
                <table class="table table-sales table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Bill Number</th>
                            <th scope="col">Customer Name</th>
                            <th scope="col" class="text-center">Items / Units</th>
                            <th scope="col" class="text-end">Total Amount</th>
                            <th scope="col" class="text-center">Payment</th>
                            <th scope="col" class="text-center">Sale Date &amp; Remaining Time</th>
                            <th scope="col" class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($bills_records)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-5">
                                    <div class="text-muted">
                                        <div style="font-size: 2.5rem;" class="mb-2">🧾</div>
                                        <h5 class="fw-semibold text-dark">No Editable Bills Found in the Last 5 Days</h5>
                                        <?php if ($search !== ''): ?>
                                            <p class="small text-muted mb-3">No bills matched your search "<strong><?= htmlspecialchars($search) ?></strong>" within the last 5 days.</p>
                                            <a href="edit_bill.php" class="btn btn-sm btn-outline-primary">Reset Filter</a>
                                        <?php else: ?>
                                            <p class="small text-muted mb-3">No sales bills have been recorded in the past 5 days (<?= $five_days_range_formatted ?>).</p>
                                            <a href="current_sale.php" class="btn btn-sm btn-primary">
                                                <i class="bi bi-cart-plus me-1"></i> Make a New Sale
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php 
                            $row_index = $offset + 1;
                            $now_ts = time();
                            foreach ($bills_records as $row): 
                                $inv = $row['invoice_number'];
                                $orig_ts = strtotime($row['original_sale_date']);
                                $diff_sec = $now_ts - $orig_ts;
                                $sec_rem = (5 * 86400) - $diff_sec;
                                $days_rem = (int)floor($sec_rem / 86400);
                                $hrs_rem = (int)floor(($sec_rem % 86400) / 3600);
                                $rem_text = ($days_rem > 0) ? "{$days_rem}d {$hrs_rem}h left" : "{$hrs_rem}h left";

                                $formatted_date = date('d M, Y', $orig_ts);
                                $formatted_time = date('h:i A', $orig_ts);
                                $has_customer = !empty(trim($row['customer_name'] ?? '')) && $row['customer_name'] !== 'Walk-in Customer';
                            ?>
                                <tr>
                                    <td class="text-muted small fw-semibold"><?= $row_index++ ?></td>
                                    <td>
                                        <a href="current_sale.php?bill=<?= urlencode($inv) ?>" class="bill-number-tag" title="Click to open and edit bill in POS">
                                            <i class="bi bi-file-earmark-text"></i>
                                            <span><?= htmlspecialchars($inv) ?></span>
                                        </a>
                                    </td>
                                    <td>
                                        <?php if ($has_customer): ?>
                                            <div class="customer-pill">
                                                <i class="bi bi-person-fill text-primary"></i>
                                                <span><?= htmlspecialchars($row['customer_name']) ?></span>
                                            </div>
                                            <?php if (!empty($row['customer_phone'])): ?>
                                                <div class="small text-muted ps-3">
                                                    <i class="bi bi-telephone text-secondary" style="font-size: 0.75rem;"></i> <?= htmlspecialchars($row['customer_phone']) ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="customer-walkin">
                                                <i class="bi bi-person text-muted me-1"></i> Walk-in Customer
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="qty-badge">
                                            <?= (int)$row['line_items_count'] ?> item(s) • <?= number_format((int)$row['total_quantity']) ?> units
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <span class="total-text fs-6">Rs <?= number_format((float)$row['grand_total'], 2) ?></span>
                                        <?php if ((float)$row['total_discount'] > 0): ?>
                                            <div class="text-danger small" style="font-size: 0.75rem;">Disc: Rs <?= number_format((float)$row['total_discount'], 2) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (strtolower($row['payment_type'] ?? '') === 'credit'): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning" style="font-size: 0.75rem;">Credit</span>
                                        <?php else: ?>
                                            <span class="badge bg-success-subtle text-success border border-success" style="font-size: 0.75rem;">Cash</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="fw-semibold text-dark" style="font-size: 0.85rem;"><?= $formatted_date ?></div>
                                        <div class="time-badge mb-1"><?= $formatted_time ?></div>
                                        <span class="badge" style="background: #e0f2fe; color: #0284c7; font-size: 0.725rem; font-weight: 600; border-radius: 6px; padding: 2px 7px;">
                                            <i class="bi bi-hourglass-split me-1"></i><?= htmlspecialchars($rem_text) ?>
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <a href="current_sale.php?bill=<?= urlencode($inv) ?>" class="btn-edit-action" title="Open and edit this bill in POS">
                                            <i class="bi bi-pencil-square"></i>
                                            <span>Edit Bill</span>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Card Footer: Pagination Controls -->
            <?php if ($total_pages > 1): ?>
                <div class="card-footer bg-white py-3 px-4 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="text-muted small">
                        Page <strong><?= $page ?></strong> of <strong><?= $total_pages ?></strong> (<?= number_format($total_records) ?> total editable bills)
                    </div>
                    <nav aria-label="Editable bills pagination">
                        <ul class="pagination pagination-sm mb-0">
                            <!-- Previous Page Link -->
                            <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                                <a class="page-link" href="edit_bill.php?page=<?= $page - 1 ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>" aria-label="Previous">
                                    <span aria-hidden="true">&laquo; Prev</span>
                                </a>
                            </li>

                            <?php
                            $start_p = max(1, $page - 2);
                            $end_p   = min($total_pages, $page + 2);
                            if ($start_p > 1): ?>
                                <li class="page-item"><a class="page-link" href="edit_bill.php?page=1<?= $search !== '' ? '&search=' . urlencode($search) : '' ?>">1</a></li>
                                <?php if ($start_p > 2): ?>
                                    <li class="page-item disabled"><span class="page-link">...</span></li>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php for ($i = $start_p; $i <= $end_p; $i++): ?>
                                <li class="page-item <?= ($i == $page) ? 'active' : '' ?>">
                                    <a class="page-link" href="edit_bill.php?page=<?= $i ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>"><?= $i ?></a>
                                </li>
                            <?php endfor; ?>

                            <?php if ($end_p < $total_pages): ?>
                                <?php if ($end_p < $total_pages - 1): ?>
                                    <li class="page-item disabled"><span class="page-link">...</span></li>
                                <?php endif; ?>
                                <li class="page-item"><a class="page-link" href="edit_bill.php?page=<?= $total_pages ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>"><?= $total_pages ?></a></li>
                            <?php endif; ?>

                            <!-- Next Page Link -->
                            <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                                <a class="page-link" href="edit_bill.php?page=<?= $page + 1 ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>" aria-label="Next">
                                    <span aria-hidden="true">Next &raquo;</span>
                                </a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>

    </main>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script src="script.js?v=<?= time() ?>"></script>

    <script>
    document.addEventListener("DOMContentLoaded", function () {
        // Toggle Profit Visibility
        const btnToggleProfit = document.getElementById("btnToggleProfitEdit");
        const profitDisplay = document.getElementById("editProfitDisplay");
        const profitEyeIcon = document.getElementById("profitEyeIconEdit");

        let profitVisible = localStorage.getItem("edit_profit_visible") === "true";

        function updateProfitDisplay() {
            if (profitDisplay && profitEyeIcon) {
                if (profitVisible) {
                    profitDisplay.classList.remove("profit-blur");
                    profitEyeIcon.textContent = "👁️";
                } else {
                    profitDisplay.classList.add("profit-blur");
                    profitEyeIcon.textContent = "🙈";
                }
            }
        }

        if (btnToggleProfit) {
            updateProfitDisplay();
            btnToggleProfit.addEventListener("click", function () {
                profitVisible = !profitVisible;
                localStorage.setItem("edit_profit_visible", profitVisible);
                updateProfitDisplay();
            });
        }

        // Direct "Open in POS" button handler
        const btnDirectOpen = document.getElementById("btnDirectOpenPos");
        const billInput = document.getElementById("billSearchInput");

        if (btnDirectOpen && billInput) {
            btnDirectOpen.addEventListener("click", function () {
                const query = billInput.value.trim();
                if (!query) {
                    alert("Please enter a Bill Number to open in POS.");
                    billInput.focus();
                    return;
                }

                btnDirectOpen.disabled = true;
                btnDirectOpen.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span> Loading...';

                fetch("get_sale_bill.php?invoice_number=" + encodeURIComponent(query))
                    .then(res => res.json())
                    .then(data => {
                        btnDirectOpen.disabled = false;
                        btnDirectOpen.innerHTML = '<i class="bi bi-pencil-square"></i> Open in POS';

                        if (data && data.success && data.bill) {
                            window.location.href = "current_sale.php?bill=" + encodeURIComponent(data.bill.invoice_number);
                        } else {
                            const msg = (data && data.message) ? data.message : "Bill not found or cannot be edited.";
                            alert("❌ " + msg);
                        }
                    })
                    .catch(err => {
                        btnDirectOpen.disabled = false;
                        btnDirectOpen.innerHTML = '<i class="bi bi-pencil-square"></i> Open in POS';
                        alert("❌ Error verifying bill: " + err.message);
                    });
            });
        }
    });
    </script>
</body>
</html>

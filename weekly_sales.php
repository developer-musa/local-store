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

// Calculate current week start (Monday) and end (Sunday)
$week_start_date = date('Y-m-d', strtotime('monday this week'));
$week_end_date   = date('Y-m-d', strtotime('sunday this week'));
$week_start_dt   = $week_start_date . ' 00:00:00';
$week_end_dt     = $week_end_date . ' 23:59:59';

$total_products_week = 0;
$total_qty_week      = 0;
$total_sale_week     = 0.00;
$total_profit_week   = 0.00;
$total_records       = 0;
$total_pages         = 1;
$sales_records       = [];

try {
    // 1. Summary statistics for CURRENT WEEK
    $summary_sql = "SELECT 
        COUNT(DISTINCT CASE WHEN quantity > 0 THEN product_id END) AS total_products_sold,
        COALESCE(SUM(quantity), 0) AS total_quantity_sold,
        COALESCE(SUM(total), 0) AS total_sale_amount,
        COALESCE(SUM(profit), 0) AS total_profit
    FROM sales 
    WHERE sale_date >= :w_start AND sale_date <= :w_end";
    
    $summary_stmt = $pdo->prepare($summary_sql);
    $summary_stmt->execute([
        ':w_start' => $week_start_dt,
        ':w_end'   => $week_end_dt
    ]);
    $summary = $summary_stmt->fetch();

    $total_products_week = (int)($summary['total_products_sold'] ?? 0);
    $total_qty_week      = (int)($summary['total_quantity_sold'] ?? 0);
    $total_sale_week     = (float)($summary['total_sale_amount'] ?? 0.00);
    $total_profit_week   = (float)($summary['total_profit'] ?? 0.00);

    // 2. Build filtered query for Table List and Pagination
    $where_clauses = ["sale_date >= :w_start AND sale_date <= :w_end"];
    $params = [
        ':w_start' => $week_start_dt,
        ':w_end'   => $week_end_dt
    ];

    if ($search !== '') {
        $where_clauses[] = "(product_name LIKE :search OR customer_name LIKE :search OR customer_phone LIKE :search)";
        $params[':search'] = "%" . $search . "%";
    }

    $where_sql = "WHERE " . implode(" AND ", $where_clauses);

    // Count matching records
    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM sales $where_sql");
    foreach ($params as $key => $val) {
        $count_stmt->bindValue($key, $val);
    }
    $count_stmt->execute();
    $total_records = (int)$count_stmt->fetchColumn();

    $total_pages = $total_records > 0 ? (int)ceil($total_records / $limit) : 1;
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $limit;
    if ($offset < 0) $offset = 0;

    // Fetch paginated sales records with invoice number and return tracking
    $data_sql = "SELECT id, invoice_number, product_id, product_name, quantity, buying_price, sale_price, total, profit, customer_name, customer_phone, customer_address, returned_quantity, return_status, sale_date 
                 FROM sales 
                 $where_sql 
                 ORDER BY sale_date DESC, id DESC 
                 LIMIT :limit OFFSET :offset";
    $data_stmt = $pdo->prepare($data_sql);
    foreach ($params as $key => $val) {
        $data_stmt->bindValue($key, $val);
    }
    $data_stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $data_stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $data_stmt->execute();
    $sales_records = $data_stmt->fetchAll();

} catch (PDOException $e) {
    $db_error = "Database Query Error: " . $e->getMessage();
}

$formatted_range = date('d M Y', strtotime($week_start_date)) . " - " . date('d M Y', strtotime($week_end_date));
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
        .page-badge-week {
            background-color: #f5f3ff;
            color: #6d28d9;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 0.875rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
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
        .btn-return {
            font-size: 0.8rem;
            padding: 4px 10px;
            border-radius: 6px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.2s ease;
        }
        .badge-returned-full {
            background-color: #f8fafc;
            color: #64748b;
            border: 1px solid #e2e8f0;
            padding: 5px 10px;
            font-weight: 600;
            border-radius: 6px;
            font-size: 0.785rem;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .badge-returned-partial {
            background-color: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
            padding: 4px 8px;
            font-weight: 600;
            border-radius: 6px;
            font-size: 0.75rem;
            display: inline-flex;
            align-items: center;
            gap: 3px;
        }
        .modal-return-summary {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 14px;
        }
        .modal-return-summary .item-label {
            color: #64748b;
            font-size: 0.825rem;
            font-weight: 500;
        }
        .modal-return-summary .item-val {
            color: #FFFFFF;
            font-size: 0.95rem;
            font-weight: 600;
        }
    </style>
</head>
<body>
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

        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h2 class="page-title mb-0">Weekly Sold Products</h2>
                    <span class="page-badge-week">
                        <i class="bi bi-calendar-range"></i> <?= $formatted_range ?>
                    </span>
                </div>
                <p class="text-muted mb-0" style="font-size: 0.9rem;">
                    All products sold during the current week (Monday to Sunday) with return management
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="dashboard.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-speedometer2"></i> Dashboard
                </a>
                <a href="today_sales.php" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-calendar-check"></i> Today's Sales
                </a>
                <a href="current_sale.php" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-cart-plus"></i> New Sale
                </a>
            </div>
        </div>

        <!-- 4 Summary Metric Cards for Current Week -->
        <div class="row g-3 mb-4">
            <!-- Card 1: Total Products Sold This Week -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon indigo"><i class="bi bi-box-seam"></i></div>
                    <div class="stat-info">
                        <div class="stat-label">Total Products Sold This Week</div>
                        <div class="stat-value" style="color: #4338ca;" id="metricTotalProducts"><?= number_format($total_products_week) ?></div>
                        <small class="text-muted" style="font-size: 0.75rem;">Active product items</small>
                    </div>
                </div>
            </div>

            <!-- Card 2: Total Quantity Sold This Week -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon green"><i class="bi bi-bar-chart"></i></div>
                    <div class="stat-info">
                        <div class="stat-label">Total Quantity Sold This Week</div>
                        <div class="stat-value text-success">
                            <span id="metricTotalQuantity"><?= number_format($total_qty_week) ?></span> 
                            <span style="font-size: 0.9rem; font-weight: 500; color: #64748b;">units</span>
                        </div>
                        <small class="text-muted" style="font-size: 0.75rem;">Total items quantity</small>
                    </div>
                </div>
            </div>

            <!-- Card 3: Total Sale Amount This Week -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon amber"><i class="bi bi-cash-stack"></i></div>
                    <div class="stat-info">
                        <div class="stat-label">Total Sale Amount This Week</div>
                        <div class="stat-value text-warning" style="color: #b45309 !important;" id="metricTotalSales">Rs <?= number_format($total_sale_week, 2) ?></div>
                        <small class="text-muted" style="font-size: 0.75rem;">Net revenue this week</small>
                    </div>
                </div>
            </div>

            <!-- Card 4: Total Profit This Week (With toggle eye) -->
            <div class="col-12 col-sm-6 col-lg-3">
                <div class="stat-card h-100">
                    <div class="stat-icon purple"><i class="bi bi-graph-up-arrow"></i></div>
                    <div class="stat-info w-100">
                        <div class="stat-label">Total Profit This Week</div>
                        <div class="d-flex align-items-center justify-content-between mt-1">
                            <span class="stat-value" id="weeklyProfitDisplay" style="color: #7e22ce; font-size: 1.35rem;">
                                Rs <?= number_format($total_profit_week, 2) ?>
                            </span>
                            <button type="button" id="btnToggleProfitWeekly" class="btn btn-sm btn-light border" style="padding: 2px 8px;" title="Toggle Profit Visibility">
                                <span id="profitEyeIconWeekly"><i class="bi bi-eye"></i></span>
                            </button>
                        </div>
                        <small class="text-muted" style="font-size: 0.75rem;">Net profit margin</small>
                    </div>
                </div>
            </div>
        </div>

        <!-- Sales Data Table Card -->
        <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h5 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="bi bi-table text-primary"></i> Weekly Sales Register
                    </h5>
                    <span class="text-muted small">
                        Showing <?= $total_records > 0 ? min($offset + 1, $total_records) : 0 ?> - <?= min($offset + $limit, $total_records) ?> of <?= number_format($total_records) ?> sales records
                    </span>
                </div>

                <!-- Search Filter Form -->
                <form method="GET" action="weekly_sales.php" class="d-flex align-items-center gap-2 flex-grow-1 flex-sm-grow-0" style="max-width: 420px; width: 100%;">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0 text-muted">
                            <i class="bi bi-search"></i>
                        </span>
                        <input 
                            type="text" 
                            name="search" 
                            class="form-control border-start-0 ps-0" 
                            placeholder="Search product or customer..." 
                            value="<?= htmlspecialchars($search) ?>"
                            autocomplete="off"
                        >
                        <?php if ($search !== ''): ?>
                            <a href="weekly_sales.php" class="btn btn-outline-secondary" title="Clear Search">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary">
                            Search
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
                            <th scope="col">Product Name</th>
                            <th scope="col">Customer Name</th>
                            <th scope="col" class="text-center">Quantity Sold</th>
                            <th scope="col" class="text-end">Sale Price</th>
                            <th scope="col" class="text-end">Total Sale</th>
                            <th scope="col" class="text-center">Date</th>
                            <th scope="col" class="text-center">Time</th>
                            <th scope="col" class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sales_records)): ?>
                            <tr>
                                <td colspan="9" class="text-center py-5">
                                    <div class="text-muted">
                                        <div style="font-size: 2.5rem;" class="mb-2">📅</div>
                                        <h5 class="fw-semibold text-dark">No Sales Found for This Week</h5>
                                        <?php if ($search !== ''): ?>
                                            <p class="small text-muted mb-3">No sales matched your search term "<strong><?= htmlspecialchars($search) ?></strong>" for this week.</p>
                                            <a href="weekly_sales.php" class="btn btn-sm btn-outline-primary">Reset Filter</a>
                                        <?php else: ?>
                                            <p class="small text-muted mb-3">No product sales have been recorded for the current week yet (<?= $formatted_range ?>).</p>
                                            <a href="dashboard.php#sales-section" class="btn btn-sm btn-primary">
                                                <i class="bi bi-cart-plus me-1"></i> Make a Sale
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php 
                            $row_index = $offset + 1;
                            foreach ($sales_records as $row): 
                                $formatted_date = date('d M, Y', strtotime($row['sale_date']));
                                $formatted_time = date('h:i A', strtotime($row['sale_date']));
                                $has_customer = !empty(trim($row['customer_name'] ?? ''));
                                $current_qty = (int)$row['quantity'];
                                $returned_qty = (int)($row['returned_quantity'] ?? 0);
                                $orig_qty = $current_qty + $returned_qty;
                                $status = $row['return_status'] ?? 'none';
                                $is_fully_returned = ($status === 'full' || $current_qty === 0);
                                $is_partially_returned = ($status === 'partial' || ($returned_qty > 0 && $current_qty > 0));
                            ?>
                                <tr id="sale-row-<?= (int)$row['id'] ?>" class="<?= $is_fully_returned ? 'table-light opacity-75' : '' ?>">
                                    <td class="text-muted small fw-semibold"><?= $row_index++ ?></td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($row['product_name']) ?></div>
                                        <small class="text-muted">ID: #<?= (int)$row['product_id'] ?></small>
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
                                                <i class="bi bi-person-dash me-1"></i> Walk-in Customer
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center" id="col-qty-<?= (int)$row['id'] ?>">
                                        <span class="qty-badge <?= $is_fully_returned ? 'text-decoration-line-through text-muted' : '' ?>">
                                            <?= number_format($current_qty) ?>
                                        </span>
                                        <?php if ($returned_qty > 0): ?>
                                            <div class="text-danger small" style="font-size: 0.725rem; font-weight: 500;">
                                                (Ret: <?= $returned_qty ?> / Orig: <?= $orig_qty ?>)
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <span class="price-text">Rs <?= number_format($row['sale_price'], 2) ?></span>
                                    </td>
                                    <td class="text-end" id="col-total-<?= (int)$row['id'] ?>">
                                        <span class="total-text <?= $is_fully_returned ? 'text-decoration-line-through text-muted' : '' ?>">
                                            Rs <?= number_format($row['total'], 2) ?>
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge bg-light text-dark border">
                                            <i class="bi bi-calendar3 me-1 text-primary"></i> <?= $formatted_date ?>
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <span class="time-badge">
                                            <i class="bi bi-clock me-1 text-muted"></i> <?= $formatted_time ?>
                                        </span>
                                    </td>
                                    <td class="text-center" id="col-action-<?= (int)$row['id'] ?>">
                                        <?php $is_within_5_days = (time() - strtotime($row['sale_date'])) <= (5 * 86400); ?>
                                        <div class="d-flex justify-content-center align-items-center gap-1 flex-wrap">
                                            <?php if ($is_within_5_days): ?>
                                                <a href="current_sale.php?bill=<?= urlencode($row['invoice_number'] ?: ('INV-' . $row['id'])) ?>" 
                                                   class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1"
                                                   style="font-size: 0.8rem; padding: 4px 8px; font-weight: 600;" 
                                                   title="Open this sale bill in POS to add products & reprint">
                                                    <i class="bi bi-pencil-square"></i> Edit Bill
                                                </a>
                                            <?php endif; ?>
                                            <?php if ($is_fully_returned): ?>
                                                <span class="badge-returned-full" title="All units have been returned to stock">
                                                    <i class="bi bi-check2-all text-secondary"></i> Fully Returned
                                                </span>
                                            <?php elseif ($is_partially_returned): ?>
                                                <button 
                                                    type="button" 
                                                    class="btn btn-outline-danger btn-return btn-sm btn-open-return-modal"
                                                    data-id="<?= (int)$row['id'] ?>"
                                                    data-product-id="<?= (int)$row['product_id'] ?>"
                                                    data-product-name="<?= htmlspecialchars($row['product_name']) ?>"
                                                    data-customer-name="<?= htmlspecialchars($row['customer_name'] ?? 'Walk-in Customer') ?>"
                                                    data-available-qty="<?= (int)$current_qty ?>"
                                                    data-orig-qty="<?= (int)$orig_qty ?>"
                                                    data-sale-price="<?= (float)$row['sale_price'] ?>"
                                                    data-sale-date="<?= $formatted_date . ' ' . $formatted_time ?>"
                                                >
                                                    <i class="bi bi-arrow-return-left"></i> Return Product
                                                </button>
                                            <?php else: ?>
                                                <button 
                                                    type="button" 
                                                    class="btn btn-outline-danger btn-return btn-sm btn-open-return-modal"
                                                    data-id="<?= (int)$row['id'] ?>"
                                                    data-product-id="<?= (int)$row['product_id'] ?>"
                                                    data-product-name="<?= htmlspecialchars($row['product_name']) ?>"
                                                    data-customer-name="<?= htmlspecialchars($row['customer_name'] ?? 'Walk-in Customer') ?>"
                                                    data-available-qty="<?= (int)$current_qty ?>"
                                                    data-orig-qty="<?= (int)$orig_qty ?>"
                                                    data-sale-price="<?= (float)$row['sale_price'] ?>"
                                                    data-sale-date="<?= $formatted_date . ' ' . $formatted_time ?>"
                                                >
                                                    <i class="bi bi-arrow-return-left"></i> Return Product
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Card Footer with Pagination -->
            <?php if ($total_pages > 1): ?>
                <div class="card-footer bg-white py-3 px-4 border-top d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="small text-muted">
                        Page <strong><?= $page ?></strong> of <strong><?= $total_pages ?></strong>
                    </span>
                    <nav aria-label="Sales pagination">
                        <ul class="pagination pagination-sm mb-0">
                            <!-- First Page -->
                            <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=1<?= $search !== '' ? '&search=' . urlencode($search) : '' ?>" aria-label="First">
                                    &laquo; First
                                </a>
                            </li>
                            <!-- Previous Page -->
                            <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= max(1, $page - 1) ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>">
                                    Prev
                                </a>
                            </li>

                            <!-- Page Number Links -->
                            <?php
                            $start_p = max(1, $page - 2);
                            $end_p   = min($total_pages, $page + 2);
                            for ($p = $start_p; $p <= $end_p; $p++):
                            ?>
                                <li class="page-item <?= ($p === $page) ? 'active' : '' ?>">
                                    <a class="page-link" href="?page=<?= $p ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>">
                                        <?= $p ?>
                                    </a>
                                </li>
                            <?php endfor; ?>

                            <!-- Next Page -->
                            <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= min($total_pages, $page + 1) ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>">
                                    Next
                                </a>
                            </li>
                            <!-- Last Page -->
                            <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $total_pages ?><?= $search !== '' ? '&search=' . urlencode($search) : '' ?>" aria-label="Last">
                                    Last &raquo;
                                </a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>

    </main>

    <!-- Return Product Confirmation Modal -->
    <div class="modal fade" id="returnProductModal" tabindex="-1" aria-labelledby="returnProductModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title fs-6 fw-bold d-flex align-items-center gap-2" id="returnProductModalLabel">
                        <i class="bi bi-arrow-return-left"></i> Confirm Product Return
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="returnProductForm">
                    <div class="modal-body p-4">
                        <input type="hidden" id="modal_sale_id" name="sale_id" value="">
                        
                        <!-- Product & Sale Information Card -->
                        <div class="modal-return-summary mb-3">
                            <div class="row g-2">
                                <div class="col-6">
                                    <div class="item-label">Customer Name:</div>
                                    <div class="item-val" id="modal_customer_name">--</div>
                                </div>
                                <div class="col-6">
                                    <div class="item-label">Sale Date & Time:</div>
                                    <div class="item-val" id="modal_sale_date">--</div>
                                </div>
                                <div class="col-12 border-top pt-2 mt-2">
                                    <div class="item-label">Product Name:</div>
                                    <div class="item-val text-primary" id="modal_product_name">--</div>
                                </div>
                                <div class="col-6 border-top pt-2">
                                    <div class="item-label">Sold Quantity:</div>
                                    <div class="item-val text-success" id="modal_sold_quantity">--</div>
                                </div>
                                <div class="col-6 border-top pt-2">
                                    <div class="item-label">Sale Price:</div>
                                    <div class="item-val text-dark" id="modal_sale_price">--</div>
                                </div>
                            </div>
                        </div>

                        <!-- Return Quantity Input Field -->
                        <div class="mb-3">
                            <label for="modal_return_qty" class="form-label fw-bold text-dark d-flex justify-content-between">
                                <span>Return Quantity:</span>
                                <span class="text-muted small" id="modal_max_qty_hint">Max: 1 unit</span>
                            </label>
                            <div class="input-group">
                                <button class="btn btn-outline-secondary" type="button" id="btnDecrementReturnQty">-</button>
                                <input 
                                    type="number" 
                                    class="form-control text-center fw-bold fs-5" 
                                    id="modal_return_qty" 
                                    name="return_quantity" 
                                    min="1" 
                                    value="1" 
                                    required
                                >
                                <button class="btn btn-outline-secondary" type="button" id="btnIncrementReturnQty">+</button>
                                <button class="btn btn-outline-primary" type="button" id="btnReturnAllQty">Return All</button>
                            </div>
                            <div class="form-text text-muted small mt-1">
                                Restocks inventory and deducts sales amount & profit automatically.
                            </div>
                        </div>

                        <!-- Calculated Refund Banner -->
                        <div class="alert alert-warning d-flex justify-content-between align-items-center mb-0 py-2 px-3">
                            <span class="small fw-semibold text-dark">Refund to Customer:</span>
                            <span class="fw-bold text-danger fs-6" id="modal_refund_amount">Rs 0.00</span>
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger btn-sm fw-semibold d-inline-flex align-items-center gap-1" id="btnConfirmReturn">
                            <i class="bi bi-check-circle"></i> Confirm Return & Restock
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
            // 1. Profit Eye Toggle
            const btnToggleProfit = document.getElementById("btnToggleProfitWeekly");
            const weeklyProfitDisplay = document.getElementById("weeklyProfitDisplay");
            const profitEyeIcon = document.getElementById("profitEyeIconWeekly");
            let isProfitVisible = true;
            let currentProfitStr = weeklyProfitDisplay ? weeklyProfitDisplay.textContent.trim() : "Rs 0.00";

            if (btnToggleProfit && weeklyProfitDisplay) {
                btnToggleProfit.addEventListener("click", function () {
                    isProfitVisible = !isProfitVisible;
                    if (isProfitVisible) {
                        weeklyProfitDisplay.textContent = currentProfitStr;
                        weeklyProfitDisplay.classList.remove("profit-blur");
                        if (profitEyeIcon) profitEyeIcon.innerHTML = "<i class='bi bi-eye'></i>";
                        btnToggleProfit.setAttribute("title", "Hide profit");
                    } else {
                        weeklyProfitDisplay.textContent = "••••••";
                        if (profitEyeIcon) profitEyeIcon.innerHTML = "<i class='bi bi-eye-slash'></i>";
                        btnToggleProfit.setAttribute("title", "Show profit");
                    }
                });
            }

            // 2. Return Modal Elements
            const returnModalEl = document.getElementById("returnProductModal");
            const returnModal = returnModalEl ? new bootstrap.Modal(returnModalEl) : null;
            const returnForm = document.getElementById("returnProductForm");
            const modalSaleId = document.getElementById("modal_sale_id");
            const modalCustomerName = document.getElementById("modal_customer_name");
            const modalSaleDate = document.getElementById("modal_sale_date");
            const modalProductName = document.getElementById("modal_product_name");
            const modalSoldQty = document.getElementById("modal_sold_quantity");
            const modalSalePrice = document.getElementById("modal_sale_price");
            const modalReturnQty = document.getElementById("modal_return_qty");
            const modalMaxQtyHint = document.getElementById("modal_max_qty_hint");
            const modalRefundAmount = document.getElementById("modal_refund_amount");
            const btnConfirmReturn = document.getElementById("btnConfirmReturn");
            const alertContainer = document.getElementById("alertContainer");

            let currentActiveSale = {
                id: 0,
                price: 0,
                availableQty: 1
            };

            function updateRefundCalculation() {
                let qty = parseInt(modalReturnQty.value, 10);
                if (isNaN(qty) || qty < 1) qty = 1;
                if (qty > currentActiveSale.availableQty) qty = currentActiveSale.availableQty;
                modalReturnQty.value = qty;
                const refund = qty * currentActiveSale.price;
                modalRefundAmount.textContent = "Rs " + refund.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }

            // Open Modal handler
            document.querySelectorAll(".btn-open-return-modal").forEach(btn => {
                btn.addEventListener("click", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    const productName = this.getAttribute("data-product-name");
                    const customerName = this.getAttribute("data-customer-name");
                    const availableQty = parseInt(this.getAttribute("data-available-qty"), 10);
                    const origQty = parseInt(this.getAttribute("data-orig-qty"), 10);
                    const salePrice = parseFloat(this.getAttribute("data-sale-price"));
                    const saleDate = this.getAttribute("data-sale-date");

                    currentActiveSale = {
                        id: id,
                        price: salePrice,
                        availableQty: availableQty
                    };

                    modalSaleId.value = id;
                    modalCustomerName.textContent = customerName;
                    modalSaleDate.textContent = saleDate;
                    modalProductName.textContent = productName;
                    modalSoldQty.textContent = availableQty + " unit(s)" + (origQty > availableQty ? " (Orig: " + origQty + ")" : "");
                    modalSalePrice.textContent = "Rs " + salePrice.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    
                    modalReturnQty.max = availableQty;
                    modalReturnQty.min = 1;
                    modalReturnQty.value = 1;
                    modalMaxQtyHint.textContent = "Max: " + availableQty + " unit(s)";

                    updateRefundCalculation();
                    if (returnModal) returnModal.show();
                });
            });

            // Increment / Decrement / Return All buttons
            const btnDec = document.getElementById("btnDecrementReturnQty");
            const btnInc = document.getElementById("btnIncrementReturnQty");
            const btnAll = document.getElementById("btnReturnAllQty");

            if (btnDec) {
                btnDec.addEventListener("click", function () {
                    let val = parseInt(modalReturnQty.value, 10) || 1;
                    if (val > 1) {
                        modalReturnQty.value = val - 1;
                        updateRefundCalculation();
                    }
                });
            }

            if (btnInc) {
                btnInc.addEventListener("click", function () {
                    let val = parseInt(modalReturnQty.value, 10) || 1;
                    if (val < currentActiveSale.availableQty) {
                        modalReturnQty.value = val + 1;
                        updateRefundCalculation();
                    }
                });
            }

            if (btnAll) {
                btnAll.addEventListener("click", function () {
                    modalReturnQty.value = currentActiveSale.availableQty;
                    updateRefundCalculation();
                });
            }

            if (modalReturnQty) {
                modalReturnQty.addEventListener("input", updateRefundCalculation);
                modalReturnQty.addEventListener("change", updateRefundCalculation);
            }

            // Submit Return Form
            if (returnForm) {
                returnForm.addEventListener("submit", function (e) {
                    e.preventDefault();

                    const saleId = parseInt(modalSaleId.value, 10);
                    const returnQty = parseInt(modalReturnQty.value, 10);

                    if (!saleId || isNaN(returnQty) || returnQty < 1 || returnQty > currentActiveSale.availableQty) {
                        alert("Please specify a valid return quantity (between 1 and " + currentActiveSale.availableQty + ").");
                        return;
                    }

                    btnConfirmReturn.disabled = true;
                    btnConfirmReturn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span> Processing...';

                    fetch("process_return.php", {
                        method: "POST",
                        headers: {
                            "Content-Type": "application/json"
                        },
                        body: JSON.stringify({
                            sale_id: saleId,
                            return_quantity: returnQty
                        })
                    })
                    .then(async response => {
                        const data = await response.json();
                        if (!response.ok && !data.success) {
                            throw new Error(data.message || "Failed to process return.");
                        }
                        return data;
                    })
                    .then(data => {
                        if (data.success) {
                            if (returnModal) returnModal.hide();

                            // Show flash success message
                            showAlert("success", data.message);

                            // Update UI dynamic row
                            updateRowAfterReturn(data);

                            // Reload metrics or refresh page after short delay
                            setTimeout(() => {
                                window.location.reload();
                            }, 1200);
                        } else {
                            throw new Error(data.message || "Error processing return.");
                        }
                    })
                    .catch(err => {
                        alert("Error: " + err.message);
                    })
                    .finally(() => {
                        btnConfirmReturn.disabled = false;
                        btnConfirmReturn.innerHTML = '<i class="bi bi-check-circle"></i> Confirm Return & Restock';
                    });
                });
            }

            function showAlert(type, message) {
                if (!alertContainer) return;
                alertContainer.innerHTML = `
                    <div class="alert alert-${type} alert-dismissible fade show shadow-sm" role="alert">
                        <i class="bi bi-check-circle-fill me-2"></i> ${message}
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                `;
            }

            function updateRowAfterReturn(data) {
                const row = document.getElementById("sale-row-" + data.sale_id);
                const colQty = document.getElementById("col-qty-" + data.sale_id);
                const colTotal = document.getElementById("col-total-" + data.sale_id);
                const colAction = document.getElementById("col-action-" + data.sale_id);

                if (colQty && data.remaining_qty !== undefined) {
                    colQty.innerHTML = `<span class="qty-badge ${data.remaining_qty === 0 ? 'text-decoration-line-through text-muted' : ''}">${data.remaining_qty}</span>
                        <div class="text-danger small" style="font-size: 0.725rem; font-weight: 500;">(Ret: ${data.total_returned})</div>`;
                }

                if (colTotal && data.new_total !== undefined) {
                    colTotal.innerHTML = `<span class="total-text ${data.remaining_qty === 0 ? 'text-decoration-line-through text-muted' : ''}">Rs ${parseFloat(data.new_total).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>`;
                }

                if (colAction) {
                    if (data.return_status === 'full' || data.remaining_qty === 0) {
                        colAction.innerHTML = `<span class="badge-returned-full"><i class="bi bi-check2-all text-secondary"></i> Fully Returned</span>`;
                        if (row) row.classList.add("table-light", "opacity-75");
                    }
                }
            }
        });
    </script>
</body>
</html>

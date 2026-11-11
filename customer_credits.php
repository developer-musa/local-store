<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

// Initialize variables
$db_error = "";
$msg = isset($_GET['msg']) ? trim($_GET['msg']) : '';
$error_code = isset($_GET['error']) ? trim($_GET['error']) : '';
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$limit = 15;
$offset = ($page - 1) * $limit;

$total_customers_with_due = 0;
$overall_total_credit = 0.00;
$overall_total_paid = 0.00;
$overall_total_due = 0.00;
$total_records = 0;
$total_pages = 1;
$customer_rows = [];

try {
    // 1. Calculate overall summary statistics for all customer khatas
    $overall_credit_stmt = $pdo->query("SELECT COALESCE(SUM((quantity - returned_quantity) * sale_price), 0.00) FROM credit_transactions");
    $overall_total_credit = (float)$overall_credit_stmt->fetchColumn();

    $overall_paid_stmt = $pdo->query("SELECT COALESCE(SUM(amount), 0.00) FROM credit_payments");
    $overall_total_paid = (float)$overall_paid_stmt->fetchColumn();

    // Query per-customer balances to get total outstanding due and count of customers with due > 0
    $due_stats_sql = "SELECT 
        COALESCE(SUM(GREATEST(0.00, customer_credit - customer_paid)), 0.00) AS total_due,
        COUNT(CASE WHEN (customer_credit - customer_paid) > 0.0001 THEN 1 END) AS due_customers_count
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

    $due_stats = $pdo->query($due_stats_sql)->fetch();
    $overall_total_due = (float)($due_stats['total_due'] ?? 0.00);
    $total_customers_with_due = (int)($due_stats['due_customers_count'] ?? 0);

    // 2. Filtered Query for Customers List
    $where_sql = "";
    $params = [];
    if ($search !== '') {
        $where_sql = "WHERE (c.name LIKE :search OR c.phone LIKE :search OR c.address LIKE :search)";
        $params[':search'] = "%" . $search . "%";
    }

    // Count matching customer records
    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM customers c $where_sql");
    foreach ($params as $k => $v) {
        $count_stmt->bindValue($k, $v);
    }
    $count_stmt->execute();
    $total_records = (int)$count_stmt->fetchColumn();

    $total_pages = $total_records > 0 ? (int)ceil($total_records / $limit) : 1;
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $limit;
    if ($offset < 0) $offset = 0;

    // Fetch paginated customer records with their calculated credit, paid, and due balance
    $data_sql = "SELECT 
        c.id,
        c.name,
        c.phone,
        c.address,
        c.created_at,
        COALESCE(cr.total_credit, 0.00) AS total_credit,
        COALESCE(pm.total_paid, 0.00) AS total_paid,
        GREATEST(0.00, COALESCE(cr.total_credit, 0.00) - COALESCE(pm.total_paid, 0.00)) AS due_amount,
        COALESCE(cr.tx_count, 0) AS transaction_count
    FROM customers c
    LEFT JOIN (
        SELECT customer_id, 
               SUM((quantity - returned_quantity) * sale_price) AS total_credit,
               COUNT(id) AS tx_count
        FROM credit_transactions
        GROUP BY customer_id
    ) cr ON c.id = cr.customer_id
    LEFT JOIN (
        SELECT customer_id, 
               SUM(amount) AS total_paid
        FROM credit_payments
        GROUP BY customer_id
    ) pm ON c.id = pm.customer_id
    $where_sql
    ORDER BY due_amount DESC, c.name ASC
    LIMIT :limit OFFSET :offset";

    $data_stmt = $pdo->prepare($data_sql);
    foreach ($params as $k => $v) {
        $data_stmt->bindValue($k, $v);
    }
    $data_stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $data_stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $data_stmt->execute();
    $customer_rows = $data_stmt->fetchAll();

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
        .khata-badge {
            background-color: #fef2f2;
            color: #dc2626;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 0.85rem;
            font-weight: 700;
        }
        .khata-badge-clear {
            background-color: #ecfdf5;
            color: #059669;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 0.85rem;
            font-weight: 700;
        }
        .table-khata th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            padding: 12px 16px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }
        .table-khata td {
            padding: 14px 16px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.9rem;
        }
        .table-khata tbody tr:hover {
            background-color: #f8fafc;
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

        <!-- Customer Operation Flash Notifications -->
        <?php if ($msg === 'deleted'): ?>
            <div class="alert alert-success alert-dismissible fade show shadow-sm" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i>
                Customer deleted successfully.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if ($error_code === 'outstanding_due'): ?>
            <div class="alert alert-warning alert-dismissible fade show shadow-sm" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                This customer cannot be deleted because they still have an outstanding due amount.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif ($error_code === 'not_found'): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                <i class="bi bi-exclamation-octagon-fill me-2"></i>
                Customer record was not found.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif (!empty($error_code)): ?>
            <div class="alert alert-danger alert-dismissible fade show shadow-sm" role="alert">
                <i class="bi bi-exclamation-octagon-fill me-2"></i>
                An error occurred while deleting the customer.
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h2 class="page-title mb-0">Customer Credit (Qarz / Khata)</h2>
                    <span class="badge bg-primary px-3 py-2 rounded-pill" style="font-size: 0.85rem;">
                        <i class="bi bi-journal-bookmark-fill me-1"></i> DigiKhata Ledger
                    </span>
                </div>
                <p class="text-muted mb-0" style="font-size: 0.9rem;">
                    Manage customer credit records, track pending balances, and record payments (Jama)
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="current_sale.php" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-cart-plus"></i> New Credit Sale
                </a>
                <a href="today_sales.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-calendar-event"></i> Today's Sales
                </a>
            </div>
        </div>

        <!-- 4 Summary Metric Cards -->
       

        <!-- Customer Khata List Table Card -->
        <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h5 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="bi bi-people-fill text-primary"></i> Customer Ledgers Directory
                    </h5>
                    <span class="text-muted small">
                        Showing <?= $total_records > 0 ? min($offset + 1, $total_records) : 0 ?> - <?= min($offset + $limit, $total_records) ?> of <?= number_format($total_records) ?> customers
                    </span>
                </div>

                <!-- Customer Search Form -->
                <form method="GET" action="customer_credits.php" class="d-flex align-items-center gap-2 flex-grow-1 flex-sm-grow-0" style="max-width: 420px; width: 100%;">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0 text-muted">
                            <i class="bi bi-search"></i>
                        </span>
                        <input 
                            type="text" 
                            name="search" 
                            class="form-control border-start-0 ps-0" 
                            placeholder="Search by customer name or phone..." 
                            value="<?= htmlspecialchars($search) ?>"
                            autocomplete="off"
                        >
                        <?php if ($search !== ''): ?>
                            <a href="customer_credits.php" class="btn btn-outline-secondary" title="Clear Search">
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
                <table class="table table-khata table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">Customer Name</th>
                            <th scope="col">Phone Number</th>
                            <th scope="col" class="text-end">Total Credit</th>
                            <th scope="col" class="text-end">Total Paid</th>
                            <th scope="col" class="text-end">Due Amount</th>
                            <th scope="col" class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($customer_rows)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-5">
                                    <div class="text-muted">
                                        <div style="font-size: 2.5rem;" class="mb-2">📖</div>
                                        <h5 class="fw-semibold text-dark">No Customer Khata Records Found</h5>
                                        <?php if ($search !== ''): ?>
                                            <p class="small text-muted mb-3">No customers matched your search term "<strong><?= htmlspecialchars($search) ?></strong>".</p>
                                            <a href="customer_credits.php" class="btn btn-sm btn-outline-primary">Reset Filter</a>
                                        <?php else: ?>
                                            <p class="small text-muted mb-3">There are no customers with credit transactions recorded yet.</p>
                                            <a href="dashboard.php#sales-section" class="btn btn-sm btn-primary">
                                                <i class="bi bi-cart-plus me-1"></i> Make a Credit Sale
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php 
                            $row_index = $offset + 1;
                            foreach ($customer_rows as $c): 
                                $c_stats = getCustomerKhataStats($pdo, (int)$c['id']);
                                $display_credit = (float)$c_stats['total_credit'];
                                $display_paid   = (float)$c_stats['total_paid'];
                                $display_due    = (float)$c_stats['due_amount'];
                                $has_due        = $display_due > 0.0001;
                            ?>
                                <tr>
                                    <td class="text-muted small fw-semibold"><?= $row_index++ ?></td>
                                    <td>
                                        <div class="fw-bold text-dark d-flex align-items-center gap-2">
                                            <i class="bi bi-person-circle text-primary"></i>
                                            <span><?= htmlspecialchars($c['name']) ?></span>
                                        </div>
                                        <?php if (!empty($c['address'])): ?>
                                            <small class="text-muted ps-4" style="font-size: 0.775rem;">
                                                <i class="bi bi-geo-alt"></i> <?= htmlspecialchars($c['address']) ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($c['phone'])): ?>
                                            <span class="text-dark fw-medium">
                                                <i class="bi bi-telephone text-secondary me-1"></i> <?= htmlspecialchars($c['phone']) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted fst-italic">--</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <span class="fw-bold text-dark">Rs <?= number_format($display_credit, 2) ?></span>
                                    </td>
                                    <td class="text-end">
                                        <span class="fw-bold text-success">Rs <?= number_format($display_paid, 2) ?></span>
                                    </td>
                                    <td class="text-end">
                                        <?php if ($has_due): ?>
                                            <span class="khata-badge">
                                                Rs <?= number_format($display_due, 2) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="khata-badge-clear">
                                                <i class="bi bi-check-circle-fill me-1"></i> Paid (Rs 0.00)
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-inline-flex gap-1 align-items-center flex-wrap justify-content-center">
                                            <a href="customer_khata.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-primary fw-semibold d-inline-flex align-items-center gap-1">
                                                <i class="bi bi-journal-text"></i> View Khata
                                            </a>
                                            <?php if ($has_due): ?>
                                                <button 
                                                    type="button" 
                                                    class="btn btn-sm btn-outline-success fw-semibold btn-quick-payment"
                                                    data-id="<?= (int)$c['id'] ?>"
                                                    data-name="<?= htmlspecialchars($c['name']) ?>"
                                                    data-due="<?= $display_due ?>"
                                                    title="Quick Add Payment"
                                                >
                                                    <i class="bi bi-cash-stack"></i> Pay
                                                </button>
                                            <?php endif; ?>
                                            <button 
                                                type="button" 
                                                class="btn btn-sm btn-danger fw-semibold d-inline-flex align-items-center gap-1 btn-delete-customer"
                                                data-id="<?= (int)$c['id'] ?>"
                                                data-name="<?= htmlspecialchars($c['name']) ?>"
                                                data-due="<?= $display_due ?>"
                                                title="Delete Customer"
                                            >
                                                <i class="bi bi-trash"></i> Delete
                                            </button>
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
                    <nav aria-label="Customer pagination">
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

    <!-- Quick Add Payment Modal -->
    <div class="modal fade" id="quickPaymentModal" tabindex="-1" aria-labelledby="quickPaymentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title fs-6 fw-bold d-flex align-items-center gap-2" id="quickPaymentModalLabel">
                        <i class="bi bi-cash-coin"></i> Record Customer Payment (Jama)
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="quickPaymentForm">
                    <div class="modal-body p-4">
                        <input type="hidden" id="qp_customer_id" name="customer_id" value="">
                        
                        <div class="p-3 bg-light rounded-3 mb-3 border">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted small">Customer Name:</span>
                                <strong class="text-dark" id="qp_customer_name">--</strong>
                            </div>
                            <div class="d-flex justify-content-between">
                                <span class="text-muted small">Current Due Amount:</span>
                                <strong class="text-danger" id="qp_due_amount">Rs 0.00</strong>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="qp_amount" class="form-label fw-semibold text-dark">Payment Amount (Rs):</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-bold text-success">Rs</span>
                                <input 
                                    type="number" 
                                    step="0.01" 
                                    min="1" 
                                    class="form-control fw-bold fs-5 text-success" 
                                    id="qp_amount" 
                                    name="amount" 
                                    placeholder="0.00" 
                                    required
                                >
                                <button class="btn btn-outline-success" type="button" id="btnPayFullDue">Pay Full</button>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="qp_date" class="form-label fw-semibold text-dark">Payment Date:</label>
                            <input 
                                type="date" 
                                class="form-control" 
                                id="qp_date" 
                                name="payment_date" 
                                value="<?= date('Y-m-d') ?>" 
                                required
                            >
                        </div>

                        <div class="mb-0">
                            <label for="qp_note" class="form-label fw-semibold text-dark">Note / Description (Optional):</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="qp_note" 
                                name="note" 
                                placeholder="e.g. Cash received, Easypaisa, Bank transfer"
                            >
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success btn-sm fw-semibold d-inline-flex align-items-center gap-1" id="btnSubmitQuickPayment">
                            <i class="bi bi-check-circle"></i> Save Payment
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Hidden Form for POST Customer Deletion -->
    <form id="deleteCustomerForm" method="POST" action="delete_customer.php" style="display: none;">
        <input type="hidden" name="customer_id" id="deleteCustomerId" value="">
    </form>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        document.addEventListener("DOMContentLoaded", function () {
            const paymentModalEl = document.getElementById("quickPaymentModal");
            const paymentModal = paymentModalEl ? new bootstrap.Modal(paymentModalEl) : null;
            const paymentForm = document.getElementById("quickPaymentForm");
            const qpCustomerId = document.getElementById("qp_customer_id");
            const qpCustomerName = document.getElementById("qp_customer_name");
            const qpDueAmount = document.getElementById("qp_due_amount");
            const qpAmount = document.getElementById("qp_amount");
            const btnPayFull = document.getElementById("btnPayFullDue");
            const btnSubmit = document.getElementById("btnSubmitQuickPayment");

            let currentDueVal = 0;

            document.querySelectorAll(".btn-quick-payment").forEach(btn => {
                btn.addEventListener("click", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    const name = this.getAttribute("data-name");
                    const due = parseFloat(this.getAttribute("data-due"));

                    currentDueVal = due;
                    qpCustomerId.value = id;
                    qpCustomerName.textContent = name;
                    qpDueAmount.textContent = "Rs " + due.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    qpAmount.max = due;
                    qpAmount.value = "";

                    if (paymentModal) paymentModal.show();
                    setTimeout(() => { if (qpAmount) qpAmount.focus(); }, 400);
                });
            });

            if (btnPayFull) {
                btnPayFull.addEventListener("click", function () {
                    if (qpAmount) qpAmount.value = currentDueVal.toFixed(2);
                });
            }

            if (paymentForm) {
                paymentForm.addEventListener("submit", function (e) {
                    e.preventDefault();

                    const customerId = parseInt(qpCustomerId.value, 10);
                    const amount = parseFloat(qpAmount.value);
                    const dateVal = document.getElementById("qp_date").value;
                    const noteVal = document.getElementById("qp_note").value.trim();

                    if (!customerId || isNaN(amount) || amount <= 0) {
                        alert("Please enter a valid payment amount greater than zero.");
                        return;
                    }

                    if (amount > currentDueVal + 0.0001) {
                        alert("Payment amount cannot exceed current due amount of Rs " + currentDueVal.toFixed(2));
                        return;
                    }

                    btnSubmit.disabled = true;
                    btnSubmit.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

                    fetch("process_payment.php", {
                        method: "POST",
                        headers: { "Content-Type": "application/json" },
                        body: JSON.stringify({
                            customer_id: customerId,
                            amount: amount,
                            payment_date: dateVal,
                            note: noteVal
                        })
                    })
                    .then(async res => {
                        const data = await res.json();
                        if (!res.ok && !data.success) {
                            throw new Error(data.message || "Failed to save payment.");
                        }
                        return data;
                    })
                    .then(data => {
                        if (data.success) {
                            if (paymentModal) paymentModal.hide();
                            setTimeout(() => {
                                window.location.href = window.location.pathname + (window.location.search ? window.location.search + '&t=' : '?t=') + Date.now();
                            }, 250);
                        } else {
                            throw new Error(data.message || "Failed to record payment.");
                        }
                    })
                    .catch(err => {
                        alert("Error: " + err.message);
                    })
                    .finally(() => {
                        btnSubmit.disabled = false;
                        btnSubmit.innerHTML = '<i class="bi bi-check-circle"></i> Save Payment';
                    });
                });
            }

            // Customer Delete Handler
            document.querySelectorAll(".btn-delete-customer").forEach(btn => {
                btn.addEventListener("click", function (e) {
                    e.preventDefault();
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    const name = this.getAttribute("data-name") || "this customer";
                    const due = parseFloat(this.getAttribute("data-due")) || 0;

                    // Rule 2 & 3: Check current Due Amount. If > 0, block deletion and show warning.
                    if (due > 0.0001) {
                        const warningMsg = "This customer cannot be deleted because they still have an outstanding due amount.";
                        const alertBox = document.getElementById("alertContainer");
                        if (alertBox) {
                            alertBox.innerHTML = `
                                <div class="alert alert-warning alert-dismissible fade show shadow-sm" role="alert">
                                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                                    <strong>${name}:</strong> ${warningMsg}
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                            `;
                            alertBox.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                        alert(warningMsg);
                        return;
                    }

                    // Rule 4: If Due Amount is exactly 0, show confirmation dialog before deletion
                    const confirmMsg = "Are you sure you want to delete this customer?";
                    if (confirm(confirmMsg)) {
                        const delForm = document.getElementById("deleteCustomerForm");
                        const delIdInput = document.getElementById("deleteCustomerId");
                        if (delForm && delIdInput) {
                            delIdInput.value = id;
                            delForm.submit();
                        }
                    }
                });
            });
        });
    </script>
</body>
</html>

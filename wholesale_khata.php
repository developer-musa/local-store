<?php
/**
 * Wholesale Khata / Supplier Credit Ledger
 * Abbas Wholesale / Irshad Super Store
 * Tracks money owed to wholesalers/suppliers for credit purchases and repayments.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

// Flash notifications
$msg = trim($_GET['msg'] ?? '');
$error = trim($_GET['error'] ?? '');
$search = trim($_GET['search'] ?? '');
$page = isset($_GET['page']) && is_numeric($_GET['page']) ? (int)$_GET['page'] : 1;
if ($page < 1) $page = 1;
$limit = 15;
$offset = ($page - 1) * $limit;

$total_suppliers = 0;
$total_purchases_all = 0.00;
$total_paid_all = 0.00;
$total_due_all = 0.00;
$suppliers_with_due = 0;
$total_records = 0;
$total_pages = 1;
$supplier_rows = [];
$products_list = [];

try {
    // 1. Overall stats across all suppliers
    $stmt_tot_purch = $pdo->query("SELECT COALESCE(SUM(total_amount), 0.00) FROM supplier_purchases");
    $total_purchases_all = (float)$stmt_tot_purch->fetchColumn();

    $stmt_tot_ret = $pdo->query("SELECT COALESCE(SUM(total_amount), 0.00) FROM supplier_returns");
    $total_returns_all = (float)$stmt_tot_ret->fetchColumn();

    $stmt_tot_paid = $pdo->query("SELECT COALESCE(SUM(amount), 0.00) FROM supplier_payments");
    $total_paid_all = (float)$stmt_tot_paid->fetchColumn();

    $supp_balances_sql = "SELECT 
        COUNT(id) AS total_suppliers,
        COALESCE(SUM(GREATEST(0.00, (supp_purchases - supp_returns) - supp_payments)), 0.00) AS total_supplier_due,
        COUNT(CASE WHEN ((supp_purchases - supp_returns) - supp_payments) > 0.0001 THEN 1 END) AS due_suppliers_count
    FROM (
        SELECT 
            s.id,
            COALESCE(p.tot_purchase, 0.00) AS supp_purchases,
            COALESCE(ret.tot_returns, 0.00) AS supp_returns,
            COALESCE(pm.tot_paid, 0.00) AS supp_payments
        FROM supplier_accounts s
        LEFT JOIN (
            SELECT supplier_id, SUM(total_amount) AS tot_purchase
            FROM supplier_purchases
            GROUP BY supplier_id
        ) p ON s.id = p.supplier_id
        LEFT JOIN (
            SELECT supplier_id, SUM(total_amount) AS tot_returns
            FROM supplier_returns
            GROUP BY supplier_id
        ) ret ON s.id = ret.supplier_id
        LEFT JOIN (
            SELECT supplier_id, SUM(amount) AS tot_paid
            FROM supplier_payments
            GROUP BY supplier_id
        ) pm ON s.id = pm.supplier_id
        WHERE s.status = 'active'
    ) s_balances";
    $supp_summary = $pdo->query($supp_balances_sql)->fetch();
    $total_suppliers    = (int)($supp_summary['total_suppliers'] ?? 0);
    $total_due_all      = (float)($supp_summary['total_supplier_due'] ?? 0.00);
    $suppliers_with_due = (int)($supp_summary['due_suppliers_count'] ?? 0);

    // 2. Filtered list query
    $where_sql = "WHERE s.status = 'active'";
    $params = [];
    if ($search !== '') {
        $where_sql .= " AND (s.name LIKE :search OR s.phone LIKE :search OR s.address LIKE :search)";
        $params[':search'] = '%' . $search . '%';
    }

    $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM supplier_accounts s $where_sql");
    $count_stmt->execute($params);
    $total_records = (int)$count_stmt->fetchColumn();

    $total_pages = $total_records > 0 ? (int)ceil($total_records / $limit) : 1;
    if ($page > $total_pages) $page = $total_pages;
    $offset = ($page - 1) * $limit;
    if ($offset < 0) $offset = 0;

    $list_sql = "SELECT 
        s.id,
        s.name,
        s.phone,
        s.address,
        s.notes,
        s.created_at,
        COALESCE(p.total_purchases, 0.00) AS total_purchases,
        COALESCE(p.purchase_count, 0) AS purchase_count,
        COALESCE(ret.total_returns, 0.00) AS total_returns,
        COALESCE(ret.return_count, 0) AS return_count,
        COALESCE(pm.total_paid, 0.00) AS total_paid,
        COALESCE(pm.payment_count, 0) AS payment_count,
        GREATEST(0.00, (COALESCE(p.total_purchases, 0.00) - COALESCE(ret.total_returns, 0.00)) - COALESCE(pm.total_paid, 0.00)) AS current_due
    FROM supplier_accounts s
    LEFT JOIN (
        SELECT supplier_id, 
               SUM(total_amount) AS total_purchases,
               COUNT(id) AS purchase_count
        FROM supplier_purchases
        GROUP BY supplier_id
    ) p ON s.id = p.supplier_id
    LEFT JOIN (
        SELECT supplier_id, 
               SUM(total_amount) AS total_returns,
               COUNT(id) AS return_count
        FROM supplier_returns
        GROUP BY supplier_id
    ) ret ON s.id = ret.supplier_id
    LEFT JOIN (
        SELECT supplier_id, 
               SUM(amount) AS total_paid,
               COUNT(id) AS payment_count
        FROM supplier_payments
        GROUP BY supplier_id
    ) pm ON s.id = pm.supplier_id
    $where_sql
    ORDER BY current_due DESC, s.name ASC
    LIMIT :limit OFFSET :offset";

    $list_stmt = $pdo->prepare($list_sql);
    foreach ($params as $k => $v) {
        $list_stmt->bindValue($k, $v);
    }
    $list_stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $list_stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $list_stmt->execute();
    $supplier_rows = $list_stmt->fetchAll();

    // 3. Fetch products list for the dynamic credit purchase form
    $stmt_p = $pdo->query("SELECT id, name, barcode, buying_price, sale_price, quantity FROM products ORDER BY name ASC");
    $products_list = $stmt_p->fetchAll();

} catch (PDOException $e) {
    $error = "Database Error: " . $e->getMessage();
}

$brand_title = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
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
        .wholesale-hero {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #ffffff;
            border-radius: 18px;
            padding: 2rem 2.25rem;
            margin-bottom: 2rem;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.3);
            position: relative;
            overflow: hidden;
        }
        .wholesale-hero::after {
            content: "";
            position: absolute;
            top: -50%;
            right: -10%;
            width: 320px;
            height: 320px;
            background: radial-gradient(circle, rgba(234, 88, 12, 0.15) 0%, rgba(234, 88, 12, 0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }
        .stat-card-modern {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.03), 0 2px 4px -1px rgba(0,0,0,0.02);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
            position: relative;
            overflow: hidden;
        }
        .stat-card-modern:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 15px -3px rgba(0,0,0,0.06);
        }
        .stat-card-modern::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--accent-color, #4f46e5);
        }
        .stat-icon-circle {
            width: 46px;
            height: 46px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.35rem;
        }
        .table-wholesale th {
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
        .table-wholesale td {
            padding: 14px 16px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.9rem;
        }
        .table-wholesale tbody tr:hover {
            background-color: #fbfcfe;
        }
        .badge-due {
            background-color: #fef2f2;
            color: #dc2626;
            border: 1px solid #fecaca;
            padding: 5px 12px;
            border-radius: 8px;
            font-size: 0.85rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .badge-cleared {
            background-color: #ecfdf5;
            color: #059669;
            border: 1px solid #a7f3d0;
            padding: 5px 12px;
            border-radius: 8px;
            font-size: 0.85rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .search-pill-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 0.4rem 0.5rem 0.4rem 1rem;
            display: flex;
            align-items: center;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        .search-pill-box input {
            border: none;
            outline: none;
            width: 100%;
            font-size: 0.925rem;
            color: #FFFFFF;
        }
        .btn-action-khata {
            border-radius: 8px;
            padding: 6px 12px;
            font-size: 0.825rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }
        .product-item-row {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 10px 14px;
            margin-bottom: 10px;
            transition: background 0.15s ease;
        }
        .product-item-row:hover {
            background: #f8fafc;
        }
        /* Searchable Select & Dropdown Styling for Modals */
        .searchable-select-container {
            position: relative;
        }
        .search-dropdown-menu {
            border-color: #cbd5e1;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            background-color: #ffffff;
            border-radius: 10px;
            max-height: 240px;
            overflow-y: auto;
            z-index: 1070;
            left: 0;
            right: 0;
        }
        .search-dropdown-item {
            padding: 9px 13px;
            border-bottom: 1px solid #f1f5f9;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }
        .search-dropdown-item:last-child {
            border-bottom: none;
        }
        .search-dropdown-item:hover, .search-dropdown-item.active {
            background-color: #f8fafc;
        }
        .search-dropdown-item.selected {
            background-color: #eff6ff;
        }
        .search-dropdown-item .item-title {
            font-weight: 600;
            color: #FFFFFF;
            font-size: 0.9rem;
        }
        .search-dropdown-item .item-sub {
            font-size: 0.775rem;
            color: #64748b;
        }
        .search-dropdown-empty {
            padding: 16px 14px;
            text-align: center;
            color: #94a3b8;
            font-size: 0.85rem;
        }
    </style>
</head>
<body>

<?php require_once __DIR__ . '/navbar.php'; ?>

<main class="main-content py-4">
    <div class="container-fluid" style="max-width: 1400px;">

        <!-- Alert Notifications -->
        <?php if (!empty($msg)): ?>
            <div class="alert alert-success alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm rounded-3 mb-4" role="alert">
                <i class="bi bi-check-circle-fill fs-5 text-success"></i>
                <div class="fw-medium"><?= htmlspecialchars($msg) ?></div>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($error)): ?>
            <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm rounded-3 mb-4" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-5 text-danger"></i>
                <div class="fw-medium"><?= htmlspecialchars($error) ?></div>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Hero Header -->
        <div class="wholesale-hero d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div>
                <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill bg-white bg-opacity-10 text-warning mb-2" style="font-size: 0.8rem; font-weight: 600; letter-spacing: 0.05em; text-transform: uppercase;">
                    <i class="bi bi-truck"></i> Wholesale & Supplier Credit Ledger
                </div>
                <h2 class="fw-bold mb-1" style="letter-spacing: -0.02em;">Wholesale Khata</h2>
                <p class="text-white-50 mb-0" style="font-size: 0.95rem;">
                    Manage wholesale suppliers, record credit product purchases, track inventory additions, and monitor repayments.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-warning fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm" style="border-radius: 10px;" data-bs-toggle="modal" data-bs-target="#addSupplierModal">
                    <i class="bi bi-person-plus-fill"></i> Add Wholesale Supplier
                </button>
                <a href="add_supplier_purchase.php" class="btn btn-primary fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm text-white" style="border-radius: 10px; background: linear-gradient(135deg, #ea580c 0%, #f97316 100%); border: none;">
                    <i class="bi bi-cart-plus-fill"></i> Add Credit Purchase
                </a>
                <a href="supplier_return.php" class="btn btn-danger fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm text-white" style="border-radius: 10px; background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); border: none;">
                    <i class="bi bi-arrow-return-left"></i> Return to Wholesale
                </a>
                <button type="button" class="btn btn-success fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm" style="border-radius: 10px;" data-bs-toggle="modal" data-bs-target="#addPaymentModal">
                    <i class="bi bi-cash-stack"></i> Add Payment
                </button>
            </div>
        </div>

        <!-- 5 Summary Metrics Cards -->
        <div class="row g-3 mb-4">
            <!-- 1. Total Registered Suppliers -->
            <div class="col-12 col-sm-6 col-xl">
                <div class="stat-card-modern" style="--accent-color: #3b82f6;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Wholesale Suppliers</div>
                            <div class="fs-4 fw-bold text-dark mb-0"><?= number_format($total_suppliers) ?></div>
                            <div class="small text-muted mt-1"><?= $suppliers_with_due ?> with active dues</div>
                        </div>
                        <div class="stat-icon-circle bg-primary-subtle text-primary">
                            <i class="bi bi-building"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. Total Purchases (Credit) -->
            <div class="col-12 col-sm-6 col-xl">
                <div class="stat-card-modern" style="--accent-color: #6366f1;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Total Purchases</div>
                            <div class="fs-4 fw-bold text-dark mb-0">Rs. <?= number_format($total_purchases_all, 2) ?></div>
                            <div class="small text-muted mt-1">Lifetime credit orders</div>
                        </div>
                        <div class="stat-icon-circle bg-indigo-subtle text-indigo" style="background-color: #eef2ff; color: #4f46e5;">
                            <i class="bi bi-box-seam"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 3. Total Returns to Wholesalers -->
            <div class="col-12 col-sm-6 col-xl">
                <div class="stat-card-modern" style="--accent-color: #ef4444;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Total Returns</div>
                            <div class="fs-4 fw-bold text-danger mb-0">Rs. <?= number_format($total_returns_all, 2) ?></div>
                            <div class="small text-muted mt-1">Goods returned to suppliers</div>
                        </div>
                        <div class="stat-icon-circle bg-danger-subtle text-danger" style="background-color: #fef2f2; color: #ef4444;">
                            <i class="bi bi-arrow-return-left"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 4. Total Paid to Suppliers -->
            <div class="col-12 col-sm-6 col-xl">
                <div class="stat-card-modern" style="--accent-color: #10b981;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Total Paid to Suppliers</div>
                            <div class="fs-4 fw-bold text-success mb-0">Rs. <?= number_format($total_paid_all, 2) ?></div>
                            <div class="small text-muted mt-1">Total repayments cleared</div>
                        </div>
                        <div class="stat-icon-circle bg-success-subtle text-success">
                            <i class="bi bi-check2-circle"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 5. Total Current Due (Amount Payable) -->
            <div class="col-12 col-sm-6 col-xl">
                <div class="stat-card-modern" style="--accent-color: <?= $total_due_all > 0.0001 ? '#ea580c' : '#10b981' ?>;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Current Due (Payable)</div>
                            <div class="fs-4 fw-bold mb-0" style="color: <?= $total_due_all > 0.0001 ? '#ea580c' : '#059669' ?>;">
                                Rs. <?= number_format($total_due_all, 2) ?>
                            </div>
                            <div class="small text-muted mt-1"><?= $total_due_all > 0.0001 ? 'I owe to wholesalers' : 'All supplier dues cleared' ?></div>
                        </div>
                        <div class="stat-icon-circle" style="background-color: <?= $total_due_all > 0.0001 ? '#fff7ed' : '#ecfdf5' ?>; color: <?= $total_due_all > 0.0001 ? '#ea580c' : '#059669' ?>;">
                            <i class="bi <?= $total_due_all > 0.0001 ? 'bi-exclamation-circle' : 'bi-shield-check' ?>"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Supplier Table Card -->
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
            <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <h5 class="fw-bold text-dark mb-0 d-flex align-items-center gap-2">
                        <i class="bi bi-people-fill text-primary"></i> Wholesalers / Suppliers List
                        <span class="badge bg-secondary-subtle text-secondary rounded-pill fw-normal" style="font-size: 0.75rem;">
                            <?= $total_records ?> supplier<?= $total_records === 1 ? '' : 's' ?>
                        </span>
                    </h5>
                </div>
                
                <!-- Search Box -->
                <div style="min-width: 280px; max-width: 420px; width: 100%;">
                    <form method="GET" action="wholesale_khata.php" class="d-flex gap-2">
                        <div class="search-pill-box flex-grow-1">
                            <i class="bi bi-search text-muted me-2"></i>
                            <input type="text" name="search" placeholder="Search supplier by name, phone, address..." value="<?= htmlspecialchars($search) ?>">
                        </div>
                        <?php if ($search !== ''): ?>
                            <a href="wholesale_khata.php" class="btn btn-outline-secondary d-flex align-items-center" title="Clear filter">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary d-flex align-items-center px-3" style="border-radius: 10px;">Search</button>
                    </form>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-wholesale mb-0">
                    <thead>
                        <tr>
                            <th style="width: 50px;">#</th>
                            <th>Wholesale / Supplier Name</th>
                            <th>Phone Number</th>
                            <th>Address</th>
                            <th class="text-end">Total Purchases</th>
                            <th class="text-end">Total Returns</th>
                            <th class="text-end">Total Paid</th>
                            <th class="text-end">Current Due</th>
                            <th class="text-center">Status</th>
                            <th class="text-end" style="min-width: 220px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($supplier_rows)): ?>
                            <tr>
                                <td colspan="10" class="text-center py-5">
                                    <div class="py-4">
                                        <i class="bi bi-truck text-muted" style="font-size: 3rem; opacity: 0.4;"></i>
                                        <h6 class="fw-bold text-dark mt-3 mb-1">No Wholesale Suppliers Found</h6>
                                        <p class="text-muted small mb-3">
                                            <?= $search !== '' ? "No suppliers matching '" . htmlspecialchars($search) . "'" : "You haven't added any wholesalers/suppliers yet." ?>
                                        </p>
                                        <button type="button" class="btn btn-primary btn-sm px-3 py-2" data-bs-toggle="modal" data-bs-target="#addSupplierModal">
                                            <i class="bi bi-plus-lg me-1"></i> Add First Wholesale Supplier
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($supplier_rows as $idx => $s): ?>
                                <?php 
                                    $row_num = $offset + $idx + 1;
                                    $s_purchases = (float)$s['total_purchases'];
                                    $s_returns   = (float)$s['total_returns'];
                                    $s_paid      = (float)$s['total_paid'];
                                    $s_due       = (float)$s['current_due'];
                                    $is_cleared  = ($s_due <= 0.0001);
                                ?>
                                <tr>
                                    <td class="text-muted fw-semibold"><?= $row_num ?></td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($s['name']) ?></div>
                                        <?php if (!empty($s['notes'])): ?>
                                            <div class="text-muted" style="font-size: 0.775rem; max-width: 240px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($s['notes']) ?>">
                                                <i class="bi bi-sticky me-1"></i><?= htmlspecialchars($s['notes']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($s['phone'])): ?>
                                            <a href="tel:<?= htmlspecialchars($s['phone']) ?>" class="text-decoration-none text-dark fw-medium d-inline-flex align-items-center gap-1">
                                                <i class="bi bi-telephone text-primary"></i> <?= htmlspecialchars($s['phone']) ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted fst-italic">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($s['address'])): ?>
                                            <span class="text-muted" title="<?= htmlspecialchars($s['address']) ?>">
                                                <i class="bi bi-geo-alt text-danger me-1"></i><?= htmlspecialchars(mb_strimwidth($s['address'], 0, 30, '...')) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted fst-italic">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end fw-semibold text-dark">
                                        Rs. <?= number_format($s_purchases, 2) ?>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= (int)$s['purchase_count'] ?> order(s)</div>
                                    </td>
                                    <td class="text-end fw-semibold text-danger">
                                        Rs. <?= number_format($s_returns, 2) ?>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= (int)$s['return_count'] ?> return(s)</div>
                                    </td>
                                    <td class="text-end fw-semibold text-success">
                                        Rs. <?= number_format($s_paid, 2) ?>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= (int)$s['payment_count'] ?> payment(s)</div>
                                    </td>
                                    <td class="text-end fw-bold" style="color: <?= $is_cleared ? '#059669' : '#ea580c' ?>; font-size: 0.95rem;">
                                        Rs. <?= number_format($s_due, 2) ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($is_cleared): ?>
                                            <span class="badge-cleared">
                                                <i class="bi bi-check-circle-fill"></i> PAID / CLEARED
                                            </span>
                                        <?php else: ?>
                                            <span class="badge-due">
                                                <i class="bi bi-exclamation-circle-fill"></i> Due: Rs. <?= number_format($s_due, 2) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex align-items-center gap-1">
                                            <!-- View Khata -->
                                            <a href="supplier_khata.php?id=<?= $s['id'] ?>" class="btn btn-sm btn-primary btn-action-khata" title="Open Supplier Credit Ledger">
                                                <i class="bi bi-journal-text"></i> View Khata
                                            </a>

                                            <!-- Dropdown Quick Actions -->
                                            <div class="dropdown">
                                                <button class="btn btn-sm btn-light border dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Supplier Actions">
                                                    <i class="bi bi-three-dots-vertical"></i>
                                                </button>
                                                <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                                    <li>
                                                        <a class="dropdown-item d-flex align-items-center gap-2" href="add_supplier_purchase.php?supplier_id=<?= $s['id'] ?>">
                                                            <i class="bi bi-cart-plus text-primary"></i> Add Purchase
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item d-flex align-items-center gap-2 text-danger fw-semibold" href="supplier_return.php?supplier_id=<?= $s['id'] ?>">
                                                            <i class="bi bi-arrow-return-left text-danger"></i> Return to Wholesale
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item d-flex align-items-center gap-2" href="#" onclick="openQuickPayment(<?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['name'])) ?>', <?= $s_due ?>); return false;">
                                                            <i class="bi bi-cash-stack text-success"></i> Add Payment
                                                        </a>
                                                    </li>
                                                    <li><hr class="dropdown-divider"></li>
                                                    <li>
                                                        <a class="dropdown-item d-flex align-items-center gap-2" href="#" onclick='openEditSupplier(<?= json_encode($s, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>); return false;'>
                                                            <i class="bi bi-pencil-square text-secondary"></i> Edit Supplier
                                                        </a>
                                                    </li>
                                                    <li>
                                                        <a class="dropdown-item d-flex align-items-center gap-2 text-danger" href="#" onclick="openDeleteSupplier(<?= $s['id'] ?>, '<?= htmlspecialchars(addslashes($s['name'])) ?>', <?= (int)$s['purchase_count'] ?>, <?= (int)$s['payment_count'] ?>, <?= $s_due ?>); return false;">
                                                            <i class="bi bi-trash3"></i> Delete
                                                        </a>
                                                    </li>
                                                </ul>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Pagination -->
            <?php if ($total_pages > 1): ?>
                <div class="card-footer bg-white py-3 px-4 border-top d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <span class="text-muted small">
                        Showing <?= $offset + 1 ?> to <?= min($offset + $limit, $total_records) ?> of <?= $total_records ?> suppliers
                    </span>
                    <nav aria-label="Page navigation">
                        <ul class="pagination pagination-sm mb-0">
                            <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $page - 1 ?>&search=<?= urlencode($search) ?>">Previous</a>
                            </li>
                            <?php for ($p = 1; $p <= $total_pages; $p++): ?>
                                <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                                    <a class="page-link" href="?page=<?= $p ?>&search=<?= urlencode($search) ?>"><?= $p ?></a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?= $page >= $total_pages ? 'disabled' : '' ?>">
                                <a class="page-link" href="?page=<?= $page + 1 ?>&search=<?= urlencode($search) ?>">Next</a>
                            </li>
                        </ul>
                    </nav>
                </div>
            <?php endif; ?>
        </div>

    </div>
</main>

<!-- ============================================================
     MODAL 1: ADD WHOLESALE SUPPLIER
     ============================================================ -->
<div class="modal fade" id="addSupplierModal" tabindex="-1" aria-labelledby="addSupplierModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST">
                <input type="hidden" name="action" value="add_supplier">
                <div class="modal-header bg-light border-bottom py-3 px-4 rounded-top-4">
                    <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="addSupplierModalLabel">
                        <i class="bi bi-truck text-warning"></i> Add New Wholesale Supplier
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Supplier / Wholesaler Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control rounded-3" placeholder="e.g. Al-Madina Traders" required autofocus>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Phone Number</label>
                        <input type="text" name="phone" class="form-control rounded-3" placeholder="e.g. 03001234567">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Business Address</label>
                        <textarea name="address" rows="2" class="form-control rounded-3" placeholder="e.g. Wholesale Market, Shop #12, City"></textarea>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold text-dark">Notes / Reference</label>
                        <textarea name="notes" rows="2" class="form-control rounded-3" placeholder="Additional details or supplier payment terms..."></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4">
                    <button type="button" class="btn btn-secondary rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning fw-bold rounded-3 px-4">
                        <i class="bi bi-check2-circle me-1"></i> Save Supplier
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================
     MODAL 2: EDIT WHOLESALE SUPPLIER
     ============================================================ -->
<div class="modal fade" id="editSupplierModal" tabindex="-1" aria-labelledby="editSupplierModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST">
                <input type="hidden" name="action" value="edit_supplier">
                <input type="hidden" name="supplier_id" id="edit_supplier_id">
                <input type="hidden" name="redirect_to" value="wholesale_khata.php">
                <div class="modal-header bg-light border-bottom py-3 px-4 rounded-top-4">
                    <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="editSupplierModalLabel">
                        <i class="bi bi-pencil-square text-primary"></i> Edit Wholesale Supplier
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Supplier Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="edit_supplier_name" class="form-control rounded-3" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Phone Number</label>
                        <input type="text" name="phone" id="edit_supplier_phone" class="form-control rounded-3">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Business Address</label>
                        <textarea name="address" id="edit_supplier_address" rows="2" class="form-control rounded-3"></textarea>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold text-dark">Notes / Reference</label>
                        <textarea name="notes" id="edit_supplier_notes" rows="2" class="form-control rounded-3"></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4">
                    <button type="button" class="btn btn-secondary rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary fw-bold rounded-3 px-4">
                        <i class="bi bi-check2-circle me-1"></i> Update Supplier
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================
     MODAL 3: ADD CREDIT PURCHASE (MULTI-PRODUCT INVOICE)
     ============================================================ -->
<div class="modal fade" id="addPurchaseModal" tabindex="-1" aria-labelledby="addPurchaseModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST" id="purchaseForm">
                <input type="hidden" name="action" value="add_purchase">
                <input type="hidden" name="redirect_to" value="wholesale_khata.php">
                <div class="modal-header bg-dark text-white border-bottom py-3 px-4 rounded-top-4">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-cart-plus-fill text-warning fs-5"></i>
                        <div>
                            <h5 class="modal-title fw-bold text-white mb-0" id="addPurchaseModalLabel">Add Credit Purchase (Bought From Wholesaler)</h5>
                            <span class="small text-white-50" style="font-size: 0.775rem;">Products purchased on credit will increase supplier due and update inventory stock</span>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    
                    <!-- Header Info Row -->
                    <div class="row g-3 mb-4 p-3 bg-light rounded-3 border">
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold text-dark">Select Wholesale Supplier <span class="text-danger">*</span></label>
                            <select name="supplier_id" id="purchase_supplier_id" class="form-select rounded-3" required>
                                <option value="">-- Choose Supplier --</option>
                                <?php foreach ($supplier_rows as $s): ?>
                                    <option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?> (<?= !empty($s['phone']) ? htmlspecialchars($s['phone']) : 'No phone' ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6 col-md-4">
                            <label class="form-label fw-semibold text-dark">Purchase Date <span class="text-danger">*</span></label>
                            <input type="date" name="purchase_date" class="form-control rounded-3" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12 col-sm-6 col-md-4">
                            <label class="form-label fw-semibold text-dark">Invoice / Bill # (Optional)</label>
                            <input type="text" name="invoice_no" class="form-control rounded-3" placeholder="Auto-generated if blank">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold text-dark">Notes / Reference (Optional)</label>
                            <input type="text" name="notes" class="form-control rounded-3" placeholder="e.g. Credit terms 30 days, Bilty #, etc.">
                        </div>
                    </div>

                    <!-- Products Table Header -->
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="fw-bold text-dark mb-0">
                            <i class="bi bi-boxes text-primary me-1"></i> Products Bought (Itemized)
                        </h6>
                        <button type="button" class="btn btn-sm btn-outline-primary fw-semibold rounded-pill px-3" onclick="addPurchaseRow()">
                            <i class="bi bi-plus-lg me-1"></i> Add Another Product
                        </button>
                    </div>

                    <div id="purchaseItemsContainer">
                        <!-- Dynamic Item Rows Inserted Here -->
                    </div>

                    <!-- Live Total Calculation Bar -->
                    <div class="d-flex justify-content-between align-items-center p-3 mt-3 rounded-3" style="background-color: #fff7ed; border: 1px solid #fed7aa;">
                        <span class="fw-bold text-dark fs-6">
                            <i class="bi bi-calculator me-1 text-warning"></i> Total Purchase Amount:
                        </span>
                        <div class="fs-4 fw-bold" style="color: #ea580c;" id="purchaseGrandTotalDisplay">
                            Rs. 0.00
                        </div>
                    </div>

                </div>
                <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4 d-flex justify-content-between">
                    <button type="button" class="btn btn-secondary rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning fw-bold rounded-3 px-4 text-dark" style="background: linear-gradient(135deg, #f59e0b 0%, #ea580c 100%); border: none; color: white !important;">
                        <i class="bi bi-check2-circle me-1"></i> Save Credit Purchase
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================
     MODAL 4: ADD PAYMENT TO WHOLESALER
     ============================================================ -->
<div class="modal fade" id="addPaymentModal" tabindex="-1" aria-labelledby="addPaymentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST">
                <input type="hidden" name="action" value="add_payment">
                <input type="hidden" name="redirect_to" value="wholesale_khata.php">
                <div class="modal-header bg-success text-white border-bottom py-3 px-4 rounded-top-4">
                    <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2" id="addPaymentModalLabel">
                        <i class="bi bi-cash-stack"></i> Record Payment to Supplier
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Select Wholesale Supplier <span class="text-danger">*</span></label>
                        <div class="searchable-select-container position-relative" id="paymentSupplierSearchWrapper">
                            <div class="input-group">
                                <span class="input-group-text bg-white text-muted border-end-0 rounded-start-3"><i class="bi bi-search"></i></span>
                                <input type="text" 
                                    id="payment_supplier_search_input" 
                                    class="form-control border-start-0" 
                                    placeholder="Search Wholesale Supplier..." 
                                    autocomplete="off"
                                    required
                                    onfocus="openPaymentSupplierDropdown()"
                                    oninput="onPaymentSupplierSearchInput()"
                                    onkeydown="onPaymentSupplierSearchKeydown(event)">
                                <button type="button" class="btn btn-outline-secondary border-start-0 bg-white rounded-end-3" id="clearPaymentSupplierBtn" onclick="clearPaymentSupplierSelection()" title="Clear supplier" style="display: none;">
                                    <i class="bi bi-x-lg text-muted"></i>
                                </button>
                            </div>

                            <!-- Hidden select keeping name="supplier_id", id="payment_supplier_id", and existing options -->
                            <select name="supplier_id" id="payment_supplier_id" class="d-none">
                                <option value="">-- Choose Supplier --</option>
                                <?php foreach ($supplier_rows as $s): ?>
                                    <option value="<?= $s['id'] ?>" data-name="<?= htmlspecialchars($s['name'], ENT_QUOTES) ?>" data-due="<?= (float)$s['current_due'] ?>" data-phone="<?= htmlspecialchars($s['phone'] ?? '', ENT_QUOTES) ?>">
                                        <?= htmlspecialchars($s['name']) ?> (Due: Rs. <?= number_format((float)$s['current_due'], 2) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <!-- Live Search Dropdown Menu -->
                            <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none" id="paymentSupplierDropdown" onmousedown="event.preventDefault()">
                            </div>
                        </div>
                    </div>
                    
                    <div id="paymentDueNotice" class="alert alert-warning py-2 px-3 small rounded-3 d-none mb-3">
                        Current Outstanding Due: <strong id="paymentDueAmount">Rs. 0.00</strong>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-12 col-sm-6">
                            <label class="form-label fw-semibold text-dark">Payment Date <span class="text-danger">*</span></label>
                            <input type="date" name="payment_date" class="form-control rounded-3" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label fw-semibold text-dark">Payment Method <span class="text-danger">*</span></label>
                            <select name="payment_method" class="form-select rounded-3" required>
                                <option value="Cash" selected>Cash</option>
                                <option value="Bank">Bank Transfer</option>
                                <option value="Online Transfer">Online / EasyPaisa / JazzCash</option>
                                <option value="Cheque">Cheque</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark">Amount Paid (PKR) <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text bg-light fw-bold text-muted">Rs.</span>
                            <input type="number" step="0.01" min="0.01" name="amount" id="payment_amount_input" class="form-control form-control-lg rounded-end-3 fw-bold text-success" placeholder="0.00" required>
                        </div>
                    </div>

                    <div class="mb-0">
                        <label class="form-label fw-semibold text-dark">Reference / Transaction Note (Optional)</label>
                        <input type="text" name="reference_note" class="form-control rounded-3" placeholder="e.g. Bank slip #, paid by Abbas, etc.">
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4">
                    <button type="button" class="btn btn-secondary rounded-3 px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success fw-bold rounded-3 px-4">
                        <i class="bi bi-check2-circle me-1"></i> Save Payment
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ============================================================
     MODAL 5: DELETE SUPPLIER PROTECTION MODAL
     ============================================================ -->
<div class="modal fade" id="deleteSupplierModal" tabindex="-1" aria-labelledby="deleteSupplierModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST">
                <input type="hidden" name="action" value="delete_supplier">
                <input type="hidden" name="supplier_id" id="delete_supplier_id">
                <div class="modal-header bg-danger text-white border-bottom py-3 px-4 rounded-top-4">
                    <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2" id="deleteSupplierModalLabel">
                        <i class="bi bi-exclamation-triangle-fill"></i> Delete Wholesale Supplier
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4 text-center">
                    <div id="deleteWarningBlocked" class="d-none">
                        <div class="text-danger mb-3">
                            <i class="bi bi-shield-lock-fill" style="font-size: 3.5rem;"></i>
                        </div>
                        <h5 class="fw-bold text-dark mb-2">Deletion Prohibited!</h5>
                        <p class="text-muted small mb-3" id="deleteBlockedMsg">
                            This supplier has recorded transactions and cannot be deleted to protect accounting audit trails.
                        </p>
                        <div class="alert alert-warning text-start small mb-0">
                            <i class="bi bi-info-circle-fill me-1"></i> To protect financial records and inventory history, wholesale suppliers with purchases or payments cannot be deleted.
                        </div>
                    </div>

                    <div id="deleteAllowedContent" class="d-none">
                        <div class="text-warning mb-3">
                            <i class="bi bi-trash3 text-danger" style="font-size: 3.5rem;"></i>
                        </div>
                        <h5 class="fw-bold text-dark mb-2">Confirm Supplier Deletion</h5>
                        <p class="text-muted mb-3">
                            Are you sure you want to permanently remove <strong id="deleteSupplierNameText"></strong>?
                        </p>
                        <p class="text-muted small mb-0">
                            This supplier has zero transactions and can be safely deleted.
                        </p>
                    </div>
                </div>
                <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4 d-flex justify-content-between">
                    <button type="button" class="btn btn-secondary rounded-3 px-3" data-bs-dismiss="modal">Close</button>
                    <button type="submit" id="btnConfirmDelete" class="btn btn-danger fw-bold rounded-3 px-4 d-none">
                        <i class="bi bi-trash3 me-1"></i> Yes, Delete
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Bootstrap 5 JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<!-- Available Products Data for Purchase JS -->
<script>
const AVAILABLE_PRODUCTS = <?= json_encode($products_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

// Dynamic row addition for purchases
let rowCounter = 0;

function addPurchaseRow(defaultProdId = null, defaultQty = 1) {
    rowCounter++;
    const container = document.getElementById('purchaseItemsContainer');

    const rowDiv = document.createElement('div');
    rowDiv.className = 'product-item-row';
    rowDiv.id = `row_${rowCounter}`;

    let optionsHtml = '<option value="">-- Select Product or Type Below --</option>';
    AVAILABLE_PRODUCTS.forEach(p => {
        const isSel = (defaultProdId && p.id == defaultProdId) ? 'selected' : '';
        optionsHtml += `<option value="${p.id}" data-name="${p.name}" data-price="${p.buying_price}" ${isSel}>${p.name} (Stock: ${p.quantity} | Buy: Rs. ${parseFloat(p.buying_price).toFixed(2)})</option>`;
    });

    rowDiv.innerHTML = `
        <div class="row g-2 align-items-center">
            <div class="col-12 col-md-5">
                <label class="form-label small fw-semibold text-muted mb-1">Catalog Product</label>
                <select name="product_id[]" class="form-select form-select-sm prod-select" onchange="onProductSelect(${rowCounter})">
                    ${optionsHtml}
                </select>
                <input type="text" name="product_name[]" class="form-control form-control-sm mt-1 prod-name-input" placeholder="Or custom product name" required>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1">Quantity</label>
                <input type="number" name="quantity[]" class="form-control form-control-sm text-center fw-bold qty-input" value="${defaultQty}" min="1" oninput="calculateRow(${rowCounter})" required>
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1">Buying Price (Rs.)</label>
                <input type="number" step="0.01" min="0" name="buying_price[]" class="form-control form-control-sm text-end fw-bold price-input" value="0.00" oninput="calculateRow(${rowCounter})" required>
            </div>
            <div class="col-3 col-md-2">
                <label class="form-label small fw-semibold text-muted mb-1">Line Total</label>
                <div class="fw-bold text-end pt-1 line-total-display text-dark" style="font-size: 0.95rem;">Rs. 0.00</div>
            </div>
            <div class="col-1 col-md-1 text-end">
                <label class="form-label small fw-semibold text-muted mb-1 d-none d-md-block">&nbsp;</label>
                <div>
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="removePurchaseRow(${rowCounter})" title="Remove item">
                        <i class="bi bi-trash3"></i>
                    </button>
                </div>
            </div>
        </div>
    `;

    container.appendChild(rowDiv);

    if (defaultProdId) {
        onProductSelect(rowCounter);
    } else {
        calculateRow(rowCounter);
    }
}

function removePurchaseRow(rowId) {
    const row = document.getElementById(`row_${rowId}`);
    if (row) {
        row.remove();
        calculateGrandTotal();
    }
}

function onProductSelect(rowId) {
    const row = document.getElementById(`row_${rowId}`);
    if (!row) return;

    const select = row.querySelector('.prod-select');
    const nameInput = row.querySelector('.prod-name-input');
    const priceInput = row.querySelector('.price-input');

    const selectedOption = select.options[select.selectedIndex];
    if (selectedOption && selectedOption.value) {
        const prodName = selectedOption.getAttribute('data-name');
        const prodPrice = parseFloat(selectedOption.getAttribute('data-price') || 0);

        nameInput.value = prodName;
        priceInput.value = prodPrice.toFixed(2);
    }
    calculateRow(rowId);
}

function calculateRow(rowId) {
    const row = document.getElementById(`row_${rowId}`);
    if (!row) return;

    const qtyInput = row.querySelector('.qty-input');
    const priceInput = row.querySelector('.price-input');
    const display = row.querySelector('.line-total-display');

    const qty = parseInt(qtyInput.value, 10) || 0;
    const price = parseFloat(priceInput.value) || 0;

    const total = qty * price;
    display.textContent = 'Rs. ' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    calculateGrandTotal();
}

function calculateGrandTotal() {
    let grandTotal = 0;
    const rows = document.querySelectorAll('.product-item-row');

    rows.forEach(row => {
        const qty = parseInt(row.querySelector('.qty-input').value, 10) || 0;
        const price = parseFloat(row.querySelector('.price-input').value) || 0;
        grandTotal += (qty * price);
    });

    const display = document.getElementById('purchaseGrandTotalDisplay');
    if (display) {
        display.textContent = 'Rs. ' + grandTotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
}

// Modal helper functions
function openQuickPurchase(supplierId, supplierName) {
    const select = document.getElementById('purchase_supplier_id');
    if (select) {
        select.value = supplierId;
    }
    const container = document.getElementById('purchaseItemsContainer');
    container.innerHTML = '';
    addPurchaseRow();

    const modal = new bootstrap.Modal(document.getElementById('addPurchaseModal'));
    modal.show();
}

function openQuickPayment(supplierId, supplierName, currentDue) {
    const select = document.getElementById('payment_supplier_id');
    if (select) {
        if (!select.querySelector(`option[value="${supplierId}"]`)) {
            const opt = document.createElement('option');
            opt.value = supplierId;
            opt.textContent = supplierName;
            opt.setAttribute('data-name', supplierName);
            opt.setAttribute('data-due', currentDue);
            select.appendChild(opt);
        }
        select.value = supplierId;
    }
    const searchInput = document.getElementById('payment_supplier_search_input');
    const clearBtn = document.getElementById('clearPaymentSupplierBtn');
    if (searchInput) {
        searchInput.value = supplierName;
        searchInput.setCustomValidity('');
        searchInput.classList.add('border-end-0');
    }
    if (clearBtn) {
        clearBtn.style.display = 'block';
    }
    const dueAmountDisplay = document.getElementById('paymentDueAmount');
    const dueNotice = document.getElementById('paymentDueNotice');
    if (dueAmountDisplay && dueNotice) {
        dueAmountDisplay.textContent = 'Rs. ' + currentDue.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        dueNotice.classList.remove('d-none');
    }
    const amtInput = document.getElementById('payment_amount_input');
    if (amtInput && currentDue > 0) {
        amtInput.value = currentDue.toFixed(2);
    }

    const modal = new bootstrap.Modal(document.getElementById('addPaymentModal'));
    modal.show();
}

function openEditSupplier(supplier) {
    document.getElementById('edit_supplier_id').value = supplier.id;
    document.getElementById('edit_supplier_name').value = supplier.name || '';
    document.getElementById('edit_supplier_phone').value = supplier.phone || '';
    document.getElementById('edit_supplier_address').value = supplier.address || '';
    document.getElementById('edit_supplier_notes').value = supplier.notes || '';

    const modal = new bootstrap.Modal(document.getElementById('editSupplierModal'));
    modal.show();
}

function openDeleteSupplier(supplierId, supplierName, purchaseCount, paymentCount, currentDue) {
    document.getElementById('delete_supplier_id').value = supplierId;
    document.getElementById('deleteSupplierNameText').textContent = supplierName;

    const blockedDiv = document.getElementById('deleteWarningBlocked');
    const allowedDiv = document.getElementById('deleteAllowedContent');
    const btnConfirm = document.getElementById('btnConfirmDelete');
    const blockedMsg = document.getElementById('deleteBlockedMsg');

    if (purchaseCount > 0 || paymentCount > 0 || currentDue > 0.0001) {
        // Block deletion
        blockedDiv.classList.remove('d-none');
        allowedDiv.classList.add('d-none');
        btnConfirm.classList.add('d-none');

        blockedMsg.textContent = `Supplier '${supplierName}' has ${purchaseCount} credit purchase(s), ${paymentCount} payment record(s), and an outstanding balance of Rs. ${currentDue.toFixed(2)}. In accordance with Wholesale Khata financial security, suppliers with transaction history cannot be deleted.`;
    } else {
        // Safe deletion
        blockedDiv.classList.add('d-none');
        allowedDiv.classList.remove('d-none');
        btnConfirm.classList.remove('d-none');
    }

    const modal = new bootstrap.Modal(document.getElementById('deleteSupplierModal'));
    modal.show();
}

// ============================================================
// Searchable Supplier Dropdown for Record Payment Modal
// ============================================================
function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function getPaymentSuppliersList() {
    const select = document.getElementById('payment_supplier_id');
    if (!select) return [];
    const list = [];
    for (let i = 0; i < select.options.length; i++) {
        const opt = select.options[i];
        if (opt.value) {
            list.push({
                id: opt.value,
                name: opt.getAttribute('data-name') || opt.textContent.replace(/\s*\(Due:.*?\)$/, '').trim(),
                due: parseFloat(opt.getAttribute('data-due') || 0),
                phone: opt.getAttribute('data-phone') || ''
            });
        }
    }
    return list;
}

function openPaymentSupplierDropdown() {
    renderPaymentSupplierDropdown();
}

function closePaymentSupplierDropdown() {
    const dd = document.getElementById('paymentSupplierDropdown');
    if (dd) dd.classList.add('d-none');
}

function onPaymentSupplierSearchInput() {
    const input = document.getElementById('payment_supplier_search_input');
    const clearBtn = document.getElementById('clearPaymentSupplierBtn');
    const select = document.getElementById('payment_supplier_id');

    if (input && clearBtn) {
        if (input.value) {
            clearBtn.style.display = 'block';
            input.classList.add('border-end-0');
        } else {
            clearBtn.style.display = 'none';
            input.classList.remove('border-end-0');
        }
    }

    if (select && select.value) {
        const suppliers = getPaymentSuppliersList();
        const current = suppliers.find(s => String(s.id) === String(select.value));
        if (current && current.name.toLowerCase() !== (input ? input.value.trim().toLowerCase() : '')) {
            select.value = '';
            select.dispatchEvent(new Event('change'));
        }
    }

    renderPaymentSupplierDropdown();
}

function renderPaymentSupplierDropdown() {
    const input = document.getElementById('payment_supplier_search_input');
    const dropdown = document.getElementById('paymentSupplierDropdown');
    const select = document.getElementById('payment_supplier_id');
    if (!input || !dropdown) return;

    const query = input.value.trim().toLowerCase();
    const suppliers = getPaymentSuppliersList();
    const currentSelectedId = select ? select.value : '';

    let matches = suppliers.filter(s => {
        if (!query) return true;
        const nameMatch = s.name && s.name.toLowerCase().includes(query);
        const phoneMatch = s.phone && s.phone.toLowerCase().includes(query);
        return nameMatch || phoneMatch;
    });

    if (matches.length === 0) {
        dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-search me-1"></i> No wholesale suppliers found matching "${escapeHtml(query)}"</div>`;
    } else {
        let html = '';
        matches.forEach((s, idx) => {
            const isSelected = String(s.id) === String(currentSelectedId);
            const due = parseFloat(s.due || 0);
            const dueBadge = due > 0 
                ? `<span class="badge bg-warning-subtle text-warning-emphasis fw-bold">Due: Rs. ${due.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>`
                : `<span class="badge bg-success-subtle text-success-emphasis fw-bold">Due: Rs. 0.00</span>`;
            
            let subText = [];
            if (s.phone) subText.push(`<i class="bi bi-telephone me-1"></i>${escapeHtml(s.phone)}`);

            html += `
                <div class="search-dropdown-item ${isSelected ? 'selected' : ''}" data-id="${s.id}" data-idx="${idx}" onclick="selectPaymentSupplier('${s.id}')">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="item-title">${escapeHtml(s.name)}</span>
                        ${dueBadge}
                    </div>
                    ${subText.length > 0 ? `<div class="item-sub">${subText.join(' &bull; ')}</div>` : ''}
                </div>
            `;
        });
        dropdown.innerHTML = html;
    }
    dropdown.classList.remove('d-none');
}

function selectPaymentSupplier(id) {
    const select = document.getElementById('payment_supplier_id');
    const input = document.getElementById('payment_supplier_search_input');
    const clearBtn = document.getElementById('clearPaymentSupplierBtn');
    const suppliers = getPaymentSuppliersList();
    const s = suppliers.find(item => String(item.id) === String(id));
    if (!s) return;

    if (select) {
        select.value = s.id;
        select.dispatchEvent(new Event('change'));
    }
    if (input) {
        input.value = s.name;
        input.setCustomValidity('');
        input.classList.add('border-end-0');
    }
    if (clearBtn) {
        clearBtn.style.display = 'block';
    }

    closePaymentSupplierDropdown();
}

function clearPaymentSupplierSelection(refocus = true) {
    const select = document.getElementById('payment_supplier_id');
    const input = document.getElementById('payment_supplier_search_input');
    const clearBtn = document.getElementById('clearPaymentSupplierBtn');

    if (select) {
        select.value = '';
        select.dispatchEvent(new Event('change'));
    }
    if (input) {
        input.value = '';
        input.classList.remove('border-end-0');
    }
    if (clearBtn) {
        clearBtn.style.display = 'none';
    }

    const dueNotice = document.getElementById('paymentDueNotice');
    if (dueNotice) dueNotice.classList.add('d-none');

    closePaymentSupplierDropdown();

    if (refocus && input) {
        input.focus();
        openPaymentSupplierDropdown();
    }
}

function onPaymentSupplierSearchKeydown(e) {
    const dropdown = document.getElementById('paymentSupplierDropdown');
    if (!dropdown || dropdown.classList.contains('d-none')) {
        if (e.key === 'ArrowDown' || e.key === 'Enter') {
            openPaymentSupplierDropdown();
            e.preventDefault();
        }
        return;
    }

    const items = dropdown.querySelectorAll('.search-dropdown-item');
    if (items.length === 0) return;

    let activeIdx = -1;
    items.forEach((item, idx) => {
        if (item.classList.contains('active')) activeIdx = idx;
    });

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (activeIdx < items.length - 1) activeIdx++;
        else activeIdx = 0;
        updateActivePaymentDropdownItem(items, activeIdx);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (activeIdx > 0) activeIdx--;
        else activeIdx = items.length - 1;
        updateActivePaymentDropdownItem(items, activeIdx);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (activeIdx >= 0 && activeIdx < items.length) {
            items[activeIdx].click();
        } else if (items.length === 1) {
            items[0].click();
        }
    } else if (e.key === 'Escape') {
        closePaymentSupplierDropdown();
    }
}

function updateActivePaymentDropdownItem(items, activeIdx) {
    items.forEach((item, idx) => {
        if (idx === activeIdx) {
            item.classList.add('active');
            item.scrollIntoView({ block: 'nearest' });
        } else {
            item.classList.remove('active');
        }
    });
}

// Payment supplier dropdown change listener
document.addEventListener('DOMContentLoaded', function() {
    const paymentSupplierSelect = document.getElementById('payment_supplier_id');
    if (paymentSupplierSelect) {
        paymentSupplierSelect.addEventListener('change', function() {
            const opt = this.options[this.selectedIndex];
            const due = opt ? parseFloat(opt.getAttribute('data-due') || 0) : 0;
            const dueNotice = document.getElementById('paymentDueNotice');
            const dueDisplay = document.getElementById('paymentDueAmount');
            const amtInput = document.getElementById('payment_amount_input');

            if (opt && opt.value) {
                dueDisplay.textContent = 'Rs. ' + due.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                dueNotice.classList.remove('d-none');
                if (due > 0 && (!amtInput.value || parseFloat(amtInput.value) === 0)) {
                    amtInput.value = due.toFixed(2);
                }
            } else {
                dueNotice.classList.add('d-none');
            }
        });
    }

    // Global click outside listener to close payment supplier dropdown
    document.addEventListener('click', function(e) {
        const wrapper = document.getElementById('paymentSupplierSearchWrapper');
        if (wrapper && !wrapper.contains(e.target)) {
            closePaymentSupplierDropdown();
            const select = document.getElementById('payment_supplier_id');
            const input = document.getElementById('payment_supplier_search_input');
            if (select && input) {
                if (select.value) {
                    const suppliers = getPaymentSuppliersList();
                    const s = suppliers.find(item => String(item.id) === String(select.value));
                    if (s) input.value = s.name;
                } else {
                    input.value = '';
                    const clearBtn = document.getElementById('clearPaymentSupplierBtn');
                    if (clearBtn) clearBtn.style.display = 'none';
                    input.classList.remove('border-end-0');
                }
            }
        }
    });

    // Client-side validation for Add Payment form
    const addPaymentForm = document.querySelector('#addPaymentModal form');
    if (addPaymentForm) {
        addPaymentForm.addEventListener('submit', function(e) {
            const select = document.getElementById('payment_supplier_id');
            const input = document.getElementById('payment_supplier_search_input');
            if (!select || !select.value) {
                e.preventDefault();
                if (input) {
                    input.focus();
                    input.setCustomValidity('Please select a wholesale supplier from the list.');
                    input.reportValidity();
                }
                return false;
            }
        });
    }

    // Reset Add Payment Modal state when closed
    const addPaymentModalEl = document.getElementById('addPaymentModal');
    if (addPaymentModalEl) {
        addPaymentModalEl.addEventListener('hidden.bs.modal', function() {
            const form = this.querySelector('form');
            if (form) form.reset();
            clearPaymentSupplierSelection(false);
            const dueNotice = document.getElementById('paymentDueNotice');
            if (dueNotice) dueNotice.classList.add('d-none');
        });
    }

    // Initialize Add Purchase Modal with at least one row when opened
    if (addPurchaseModalEl) {
        addPurchaseModalEl.addEventListener('show.bs.modal', function() {
            const container = document.getElementById('purchaseItemsContainer');
            if (container && container.children.length === 0) {
                addPurchaseRow();
            }
        });
    }
});
</script>

</body>
</html>

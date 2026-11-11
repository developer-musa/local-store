<?php
/**
 * Return Products to Wholesale / Supplier Return
 * Abbas Wholesale / Irshad Super Store
 * Allows returning previously purchased products back to a wholesaler/supplier.
 * Deducts stock from inventory and decreases the supplier payable balance.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$error_msg   = "";
$success_msg = "";

// 1. Preselected Supplier from Query Parameter
$selected_supplier_id = isset($_GET['supplier_id']) && is_numeric($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;

// 2. Fetch All Active Wholesale Suppliers for Selection
$stmt_suppliers = $pdo->query("SELECT s.id, s.name, s.phone, s.address,
    COALESCE(p.total_purchases, 0.00) AS total_purchases,
    COALESCE(ret.total_returns, 0.00) AS total_returns,
    COALESCE(pm.total_paid, 0.00) AS total_paid,
    GREATEST(0.00, (COALESCE(p.total_purchases, 0.00) - COALESCE(ret.total_returns, 0.00)) - COALESCE(pm.total_paid, 0.00)) AS current_due
    FROM supplier_accounts s
    LEFT JOIN (
        SELECT supplier_id, SUM(total_amount) AS total_purchases
        FROM supplier_purchases
        GROUP BY supplier_id
    ) p ON s.id = p.supplier_id
    LEFT JOIN (
        SELECT supplier_id, SUM(total_amount) AS total_returns
        FROM supplier_returns
        GROUP BY supplier_id
    ) ret ON s.id = ret.supplier_id
    LEFT JOIN (
        SELECT supplier_id, SUM(amount) AS total_paid
        FROM supplier_payments
        GROUP BY supplier_id
    ) pm ON s.id = pm.supplier_id
    WHERE s.status = 'active'
    ORDER BY s.name ASC");
$suppliers = $stmt_suppliers->fetchAll();

// Find currently active supplier if selected
$current_supplier = null;
if ($selected_supplier_id > 0) {
    foreach ($suppliers as $s) {
        if ((int)$s['id'] === $selected_supplier_id) {
            $current_supplier = $s;
            break;
        }
    }
}

// 3. If supplier selected, fetch all products previously purchased from this supplier with available quantity > 0
$purchased_items = [];
if ($current_supplier) {
    $stmt_purch = $pdo->prepare("SELECT 
            spi.id AS purchase_item_id,
            spi.purchase_id,
            sp.invoice_no,
            sp.purchase_date,
            spi.product_id,
            spi.product_name,
            spi.quantity AS purchased_qty,
            COALESCE(spi.returned_quantity, 0) AS returned_qty,
            (spi.quantity - COALESCE(spi.returned_quantity, 0)) AS available_qty,
            spi.buying_price,
            COALESCE(pr.quantity, 0) AS current_stock
        FROM supplier_purchase_items spi
        JOIN supplier_purchases sp ON spi.purchase_id = sp.id
        LEFT JOIN products pr ON spi.product_id = pr.id
        WHERE spi.supplier_id = :sid
          AND (spi.quantity - COALESCE(spi.returned_quantity, 0)) > 0
        ORDER BY sp.purchase_date DESC, spi.id DESC");
    $stmt_purch->execute([':sid' => $current_supplier['id']]);
    $purchased_items = $stmt_purch->fetchAll();
}

// 4. Handle Form POST Submission (Database Transaction - Requirement 14)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $return_date = trim($_POST['return_date'] ?? date('Y-m-d'));
    $return_no   = trim($_POST['return_no'] ?? '');
    $notes       = trim($_POST['notes'] ?? '');

    $item_ids    = $_POST['purchase_item_id'] ?? [];
    $quantities  = $_POST['return_quantity'] ?? [];

    // Validation 1: Supplier
    $target_supplier = null;
    foreach ($suppliers as $s) {
        if ((int)$s['id'] === $supplier_id) {
            $target_supplier = $s;
            break;
        }
    }

    if (!$target_supplier) {
        $error_msg = "Please select a valid Wholesale Supplier.";
    } elseif (empty($return_date)) {
        $error_msg = "Please provide a valid Return Date.";
    } elseif (!is_array($item_ids) || count($item_ids) === 0) {
        $error_msg = "Please add at least one product to return.";
    } else {
        // Validate rows and deduplicate identical purchase_item selections
        $merged_items = [];
        $validation_error = "";

        for ($i = 0; $i < count($item_ids); $i++) {
            $item_id = (int)($item_ids[$i] ?? 0);
            $qty     = (int)($quantities[$i] ?? 0);

            if ($item_id <= 0) {
                continue; // Skip empty row
            }

            if ($qty <= 0) {
                $validation_error = "Return quantity must be at least 1 unit.";
                break;
            }

            if (isset($merged_items[$item_id])) {
                $merged_items[$item_id] += $qty;
            } else {
                $merged_items[$item_id] = $qty;
            }
        }

        if ($validation_error !== '') {
            $error_msg = $validation_error;
        } elseif (empty($merged_items)) {
            $error_msg = "Please select at least one valid product to return.";
        } else {
            // Begin Transaction
            try {
                $pdo->beginTransaction();

                // Generate unique return reference number if not specified
                if (empty($return_no)) {
                    $return_no = 'RET-' . date('ymd') . '-' . strtoupper(substr(uniqid(), -4));
                }

                $validated_return_items = [];
                $server_total_amount    = 0.00;
                $first_purchase_id      = null;

                // Validate each item against database with FOR UPDATE locks
                foreach ($merged_items as $purchase_item_id => $ret_qty) {
                    $stmt_check = $pdo->prepare("SELECT 
                            spi.id AS purchase_item_id,
                            spi.purchase_id,
                            spi.supplier_id,
                            spi.product_id,
                            spi.product_name,
                            spi.quantity,
                            COALESCE(spi.returned_quantity, 0) AS returned_quantity,
                            spi.buying_price
                        FROM supplier_purchase_items spi 
                        WHERE spi.id = :item_id AND spi.supplier_id = :sid 
                        FOR UPDATE");
                    $stmt_check->execute([
                        ':item_id' => $purchase_item_id,
                        ':sid'     => $supplier_id
                    ]);
                    $pi_record = $stmt_check->fetch();

                    if (!$pi_record) {
                        throw new Exception("Original purchase item #{$purchase_item_id} was not found for this supplier.");
                    }

                    $avail_ret = (int)$pi_record['quantity'] - (int)$pi_record['returned_quantity'];
                    if ($avail_ret <= 0) {
                        throw new Exception("Product '{$pi_record['product_name']}' has already been fully returned for this purchase order.");
                    }

                    if ($ret_qty > $avail_ret) {
                        throw new Exception("Return quantity ({$ret_qty}) exceeds the available return quantity ({$avail_ret}) for product '{$pi_record['product_name']}'.");
                    }

                    // Check physical inventory stock (Requirement 8: Stock cannot become negative)
                    $product_id = (int)$pi_record['product_id'];
                    if ($product_id > 0) {
                        $stmt_pcheck = $pdo->prepare("SELECT id, name, quantity FROM products WHERE id = :pid FOR UPDATE");
                        $stmt_pcheck->execute([':pid' => $product_id]);
                        $prod_row = $stmt_pcheck->fetch();

                        if (!$prod_row) {
                            throw new Exception("Product #{$product_id} ('{$pi_record['product_name']}') does not exist in product catalog.");
                        }

                        if ((int)$prod_row['quantity'] < $ret_qty) {
                            throw new Exception("Cannot return {$ret_qty} unit(s) of '{$prod_row['name']}'. Current inventory stock is only {$prod_row['quantity']} unit(s). Stock cannot become negative.");
                        }
                    }

                    $buying_price = (float)$pi_record['buying_price'];
                    $item_total   = round($ret_qty * $buying_price, 2);
                    $server_total_amount += $item_total;

                    if ($first_purchase_id === null) {
                        $first_purchase_id = (int)$pi_record['purchase_id'];
                    }

                    $validated_return_items[] = [
                        'purchase_id'      => (int)$pi_record['purchase_id'],
                        'purchase_item_id' => $purchase_item_id,
                        'product_id'       => $product_id,
                        'product_name'     => $pi_record['product_name'],
                        'quantity'         => $ret_qty,
                        'buying_price'     => $buying_price,
                        'total_price'      => $item_total
                    ];
                }

                // 1. Insert into supplier_returns table
                $return_time = date('H:i:s');
                $stmt_sr = $pdo->prepare("INSERT INTO supplier_returns 
                    (return_no, supplier_id, purchase_id, return_date, return_time, total_amount, notes) 
                    VALUES (:rno, :sid, :pid, :rdate, :rtime, :tot, :notes)");
                $stmt_sr->execute([
                    ':rno'   => $return_no,
                    ':sid'   => $supplier_id,
                    ':pid'   => $first_purchase_id,
                    ':rdate' => $return_date,
                    ':rtime' => $return_time,
                    ':tot'   => $server_total_amount,
                    ':notes' => $notes ?: null
                ]);
                $return_id = (int)$pdo->lastInsertId();

                // 2. Insert items and update returned_quantity and inventory stock
                $stmt_sri = $pdo->prepare("INSERT INTO supplier_return_items 
                    (return_id, supplier_id, purchase_id, purchase_item_id, product_id, product_name, quantity, buying_price, total_price) 
                    VALUES (:rid, :sid, :pid, :pi_id, :prid, :pname, :qty, :bprice, :tprice)");

                $stmt_update_pi = $pdo->prepare("UPDATE supplier_purchase_items 
                    SET returned_quantity = returned_quantity + :qty 
                    WHERE id = :item_id");

                $stmt_reduce_stock = $pdo->prepare("UPDATE products 
                    SET quantity = GREATEST(0, quantity - :qty) 
                    WHERE id = :pid");

                foreach ($validated_return_items as $vi) {
                    // Record return item
                    $stmt_sri->execute([
                        ':rid'    => $return_id,
                        ':sid'    => $supplier_id,
                        ':pid'    => $vi['purchase_id'],
                        ':pi_id'  => $vi['purchase_item_id'],
                        ':prid'   => $vi['product_id'],
                        ':pname'  => $vi['product_name'],
                        ':qty'    => $vi['quantity'],
                        ':bprice' => $vi['buying_price'],
                        ':tprice' => $vi['total_price']
                    ]);

                    // Update returned quantity on original purchase item
                    $stmt_update_pi->execute([
                        ':qty'     => $vi['quantity'],
                        ':item_id' => $vi['purchase_item_id']
                    ]);

                    // Decrease physical inventory stock (Requirement 8)
                    if ($vi['product_id'] > 0) {
                        $stmt_reduce_stock->execute([
                            ':qty' => $vi['quantity'],
                            ':pid' => $vi['product_id']
                        ]);
                    }
                }

                // Commit Transaction
                $pdo->commit();

                $fmt_ret_total = number_format($server_total_amount, 2);
                header("Location: print_supplier_return.php?id={$return_id}&msg=" . urlencode("Supplier Return of Rs. {$fmt_ret_total} processed successfully! Stock decreased and wholesale balance adjusted."));
                exit;

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = "Return Transaction Failed: " . $e->getMessage();
            }
        }
    }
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
    <title>Return Products to Wholesale - <?= htmlspecialchars($brand_title) ?></title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .return-hero {
            background: linear-gradient(135deg, #1e1b4b 0%, #312e81 50%, #4338ca 100%);
            color: #ffffff;
            border-radius: 18px;
            padding: 2rem 2.25rem;
            margin-bottom: 2rem;
            box-shadow: 0 10px 25px -5px rgba(30, 27, 75, 0.35);
            position: relative;
            overflow: hidden;
        }
        .return-hero::after {
            content: "";
            position: absolute;
            top: -50%;
            right: -10%;
            width: 320px;
            height: 320px;
            background: radial-gradient(circle, rgba(239, 68, 68, 0.25) 0%, rgba(239, 68, 68, 0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }
        .form-card {
            background: #ffffff;
            border-radius: 16px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.04);
            padding: 1.75rem;
            margin-bottom: 1.5rem;
        }
        .table-return-items th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            padding: 12px 14px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }
        .table-return-items td {
            padding: 14px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }
        .summary-stat-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            margin-bottom: 1rem;
        }
        .return-qty-input {
            max-width: 110px;
            font-weight: 700;
            text-align: center;
        }
        .search-product-box {
            position: relative;
        }
        /* Searchable Select & Dropdown Styling */
        .searchable-select-container {
            position: relative;
        }
        .search-dropdown-menu {
            border-color: #cbd5e1;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            background-color: #ffffff;
            border-radius: 10px;
            max-height: 260px;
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
        .return-row.dropdown-active {
            position: relative;
            z-index: 60;
        }
        @media (min-width: 992px) {
            .table-responsive {
                overflow: visible !important;
            }
        }
        @media (max-width: 991.98px) {
            .table-responsive {
                min-height: 320px;
            }
        }
    </style>
</head>
<body>

<?php require_once __DIR__ . '/navbar.php'; ?>

<main class="main-content py-4">
    <div class="container-fluid" style="max-width: 1300px;">

        <!-- Back Link & Alerts -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <?php if ($current_supplier): ?>
                <a href="supplier_khata.php?id=<?= $current_supplier['id'] ?>" class="text-decoration-none fw-semibold text-muted d-inline-flex align-items-center gap-1 small">
                    <i class="bi bi-arrow-left"></i> Back to <?= htmlspecialchars($current_supplier['name']) ?>'s Khata
                </a>
            <?php else: ?>
                <a href="wholesale_khata.php" class="text-decoration-none fw-semibold text-muted d-inline-flex align-items-center gap-1 small">
                    <i class="bi bi-arrow-left"></i> Back to Wholesale Khata
                </a>
            <?php endif; ?>
        </div>

        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm rounded-3 mb-4" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-5 text-danger"></i>
                <div class="fw-medium"><?= htmlspecialchars($error_msg) ?></div>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Hero Header -->
        <div class="return-hero">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                <div>
                    <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill bg-white bg-opacity-10 text-danger mb-2" style="font-size: 0.8rem; font-weight: 700; text-transform: uppercase;">
                        <i class="bi bi-arrow-return-left"></i> Supplier Return Management
                    </div>
                    <h2 class="fw-bold mb-1 text-white">Return Products to Wholesale</h2>
                    <p class="text-white-50 mb-0" style="font-size: 0.95rem;">
                        Return previously purchased goods back to the supplier, automatically decrease inventory stock, and adjust supplier payable dues.
                    </p>
                </div>
                <?php if ($current_supplier): ?>
                    <div class="bg-white bg-opacity-10 p-3 rounded-4 border border-white border-opacity-20 text-end">
                        <div class="small text-white-50 text-uppercase fw-semibold">Wholesaler Current Due</div>
                        <div class="fs-4 fw-bold text-warning">
                            Rs. <?= number_format((float)$current_supplier['current_due'], 2) ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Supplier Selection / Header Info -->
        <div class="form-card">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold text-dark mb-0 d-flex align-items-center gap-2">
                    <i class="bi bi-building text-primary"></i> 1. Wholesale Supplier Details
                </h5>
                <?php if ($current_supplier): ?>
                    <a href="supplier_return.php" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-arrow-repeat me-1"></i> Change Wholesaler
                    </a>
                <?php endif; ?>
            </div>

            <?php if (!$current_supplier): ?>
                <!-- Searchable Wholesale Supplier Field -->
                <div class="alert alert-info d-flex align-items-center gap-2 mb-3">
                    <i class="bi bi-info-circle-fill fs-5"></i>
                    <div>Please search and select a wholesaler to load previously purchased products available for return.</div>
                </div>
                <div class="row g-3">
                    <div class="col-12 col-md-8">
                        <label class="form-label fw-bold small text-muted text-uppercase" for="supplierSearchInput">Wholesale Supplier <span class="text-danger">*</span></label>
                        <div class="searchable-select-container position-relative" id="supplierSearchWrapper">
                            <div class="input-group input-group-lg">
                                <span class="input-group-text bg-white text-muted border-end-0"><i class="bi bi-search"></i></span>
                                <input type="text" 
                                    id="supplierSearchInput" 
                                    class="form-control form-control-lg border-start-0 border-end-0" 
                                    placeholder="Search Wholesale Supplier..." 
                                    autocomplete="off"
                                    onfocus="openSupplierDropdown()"
                                    oninput="onSupplierSearchInput()"
                                    onkeydown="onSupplierSearchKeydown(event)">
                                <button type="button" class="btn btn-outline-secondary border-start-0 bg-white" id="clearSupplierBtn" onclick="clearSupplierSelection()" title="Clear supplier" style="display: none;">
                                    <i class="bi bi-x-lg text-muted"></i>
                                </button>
                            </div>

                            <!-- Live Search Dropdown Menu -->
                            <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none" id="supplierSearchDropdown" onmousedown="event.preventDefault()">
                            </div>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <!-- Selected Supplier Info Header (Requirement 2) -->
                <div class="row g-3">
                    <div class="col-12 col-md-4">
                        <div class="text-muted small fw-semibold text-uppercase">Supplier Name</div>
                        <div class="fs-5 fw-bold text-dark"><?= htmlspecialchars($current_supplier['name']) ?></div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="text-muted small fw-semibold text-uppercase">Phone Number</div>
                        <div class="fw-bold text-dark">
                            <i class="bi bi-telephone text-primary me-1"></i>
                            <?= !empty($current_supplier['phone']) ? htmlspecialchars($current_supplier['phone']) : '<span class="text-muted fst-italic">No phone</span>' ?>
                        </div>
                    </div>
                    <div class="col-12 col-md-4">
                        <div class="text-muted small fw-semibold text-uppercase">Address</div>
                        <div class="text-dark small">
                            <i class="bi bi-geo-alt text-danger me-1"></i>
                            <?= !empty($current_supplier['address']) ? htmlspecialchars($current_supplier['address']) : '<span class="text-muted fst-italic">No address</span>' ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($current_supplier): ?>
            <!-- Return Transaction Form -->
            <form method="POST" action="supplier_return.php?supplier_id=<?= $current_supplier['id'] ?>" id="supplierReturnForm">
                <input type="hidden" name="supplier_id" value="<?= $current_supplier['id'] ?>">

                <!-- Return Metadata (Date, Ref #, Notes) -->
                <div class="form-card">
                    <h5 class="fw-bold text-dark mb-3 d-flex align-items-center gap-2">
                        <i class="bi bi-calendar-event text-primary"></i> 2. Return Transaction Details
                    </h5>
                    <div class="row g-3">
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-bold small text-muted text-uppercase" for="return_date">
                                Return Date <span class="text-danger">*</span>
                            </label>
                            <input type="date" class="form-control" id="return_date" name="return_date" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-bold small text-muted text-uppercase" for="return_no">
                                Return Reference # (Auto-Generated)
                            </label>
                            <input type="text" class="form-control font-monospace" id="return_no" name="return_no" placeholder="e.g. RET-<?= date('ymd') ?>-XXXX" value="RET-<?= date('ymd') ?>-<?= strtoupper(substr(uniqid(), -4)) ?>">
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-bold small text-muted text-uppercase" for="notes">
                                Reason / Reference Notes
                            </label>
                            <input type="text" class="form-control" id="notes" name="notes" placeholder="e.g. Damaged goods, expired stock, wrong order...">
                        </div>
                    </div>
                </div>

                <!-- Products Selection & Return Table (Requirements 3, 4, 5, 6) -->
                <div class="form-card">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div>
                            <h5 class="fw-bold text-dark mb-1 d-flex align-items-center gap-2">
                                <i class="bi bi-box-arrow-left text-danger"></i> 3. Select Products to Return
                            </h5>
                            <p class="text-muted small mb-0">
                                Only products actually purchased from <strong><?= htmlspecialchars($current_supplier['name']) ?></strong> with available return quantities are listed below.
                            </p>
                        </div>
                        <button type="button" class="btn btn-outline-danger btn-sm fw-bold d-inline-flex align-items-center gap-1 rounded-3" id="btnAddRow">
                            <i class="bi bi-plus-circle-fill"></i> + Add Another Product
                        </button>
                    </div>

                    <?php if (empty($purchased_items)): ?>
                        <div class="alert alert-warning py-4 text-center">
                            <i class="bi bi-exclamation-triangle-fill fs-3 text-warning mb-2 d-block"></i>
                            <h6 class="fw-bold">No Purchased Products Available for Return</h6>
                            <p class="small text-muted mb-3">There are no purchase records for this supplier with remaining returnable quantities.</p>
                            <a href="add_supplier_purchase.php?supplier_id=<?= $current_supplier['id'] ?>" class="btn btn-primary btn-sm">
                                <i class="bi bi-cart-plus me-1"></i> Add Credit Purchase First
                            </a>
                        </div>
                    <?php else: ?>
                        <!-- Product Selection Dropdown Template Data -->
                        <div class="table-responsive">
                            <table class="table table-return-items mb-0" id="returnItemsTable">
                                <thead>
                                    <tr>
                                        <th style="min-width: 320px;">Select Product (From Purchase Invoice)</th>
                                        <th class="text-center" style="width: 100px;">Purchased</th>
                                        <th class="text-center" style="width: 110px;">Already Returned</th>
                                        <th class="text-center" style="width: 120px;">Available Return</th>
                                        <th class="text-end" style="width: 130px;">Buying Price</th>
                                        <th class="text-center" style="width: 130px;">Return Qty</th>
                                        <th class="text-end" style="width: 140px;">Return Amount</th>
                                        <th class="text-center" style="width: 80px;">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="returnTableBody">
                                    <!-- Dynamic Rows Injected by JS -->
                                </tbody>
                            </table>
                        </div>

                        <!-- Live Summary Card (Requirement 6, 7) -->
                        <div class="row mt-4 pt-3 border-top g-3 align-items-center">
                            <div class="col-12 col-md-6">
                                <button type="button" class="btn btn-outline-primary btn-sm fw-bold rounded-3" id="btnAddRowBottom">
                                    <i class="bi bi-plus-lg me-1"></i> + Add Another Product
                                </button>
                            </div>
                            <div class="col-12 col-md-6">
                                <div class="bg-light p-3 rounded-3 border">
                                    <div class="d-flex justify-content-between mb-2">
                                        <span class="text-muted small">Total Products to Return:</span>
                                        <strong id="statTotalItems" class="text-dark">0 line item(s)</strong>
                                    </div>
                                    <div class="d-flex justify-content-between mb-2">
                                        <span class="text-muted small">Total Return Units:</span>
                                        <strong id="statTotalUnits" class="text-dark">0 unit(s)</strong>
                                    </div>
                                    <div class="d-flex justify-content-between mb-2 fs-5 border-top pt-2">
                                        <span class="fw-bold text-dark">Total Return Amount:</span>
                                        <strong id="statTotalAmount" class="text-danger">Rs. 0.00</strong>
                                    </div>
                                    <div class="d-flex justify-content-between small text-muted border-top pt-2">
                                        <span>Current Supplier Due:</span>
                                        <span>Rs. <?= number_format((float)$current_supplier['current_due'], 2) ?></span>
                                    </div>
                                    <div class="d-flex justify-content-between small text-muted mt-1">
                                        <span>Estimated Due After Return:</span>
                                        <strong id="statEstDue" class="text-success">Rs. <?= number_format((float)$current_supplier['current_due'], 2) ?></strong>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Submit Buttons -->
                        <div class="d-flex justify-content-end gap-2 mt-4">
                            <a href="supplier_khata.php?id=<?= $current_supplier['id'] ?>" class="btn btn-outline-secondary px-4 py-2 fw-semibold">
                                Cancel
                            </a>
                            <button type="submit" class="btn btn-danger px-4 py-2 fw-bold d-inline-flex align-items-center gap-2 shadow-sm" style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); border: none;">
                                <i class="bi bi-check2-circle fs-5"></i> Confirm & Process Return
                            </button>
                        </div>
                    <?php endif; ?>
                </div>
            </form>
        <?php endif; ?>

    </div>
</main>

<!-- Data for Client-Side Searchable Selects -->
<script>
const SUPPLIERS_DATA = <?= json_encode(array_map(function($s) {
    return [
        'id'          => (int)$s['id'],
        'name'        => $s['name'],
        'phone'       => $s['phone'] ?? '',
        'address'     => $s['address'] ?? '',
        'current_due' => (float)$s['current_due']
    ];
}, $suppliers), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

const PURCHASED_ITEMS = <?= json_encode($purchased_items, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const CURRENT_SUPPLIER_DUE = <?= (float)($current_supplier['current_due'] ?? 0.00) ?>;

let rowCount = 0;

function escapeHtml(text) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function updateActiveDropdownItem(items, activeIdx) {
    items.forEach((item, idx) => {
        if (idx === activeIdx) {
            item.classList.add('active');
            item.scrollIntoView({ block: 'nearest' });
        } else {
            item.classList.remove('active');
        }
    });
}

/* ==========================================================================
   1. WHOLESALE SUPPLIER SEARCHABLE FIELD
   ========================================================================== */
function openSupplierDropdown() {
    renderSupplierDropdown();
}

function closeSupplierDropdown() {
    const dd = document.getElementById('supplierSearchDropdown');
    if (dd) dd.classList.add('d-none');
}

function onSupplierSearchInput() {
    const input = document.getElementById('supplierSearchInput');
    const clearBtn = document.getElementById('clearSupplierBtn');
    if (input && clearBtn) {
        clearBtn.style.display = input.value ? 'block' : 'none';
    }
    renderSupplierDropdown();
}

function renderSupplierDropdown() {
    const input = document.getElementById('supplierSearchInput');
    const dropdown = document.getElementById('supplierSearchDropdown');
    if (!input || !dropdown) return;

    const query = input.value.trim().toLowerCase();

    let matches = SUPPLIERS_DATA.filter(s => {
        if (!query) return true;
        const nameMatch = s.name && s.name.toLowerCase().includes(query);
        const phoneMatch = s.phone && s.phone.toLowerCase().includes(query);
        const addrMatch = s.address && s.address.toLowerCase().includes(query);
        return nameMatch || phoneMatch || addrMatch;
    });

    if (matches.length === 0) {
        dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-search me-1"></i> No suppliers found matching "${escapeHtml(query)}"</div>`;
    } else {
        let html = '';
        matches.forEach((s, idx) => {
            const due = parseFloat(s.current_due || 0);
            const dueBadge = due > 0 
                ? `<span class="badge bg-warning-subtle text-warning-emphasis fw-bold">Due: Rs. ${due.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>`
                : `<span class="badge bg-success-subtle text-success-emphasis fw-bold">Due: Rs. 0.00</span>`;
            
            let subText = [];
            if (s.phone) subText.push(`<i class="bi bi-telephone me-1"></i>${escapeHtml(s.phone)}`);
            if (s.address) subText.push(`<i class="bi bi-geo-alt me-1"></i>${escapeHtml(s.address)}`);

            html += `
                <div class="search-dropdown-item" data-id="${s.id}" data-idx="${idx}" onclick="selectSupplier(${s.id})">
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

function selectSupplier(id) {
    window.location.href = 'supplier_return.php?supplier_id=' + encodeURIComponent(id);
}

function clearSupplierSelection() {
    const input = document.getElementById('supplierSearchInput');
    const clearBtn = document.getElementById('clearSupplierBtn');
    if (input) input.value = '';
    if (clearBtn) clearBtn.style.display = 'none';
    if (input) {
        input.focus();
        openSupplierDropdown();
    }
}

function onSupplierSearchKeydown(e) {
    const dropdown = document.getElementById('supplierSearchDropdown');
    if (!dropdown || dropdown.classList.contains('d-none')) {
        if (e.key === 'ArrowDown' || e.key === 'Enter') {
            openSupplierDropdown();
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
        updateActiveDropdownItem(items, activeIdx);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (activeIdx > 0) activeIdx--;
        else activeIdx = items.length - 1;
        updateActiveDropdownItem(items, activeIdx);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (activeIdx >= 0 && activeIdx < items.length) {
            items[activeIdx].click();
        } else if (items.length === 1) {
            items[0].click();
        }
    } else if (e.key === 'Escape') {
        closeSupplierDropdown();
    }
}

/* ==========================================================================
   2. PRODUCT SEARCHABLE FIELD & ROW MANAGEMENT
   ========================================================================== */
function addReturnRow(initialItemId = '') {
    const tbody = document.getElementById('returnTableBody');
    if (!tbody) return;

    rowCount++;
    const rowId = `row_${rowCount}`;

    const tr = document.createElement('tr');
    tr.id = rowId;
    tr.className = 'return-row';
    tr.innerHTML = `
        <td>
            <div class="searchable-select-container position-relative" id="product_search_wrapper_${rowId}">
                <div class="input-group">
                    <span class="input-group-text bg-white text-muted border-end-0 p-2"><i class="bi bi-search"></i></span>
                    <input type="text" 
                        id="product_search_input_${rowId}" 
                        class="form-control form-control-md border-start-0 border-end-0 product-search-input" 
                        placeholder="Search Product to Return..." 
                        autocomplete="off"
                        onfocus="openProductDropdown('${rowId}')"
                        oninput="onProductSearchInput('${rowId}')"
                        onkeydown="onProductSearchKeydown(event, '${rowId}')">
                    <button type="button" class="btn btn-outline-secondary border-start-0 bg-white p-2" id="product_clear_btn_${rowId}" onclick="clearProductSelection('${rowId}')" title="Clear product" style="display: none;">
                        <i class="bi bi-x-lg text-muted"></i>
                    </button>
                </div>

                <!-- Hidden input for form submission name="purchase_item_id[]" -->
                <input type="hidden" name="purchase_item_id[]" id="purchase_item_id_${rowId}" class="select-product-item" value="">

                <!-- Live Search Dropdown Menu -->
                <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none product-dropdown-menu" id="product_dropdown_${rowId}" onmousedown="event.preventDefault()">
                </div>
            </div>
            <div class="row-product-meta text-muted small mt-1" id="row_product_meta_${rowId}" style="font-size: 0.75rem;"></div>
        </td>
        <td class="text-center font-monospace cell-purchased">—</td>
        <td class="text-center font-monospace cell-returned">—</td>
        <td class="text-center font-monospace cell-available">
            <span class="badge bg-secondary">—</span>
        </td>
        <td class="text-end font-monospace cell-price">—</td>
        <td class="text-center">
            <input type="number" name="return_quantity[]" class="form-control form-control-sm return-qty-input mx-auto" min="1" max="1" value="1" oninput="calculateRowTotal('${rowId}')" disabled required>
            <div class="cell-qty-error text-danger small mt-1" style="display:none; font-size: 0.72rem;"></div>
        </td>
        <td class="text-end fw-bold font-monospace text-danger cell-amount">Rs. 0.00</td>
        <td class="text-center">
            <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeReturnRow('${rowId}')" title="Remove Item">
                <i class="bi bi-trash3"></i>
            </button>
        </td>
    `;

    tbody.appendChild(tr);

    if (initialItemId) {
        selectProduct(rowId, initialItemId);
    }

    calculateGrandTotal();
}

function openProductDropdown(rowId) {
    closeAllProductDropdowns();
    const row = document.getElementById(rowId);
    if (row) row.classList.add('dropdown-active');
    renderProductDropdown(rowId);
}

function closeProductDropdown(rowId) {
    const dropdown = document.getElementById(`product_dropdown_${rowId}`);
    if (dropdown) dropdown.classList.add('d-none');
    const row = document.getElementById(rowId);
    if (row) row.classList.remove('dropdown-active');
}

function closeAllProductDropdowns() {
    document.querySelectorAll('.product-dropdown-menu').forEach(dd => {
        dd.classList.add('d-none');
    });
    document.querySelectorAll('.return-row').forEach(r => {
        r.classList.remove('dropdown-active');
    });
}

function onProductSearchInput(rowId) {
    const input = document.getElementById(`product_search_input_${rowId}`);
    const clearBtn = document.getElementById(`product_clear_btn_${rowId}`);
    if (input && clearBtn) {
        clearBtn.style.display = input.value ? 'block' : 'none';
    }
    renderProductDropdown(rowId);
}

function renderProductDropdown(rowId) {
    const input = document.getElementById(`product_search_input_${rowId}`);
    const dropdown = document.getElementById(`product_dropdown_${rowId}`);
    const hiddenInput = document.getElementById(`purchase_item_id_${rowId}`);
    if (!input || !dropdown || !hiddenInput) return;

    const query = input.value.trim().toLowerCase();
    const currentSelectedId = parseInt(hiddenInput.value, 10) || 0;

    // Get other selected IDs to badge them
    const otherSelectedIds = [];
    document.querySelectorAll('.select-product-item').forEach(s => {
        if (s.id !== `purchase_item_id_${rowId}` && s.value) {
            otherSelectedIds.push(parseInt(s.value, 10));
        }
    });

    let matches = PURCHASED_ITEMS.filter(item => {
        if (!query) return true;
        const nameMatch = item.product_name && item.product_name.toLowerCase().includes(query);
        const invMatch  = item.invoice_no && item.invoice_no.toLowerCase().includes(query);
        return nameMatch || invMatch;
    });

    if (matches.length === 0) {
        dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-search me-1"></i> No purchased products found matching "${escapeHtml(query)}"</div>`;
    } else {
        let html = '';
        matches.forEach((item, idx) => {
            const itemId = parseInt(item.purchase_item_id, 10);
            const isSelected = (itemId === currentSelectedId);
            const isAlreadyAdded = otherSelectedIds.includes(itemId);
            const buyPrice = parseFloat(item.buying_price || 0);
            const invNo = item.invoice_no ? item.invoice_no : 'N/A';
            const invDate = item.purchase_date ? item.purchase_date : '';

            html += `
                <div class="search-dropdown-item ${isSelected ? 'selected' : ''}" 
                     data-id="${itemId}" 
                     data-idx="${idx}" 
                     onclick="selectProduct('${rowId}', ${itemId})">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="item-title">${escapeHtml(item.product_name)}</span>
                        <div>
                            ${isAlreadyAdded ? '<span class="badge bg-secondary-subtle text-secondary me-1">Already Added</span>' : ''}
                            <span class="badge bg-primary-subtle text-primary fw-bold">Buy: Rs. ${buyPrice.toFixed(2)}</span>
                        </div>
                    </div>
                    <div class="item-sub">
                        <span>Invoice: <strong>${escapeHtml(invNo)}</strong></span>
                        ${invDate ? ` &bull; <span>Date: ${escapeHtml(invDate)}</span>` : ''}
                        &bull; <span class="text-success fw-semibold">Avail: <strong>${item.available_qty}</strong></span>
                        &bull; <span>Stock: <strong>${item.current_stock}</strong></span>
                    </div>
                </div>
            `;
        });
        dropdown.innerHTML = html;
    }

    dropdown.classList.remove('d-none');
}

function selectProduct(rowId, itemId) {
    const row = document.getElementById(rowId);
    if (!row) return;

    itemId = parseInt(itemId, 10);
    const itemData = PURCHASED_ITEMS.find(it => parseInt(it.purchase_item_id, 10) === itemId);
    if (!itemData) return;

    // Check duplicate selection across rows
    const allItemInputs = document.querySelectorAll('.select-product-item');
    let duplicateFound = false;
    allItemInputs.forEach(input => {
        if (input.id !== `purchase_item_id_${rowId}` && parseInt(input.value, 10) === itemId) {
            duplicateFound = true;
        }
    });

    if (duplicateFound) {
        alert("Warning: This purchased product item is already selected in another row.\nTo maintain accurate inventory, please adjust the return quantity in the existing row rather than adding duplicate rows.");
        closeProductDropdown(rowId);
        return;
    }

    const hiddenInput = document.getElementById(`purchase_item_id_${rowId}`);
    const searchInput = document.getElementById(`product_search_input_${rowId}`);
    const clearBtn    = document.getElementById(`product_clear_btn_${rowId}`);
    const metaDiv     = document.getElementById(`row_product_meta_${rowId}`);

    const cellPurchased = row.querySelector('.cell-purchased');
    const cellReturned  = row.querySelector('.cell-returned');
    const cellAvailable = row.querySelector('.cell-available');
    const cellPrice     = row.querySelector('.cell-price');
    const qtyInput      = row.querySelector('.return-qty-input');

    hiddenInput.value = itemId;
    searchInput.value = itemData.product_name;
    if (clearBtn) clearBtn.style.display = 'block';

    const availReturn  = parseInt(itemData.available_qty, 10) || 0;
    const currentStock = parseInt(itemData.current_stock, 10) || 0;
    const maxReturn    = Math.max(1, Math.min(availReturn, currentStock));
    const buyingPrice  = parseFloat(itemData.buying_price) || 0;

    cellPurchased.textContent = itemData.purchased_qty;
    cellReturned.textContent  = itemData.returned_qty;
    
    let stockBadge = `<span class="badge bg-primary-subtle text-primary">${availReturn}</span>`;
    if (currentStock < availReturn) {
        stockBadge += ` <span class="badge bg-warning-subtle text-warning-emphasis" title="Store stock is lower than purchased remaining qty">Stock: ${currentStock}</span>`;
    }
    cellAvailable.innerHTML = stockBadge;

    cellPrice.textContent = 'Rs. ' + buyingPrice.toFixed(2);
    cellPrice.dataset.price = buyingPrice;

    qtyInput.disabled = false;
    qtyInput.max = maxReturn;
    qtyInput.min = 1;
    qtyInput.value = 1;
    qtyInput.dataset.maxAllowed = maxReturn;

    const invNo = itemData.invoice_no ? itemData.invoice_no : 'N/A';
    const invDate = itemData.purchase_date ? itemData.purchase_date : '';
    if (metaDiv) {
        metaDiv.innerHTML = `<span class="text-primary fw-semibold">${escapeHtml(itemData.product_name)}</span> &bull; Invoice: <strong>${escapeHtml(invNo)}</strong> &bull; Date: ${escapeHtml(invDate)}`;
    }

    closeProductDropdown(rowId);
    calculateRowTotal(rowId);
}

function clearProductSelection(rowId) {
    const row = document.getElementById(rowId);
    if (!row) return;

    const hiddenInput = document.getElementById(`purchase_item_id_${rowId}`);
    const searchInput = document.getElementById(`product_search_input_${rowId}`);
    const clearBtn    = document.getElementById(`product_clear_btn_${rowId}`);
    const metaDiv     = document.getElementById(`row_product_meta_${rowId}`);

    const cellPurchased = row.querySelector('.cell-purchased');
    const cellReturned  = row.querySelector('.cell-returned');
    const cellAvailable = row.querySelector('.cell-available');
    const cellPrice     = row.querySelector('.cell-price');
    const qtyInput      = row.querySelector('.return-qty-input');

    if (hiddenInput) hiddenInput.value = '';
    if (searchInput) searchInput.value = '';
    if (clearBtn) clearBtn.style.display = 'none';
    if (metaDiv) metaDiv.innerHTML = '';

    cellPurchased.textContent = '—';
    cellReturned.textContent  = '—';
    cellAvailable.innerHTML   = '<span class="badge bg-secondary">—</span>';
    cellPrice.textContent     = '—';
    cellPrice.dataset.price   = 0;
    qtyInput.disabled         = true;
    qtyInput.value            = 1;

    calculateRowTotal(rowId);
    if (searchInput) {
        searchInput.focus();
        openProductDropdown(rowId);
    }
}

function onProductSearchKeydown(e, rowId) {
    const dropdown = document.getElementById(`product_dropdown_${rowId}`);
    if (dropdown.classList.contains('d-none')) {
        if (e.key === 'ArrowDown' || e.key === 'Enter') {
            openProductDropdown(rowId);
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
        updateActiveDropdownItem(items, activeIdx);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (activeIdx > 0) activeIdx--;
        else activeIdx = items.length - 1;
        updateActiveDropdownItem(items, activeIdx);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        if (activeIdx >= 0 && activeIdx < items.length) {
            items[activeIdx].click();
        } else if (items.length === 1) {
            items[0].click();
        }
    } else if (e.key === 'Escape') {
        closeProductDropdown(rowId);
    }
}

function calculateRowTotal(rowId) {
    const row = document.getElementById(rowId);
    if (!row) return;

    const cellPrice   = row.querySelector('.cell-price');
    const qtyInput    = row.querySelector('.return-qty-input');
    const cellAmount  = row.querySelector('.cell-amount');
    const errDiv      = row.querySelector('.cell-qty-error');

    const price = parseFloat(cellPrice.dataset.price) || 0;
    const maxAllowed = parseInt(qtyInput.dataset.maxAllowed) || 1;
    let qty = parseInt(qtyInput.value) || 0;

    if (qty > maxAllowed) {
        errDiv.textContent = `Max allowed is ${maxAllowed}`;
        errDiv.style.display = 'block';
        qty = maxAllowed;
        qtyInput.value = maxAllowed;
    } else if (qty < 1 && !qtyInput.disabled) {
        errDiv.textContent = `Min is 1`;
        errDiv.style.display = 'block';
    } else {
        errDiv.style.display = 'none';
    }

    const rowTotal = Math.max(0, qty * price);
    cellAmount.textContent = 'Rs. ' + rowTotal.toFixed(2);
    cellAmount.dataset.amount = rowTotal;

    calculateGrandTotal();
}

function removeReturnRow(rowId) {
    const tbody = document.getElementById('returnTableBody');
    const rows = tbody.querySelectorAll('.return-row');

    if (rows.length <= 1) {
        clearProductSelection(rowId);
        return;
    }

    const row = document.getElementById(rowId);
    if (row) {
        row.remove();
    }
    calculateGrandTotal();
}

function calculateGrandTotal() {
    let totalItems = 0;
    let totalUnits = 0;
    let totalAmount = 0.00;

    const rows = document.querySelectorAll('.return-row');
    rows.forEach(r => {
        const hidden = r.querySelector('.select-product-item');
        if (hidden && hidden.value) {
            totalItems++;
            const qtyInput = r.querySelector('.return-qty-input');
            const qty = parseInt(qtyInput.value) || 0;
            totalUnits += qty;

            const cellAmount = r.querySelector('.cell-amount');
            const amt = parseFloat(cellAmount.dataset.amount) || 0;
            totalAmount += amt;
        }
    });

    const statTotalItems = document.getElementById('statTotalItems');
    const statTotalUnits = document.getElementById('statTotalUnits');
    const statTotalAmount = document.getElementById('statTotalAmount');
    const statEstDue = document.getElementById('statEstDue');

    if (statTotalItems) statTotalItems.textContent = `${totalItems} line item(s)`;
    if (statTotalUnits) statTotalUnits.textContent = `${totalUnits} unit(s)`;
    if (statTotalAmount) statTotalAmount.textContent = 'Rs. ' + totalAmount.toFixed(2);

    if (statEstDue) {
        const estDue = Math.max(0.00, CURRENT_SUPPLIER_DUE - totalAmount);
        statEstDue.textContent = 'Rs. ' + estDue.toFixed(2);
    }
}

// Global click-outside listener
document.addEventListener('click', function(e) {
    // 1. Supplier dropdown click outside
    const supWrapper = document.getElementById('supplierSearchWrapper');
    if (supWrapper && !supWrapper.contains(e.target)) {
        closeSupplierDropdown();
    }

    // 2. Product dropdown click outside
    document.querySelectorAll('.return-row').forEach(row => {
        const wrapper = row.querySelector('.searchable-select-container');
        if (wrapper && !wrapper.contains(e.target)) {
            closeProductDropdown(row.id);
            const hidden = row.querySelector('.select-product-item');
            const input  = row.querySelector('.product-search-input');
            if (hidden && input) {
                if (hidden.value) {
                    const itemData = PURCHASED_ITEMS.find(it => parseInt(it.purchase_item_id, 10) === parseInt(hidden.value, 10));
                    if (itemData) input.value = itemData.product_name;
                } else {
                    input.value = '';
                }
            }
        }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const btnTop = document.getElementById('btnAddRow');
    const btnBtm = document.getElementById('btnAddRowBottom');

    if (btnTop) btnTop.addEventListener('click', () => addReturnRow());
    if (btnBtm) btnBtm.addEventListener('click', () => addReturnRow());

    // Initialize with first row if products exist
    if (typeof PURCHASED_ITEMS !== 'undefined' && PURCHASED_ITEMS.length > 0) {
        addReturnRow();
    }

    // Form submission validation
    const form = document.getElementById('supplierReturnForm');
    if (form) {
        form.addEventListener('submit', function(e) {
            const rows = document.querySelectorAll('.return-row');
            let validRows = 0;
            rows.forEach(r => {
                const hidden = r.querySelector('.select-product-item');
                const qty    = r.querySelector('.return-qty-input');
                if (hidden && hidden.value && parseInt(qty.value, 10) > 0) {
                    validRows++;
                }
            });

            if (validRows === 0) {
                e.preventDefault();
                alert('Please search and select at least one product with a valid return quantity.');
                return false;
            }

            return confirm('Confirm returning these products to wholesale? Inventory stock and supplier payable balance will be adjusted.');
        });
    }
});
</script>

<!-- Bootstrap Bundle JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

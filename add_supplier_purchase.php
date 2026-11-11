<?php
/**
 * Add Credit Purchase (Bought From Wholesaler)
 * Abbas Wholesale / Irshad Super Store
 * Dedicated page to record products bought from a wholesaler on credit,
 * increment product inventory stock, and track supplier payable ledger.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$error_msg = "";
$success_msg = "";

// 1. Preselected Supplier from Query Parameter
$selected_supplier_id = isset($_GET['supplier_id']) && is_numeric($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;

// 2. Fetch All Active Wholesale Suppliers
$stmt_suppliers = $pdo->query("SELECT s.id, s.name, s.phone, s.address,
    COALESCE(p.total_purchases, 0.00) AS total_purchases,
    COALESCE(pm.total_paid, 0.00) AS total_paid,
    GREATEST(0.00, COALESCE(p.total_purchases, 0.00) - COALESCE(pm.total_paid, 0.00)) AS current_due
    FROM supplier_accounts s
    LEFT JOIN (
        SELECT supplier_id, SUM(total_amount) AS total_purchases
        FROM supplier_purchases
        GROUP BY supplier_id
    ) p ON s.id = p.supplier_id
    LEFT JOIN (
        SELECT supplier_id, SUM(amount) AS total_paid
        FROM supplier_payments
        GROUP BY supplier_id
    ) pm ON s.id = pm.supplier_id
    WHERE s.status = 'active'
    ORDER BY s.name ASC");
$suppliers = $stmt_suppliers->fetchAll();

// 3. Fetch All Existing Products from Database Catalog
$stmt_products = $pdo->query("SELECT id, name, barcode, buying_price, sale_price, quantity FROM products ORDER BY name ASC");
$products = $stmt_products->fetchAll();

// 4. Handle Form POST Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplier_id    = (int)($_POST['supplier_id'] ?? 0);
    $purchase_date  = trim($_POST['purchase_date'] ?? date('Y-m-d'));
    $invoice_no     = trim($_POST['invoice_no'] ?? '');
    $notes          = trim($_POST['notes'] ?? '');
    $paid_now       = isset($_POST['paid_now']) ? (float)$_POST['paid_now'] : 0.00;
    $payment_method = trim($_POST['payment_method'] ?? 'Cash');
    $payment_note   = trim($_POST['payment_note'] ?? '');

    $prod_ids       = $_POST['product_id'] ?? [];
    $quantities     = $_POST['quantity'] ?? [];
    $buying_prices  = $_POST['buying_price'] ?? [];

    // Validation 1: Supplier
    $supplier = null;
    foreach ($suppliers as $s) {
        if ($s['id'] === $supplier_id) {
            $supplier = $s;
            break;
        }
    }

    if (!$supplier) {
        $error_msg = "Please select a valid Wholesale Supplier from the list.";
    } elseif (empty($purchase_date)) {
        $error_msg = "Please enter a valid Purchase Date.";
    } elseif (!is_array($prod_ids) || count($prod_ids) === 0) {
        $error_msg = "Please add at least one product to the credit purchase.";
    } else {
        // Validation 2 & Deduplication: Process items
        // Combine duplicate product selections if any (Requirement 12)
        $merged_items = [];
        $has_invalid_row = false;

        for ($i = 0; $i < count($prod_ids); $i++) {
            $pid = (int)($prod_ids[$i] ?? 0);
            $qty = (int)($quantities[$i] ?? 0);
            $price = isset($buying_prices[$i]) ? (float)$buying_prices[$i] : 0.00;

            if ($pid <= 0) {
                continue; // Skip empty row
            }

            if ($qty <= 0) {
                $error_msg = "Quantity must be at least 1 for all items.";
                $has_invalid_row = true;
                break;
            }

            if ($price < 0) {
                $error_msg = "Buying price cannot be negative.";
                $has_invalid_row = true;
                break;
            }

            // Find product in catalog
            $catalog_item = null;
            foreach ($products as $p) {
                if ($p['id'] === $pid) {
                    $catalog_item = $p;
                    break;
                }
            }

            if (!$catalog_item) {
                $error_msg = "One or more selected products do not exist in the database.";
                $has_invalid_row = true;
                break;
            }

            // If same product was selected in multiple rows, combine into one
            if (isset($merged_items[$pid])) {
                $merged_items[$pid]['quantity'] += $qty;
                // Use latest buying price or calculate line total
                $merged_items[$pid]['buying_price'] = $price;
                $merged_items[$pid]['total_price'] = round($merged_items[$pid]['quantity'] * $price, 2);
            } else {
                $merged_items[$pid] = [
                    'product_id'   => $pid,
                    'product_name' => $catalog_item['name'],
                    'quantity'     => $qty,
                    'buying_price' => $price,
                    'total_price'  => round($qty * $price, 2)
                ];
            }
        }

        if (!$has_invalid_row) {
            if (empty($merged_items)) {
                $error_msg = "Please select at least one valid product.";
            } else {
                // Calculate Server Total
                $server_purchase_total = 0.00;
                foreach ($merged_items as $item) {
                    $server_purchase_total += $item['total_price'];
                }

                if ($paid_now < 0) {
                    $error_msg = "Paid Now amount cannot be negative.";
                } elseif ($paid_now > $server_purchase_total) {
                    $error_msg = "Paid Now amount (Rs. " . number_format($paid_now, 2) . ") cannot exceed the total purchase value (Rs. " . number_format($server_purchase_total, 2) . ").";
                } else {
                    // Auto-generate invoice number if left empty
                    if (empty($invoice_no)) {
                        $invoice_no = 'BILL-' . date('ymd') . '-' . strtoupper(substr(uniqid(), -4));
                    }

                    // Database Transaction
                    try {
                        $pdo->beginTransaction();

                        // 1. Insert into supplier_purchases
                        $stmt_pur = $pdo->prepare("INSERT INTO supplier_purchases 
                            (supplier_id, invoice_no, purchase_date, total_amount, notes) 
                            VALUES (:sid, :inv, :pdate, :tot, :notes)");
                        $stmt_pur->execute([
                            ':sid'   => $supplier_id,
                            ':inv'   => $invoice_no,
                            ':pdate' => $purchase_date,
                            ':tot'   => $server_purchase_total,
                            ':notes' => $notes ?: null
                        ]);
                        $purchase_id = (int)$pdo->lastInsertId();

                        // 2. Insert items and update product inventory quantities
                        $stmt_item = $pdo->prepare("INSERT INTO supplier_purchase_items 
                            (purchase_id, supplier_id, product_id, product_name, quantity, buying_price, total_price) 
                            VALUES (:pur_id, :sid, :pid, :pname, :qty, :bprice, :tprice)");

                        $stmt_update_stock = $pdo->prepare("UPDATE products 
                            SET quantity = quantity + :qty, buying_price = :bprice 
                            WHERE id = :pid");

                        foreach ($merged_items as $item) {
                            $stmt_item->execute([
                                ':pur_id' => $purchase_id,
                                ':sid'    => $supplier_id,
                                ':pid'    => $item['product_id'],
                                ':pname'  => $item['product_name'],
                                ':qty'    => $item['quantity'],
                                ':bprice' => $item['buying_price'],
                                ':tprice' => $item['total_price']
                            ]);

                            $stmt_update_stock->execute([
                                ':qty'    => $item['quantity'],
                                ':bprice' => $item['buying_price'],
                                ':pid'    => $item['product_id']
                            ]);
                        }

                        // 3. If "Paid Now" was provided, save payment record
                        if ($paid_now > 0.0001) {
                            $stmt_pay = $pdo->prepare("INSERT INTO supplier_payments 
                                (supplier_id, amount, payment_date, payment_time, payment_method, reference_note) 
                                VALUES (:sid, :amt, :pdate, :ptime, :pmethod, :pnote)");
                            
                            $default_pay_note = "Immediate payment for Invoice #" . $invoice_no;
                            if (!empty($payment_note)) {
                                $default_pay_note .= " - " . $payment_note;
                            }

                            $stmt_pay->execute([
                                ':sid'     => $supplier_id,
                                ':amt'     => $paid_now,
                                ':pdate'   => $purchase_date,
                                ':ptime'   => date('H:i:s'),
                                ':pmethod' => $payment_method ?: 'Cash',
                                ':pnote'   => $default_pay_note
                            ]);
                        }

                        // Commit Transaction
                        $pdo->commit();

                        $fmt_total = number_format($server_purchase_total, 2);
                        $success_text = "Credit purchase of Rs. {$fmt_total} (Invoice: {$invoice_no}) saved and inventory stock updated successfully!";
                        if ($paid_now > 0) {
                            $fmt_paid = number_format($paid_now, 2);
                            $success_text .= " Paid Now of Rs. {$fmt_paid} recorded.";
                        }

                        // Redirect to Supplier Khata page
                        header("Location: supplier_khata.php?id={$supplier_id}&msg=" . urlencode($success_text));
                        exit;

                    } catch (Exception $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $error_msg = "Database Transaction Error: " . $e->getMessage();
                    }
                }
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
    <title>MUSA KHAN/ 3465340082</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .page-header-card {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #ffffff;
            border-radius: 16px;
            padding: 1.75rem 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.25);
            position: relative;
            overflow: hidden;
        }
        .page-header-card::after {
            content: "";
            position: absolute;
            top: -50%;
            right: -10%;
            width: 320px;
            height: 320px;
            background: radial-gradient(circle, rgba(234, 88, 12, 0.2) 0%, rgba(234, 88, 12, 0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }
        .form-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.03), 0 2px 4px -1px rgba(0,0,0,0.02);
            margin-bottom: 1.75rem;
            overflow: hidden;
        }
        .form-card-header {
            background-color: #f8fafc;
            border-bottom: 1px solid #f1f5f9;
            padding: 1rem 1.5rem;
            font-weight: 700;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .table-purchase-items th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 700;
            font-size: 0.775rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 12px 14px;
            border-bottom: 2px solid #cbd5e1;
            white-space: nowrap;
        }
        .table-purchase-items td {
            padding: 12px 14px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }
        .product-stock-hint {
            font-size: 0.75rem;
            color: #64748b;
            margin-top: 4px;
        }
        .summary-box-grand {
            background: linear-gradient(135deg, #fff7ed 0%, #ffedd5 100%);
            border: 1px solid #fed7aa;
            border-radius: 14px;
            padding: 1.5rem;
        }
        .grand-total-val {
            font-size: 2rem;
            font-weight: 800;
            color: #ea580c;
            line-height: 1.2;
        }
        .btn-add-product-row {
            background-color: #3b82f6;
            color: #ffffff;
            font-weight: 600;
            border-radius: 10px;
            padding: 8px 18px;
            border: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s ease;
        }
        .btn-add-product-row:hover {
            background-color: #2563eb;
            color: #ffffff;
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(37, 99, 235, 0.25);
        }
        .btn-remove-row {
            color: #dc2626;
            background-color: #fef2f2;
            border: 1px solid #fecaca;
            border-radius: 8px;
            padding: 6px 12px;
            font-size: 0.85rem;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            transition: all 0.15s ease;
        }
        .btn-remove-row:hover {
            background-color: #dc2626;
            color: #ffffff;
        }
        .supplier-badge-info {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 10px 14px;
            margin-top: 8px;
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
        .product-data-row.dropdown-active {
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

        <!-- Back Button & Breadcrumbs -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <a href="<?= $selected_supplier_id > 0 ? 'supplier_khata.php?id=' . $selected_supplier_id : 'wholesale_khata.php' ?>" class="text-decoration-none text-muted fw-semibold d-inline-flex align-items-center gap-1 small">
                <i class="bi bi-arrow-left"></i> Return to <?= $selected_supplier_id > 0 ? 'Supplier Khata' : 'Wholesale Khata' ?>
            </a>
            <div class="small text-muted">
                Wholesale Khata &rsaquo; Add Credit Purchase
            </div>
        </div>

        <!-- Alert Error Notifications -->
        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm rounded-3 mb-4" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-5 text-danger"></i>
                <div class="fw-medium"><?= htmlspecialchars($error_msg) ?></div>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Hero Header -->
        <div class="page-header-card">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill bg-white bg-opacity-10 text-warning mb-2" style="font-size: 0.8rem; font-weight: 600; text-transform: uppercase;">
                        <i class="bi bi-truck"></i> Wholesale Supplier Credit Ledger
                    </div>
                    <h2 class="fw-bold mb-1 text-white">Add Credit Purchase</h2>
                    <p class="text-white-50 mb-0" style="font-size: 0.95rem;">
                        Record products bought from wholesalers on credit. Product quantities will automatically increase in stock inventory.
                    </p>
                </div>
                <div>
                    <span class="badge bg-warning text-dark px-3 py-2 rounded-pill fw-bold" style="font-size: 0.85rem;">
                        <i class="bi bi-boxes me-1"></i> Inventory Integrated
                    </span>
                </div>
            </div>
        </div>

        <!-- Purchase Entry Form -->
        <form method="POST" action="add_supplier_purchase.php" id="creditPurchaseForm" onsubmit="return validatePurchaseForm();">
            
            <!-- SECTION 1: SUPPLIER & INVOICE DETAILS -->
            <div class="form-card">
                <div class="form-card-header">
                    <span class="d-flex align-items-center gap-2">
                        <i class="bi bi-building text-primary fs-5"></i> 1. Supplier & Invoice Details
                    </span>
                    <span class="small text-muted fw-normal">* Required fields</span>
                </div>
                <div class="card-body p-4">
                    <div class="row g-3">
                        
                        <!-- Supplier Selection -->
                        <div class="col-12 col-md-5">
                            <label class="form-label fw-bold text-dark">Supplier / Wholesale <span class="text-danger">*</span></label>
                            <!-- Searchable Supplier Field -->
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

                                <!-- Underlying select keeping existing options, data attributes, and form field name -->
                                <select name="supplier_id" id="supplierSelect" class="d-none" onchange="onSupplierChange()">
                                    <option value="">-- Choose Wholesale Supplier --</option>
                                    <?php foreach ($suppliers as $s): ?>
                                        <option value="<?= $s['id'] ?>" 
                                            data-phone="<?= htmlspecialchars($s['phone'] ?? '') ?>" 
                                            data-address="<?= htmlspecialchars($s['address'] ?? '') ?>" 
                                            data-due="<?= (float)$s['current_due'] ?>"
                                            <?= ($selected_supplier_id === $s['id'] || (isset($_POST['supplier_id']) && (int)$_POST['supplier_id'] === $s['id'])) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($s['name']) ?> (Current Due: Rs. <?= number_format((float)$s['current_due'], 2) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>

                                <!-- Live Search Dropdown Menu -->
                                <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none" id="supplierSearchDropdown" onmousedown="event.preventDefault()">
                                </div>
                            </div>

                            <!-- Live Supplier Quick Info Box -->
                            <div id="supplierInfoBox" class="supplier-badge-info d-none">
                                <div class="d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="small text-dark" id="supplierPhoneText"></div>
                                        <div class="small text-muted" id="supplierAddressText"></div>
                                    </div>
                                    <div class="text-end">
                                        <span class="small text-muted d-block">Existing Due</span>
                                        <span class="badge bg-warning-subtle text-warning-emphasis fw-bold" id="supplierDueText">Rs. 0.00</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Purchase Date -->
                        <div class="col-12 col-sm-6 col-md-3">
                            <label class="form-label fw-bold text-dark">Purchase Date <span class="text-danger">*</span></label>
                            <input type="date" name="purchase_date" id="purchase_date" class="form-control form-control-lg rounded-3" value="<?= htmlspecialchars($_POST['purchase_date'] ?? date('Y-m-d')) ?>" required>
                            <div class="form-text small">Date products were received</div>
                        </div>

                        <!-- Invoice / Bill Number -->
                        <div class="col-12 col-sm-6 col-md-4">
                            <label class="form-label fw-bold text-dark">Invoice / Bill # (Optional)</label>
                            <input type="text" name="invoice_no" class="form-control form-control-lg rounded-3" placeholder="e.g. BILL-<?= date('ymd') ?>-XXXX" value="<?= htmlspecialchars($_POST['invoice_no'] ?? '') ?>">
                            <div class="form-text small">Wholesaler's paper bill or reference</div>
                        </div>

                        <!-- Notes / Reference -->
                        <div class="col-12">
                            <label class="form-label fw-semibold text-dark">Notes / Terms (Optional)</label>
                            <input type="text" name="notes" class="form-control rounded-3" placeholder="e.g. Received via Delivery Bilty #4321, 30 days credit terms" value="<?= htmlspecialchars($_POST['notes'] ?? '') ?>">
                        </div>

                    </div>
                </div>
            </div>

            <!-- SECTION 2: PRODUCTS BOUGHT TABLE -->
            <div class="form-card">
                <div class="form-card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="d-flex align-items-center gap-2">
                        <i class="bi bi-cart-plus-fill text-warning fs-5"></i> 2. Products Bought (Credit Stock-In)
                    </span>
                    <button type="button" class="btn btn-add-product-row" id="btnAddRowBtn" onclick="addProductRow()">
                        <i class="bi bi-plus-circle-fill fs-6"></i> + Add Another Product
                    </button>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-purchase-items mb-0" id="purchaseItemsTable">
                            <thead>
                                <tr>
                                    <th style="width: 45px;" class="text-center">#</th>
                                    <th style="min-width: 280px;">Product Name <span class="text-danger">*</span></th>
                                    <th style="width: 150px;" class="text-center">Quantity <span class="text-danger">*</span></th>
                                    <th style="width: 180px;" class="text-end">Buying Price (PKR) <span class="text-danger">*</span></th>
                                    <th style="width: 180px;" class="text-end">Total Amount (PKR)</th>
                                    <th style="width: 100px;" class="text-center">Action</th>
                                </tr>
                            </thead>
                            <tbody id="productRowsBody">
                                <!-- Dynamic Rows Injected By JavaScript -->
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="card-footer bg-light p-3 d-flex justify-content-between align-items-center flex-wrap gap-2 border-top">
                    <button type="button" class="btn btn-add-product-row" onclick="addProductRow()">
                        <i class="bi bi-plus-circle-fill fs-6"></i> + Add Another Product
                    </button>
                    <div class="text-muted small">
                        <i class="bi bi-info-circle me-1"></i> Quantities entered will be added directly into product catalog inventory.
                    </div>
                </div>
            </div>

            <!-- SECTION 3: FINANCIAL SETTLEMENT & OPTIONAL PAYMENT -->
            <div class="row g-4 mb-4">
                
                <!-- Left: Paid Now (Optional Immediate Repayment) -->
                <div class="col-12 col-lg-6">
                    <div class="form-card h-100 mb-0">
                        <div class="form-card-header">
                            <span class="d-flex align-items-center gap-2">
                                <i class="bi bi-wallet2 text-success fs-5"></i> 3. Immediate Payment (Optional)
                            </span>
                        </div>
                        <div class="card-body p-4">
                            <div class="mb-3">
                                <label class="form-label fw-bold text-dark">Paid Now (PKR)</label>
                                <div class="input-group input-group-lg">
                                    <span class="input-group-text bg-light text-muted fw-bold">Rs.</span>
                                    <input type="number" step="0.01" min="0" name="paid_now" id="paidNowInput" class="form-control fw-bold text-success" value="<?= htmlspecialchars($_POST['paid_now'] ?? '0.00') ?>" oninput="calculateTotals()">
                                </div>
                                <div class="form-text small">Enter amount paid immediately at delivery. Leave 0.00 for 100% credit.</div>
                            </div>

                            <div class="row g-2 mb-3">
                                <div class="col-12 col-sm-6">
                                    <label class="form-label fw-semibold text-dark small">Payment Method</label>
                                    <select name="payment_method" class="form-select rounded-3">
                                        <option value="Cash" selected>Cash</option>
                                        <option value="Bank">Bank Transfer</option>
                                        <option value="Online Transfer">Online / EasyPaisa / JazzCash</option>
                                        <option value="Cheque">Cheque</option>
                                        <option value="Other">Other</option>
                                    </select>
                                </div>
                                <div class="col-12 col-sm-6">
                                    <label class="form-label fw-semibold text-dark small">Payment Reference Note</label>
                                    <input type="text" name="payment_note" class="form-control rounded-3" placeholder="e.g. Cash paid on delivery" value="<?= htmlspecialchars($_POST['payment_note'] ?? '') ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right: Purchase Calculation Summary Box -->
                <div class="col-12 col-lg-6">
                    <div class="summary-box-grand h-100 d-flex flex-column justify-content-between">
                        <div>
                            <div class="d-flex justify-content-between align-items-center border-bottom pb-3 mb-3">
                                <span class="fw-bold text-dark fs-5">Purchase Total:</span>
                                <span class="grand-total-val" id="displayGrandTotal">Rs. 0.00</span>
                            </div>

                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="text-muted fw-semibold">Paid Now:</span>
                                <span class="fw-bold text-success fs-5" id="displayPaidNow">Rs. 0.00</span>
                            </div>

                            <div class="d-flex justify-content-between align-items-center pt-2 border-top">
                                <span class="fw-bold text-dark fs-5">Remaining Due to Wholesaler:</span>
                                <span class="fs-4 fw-bold" style="color: #ea580c;" id="displayRemainingDue">Rs. 0.00</span>
                            </div>
                        </div>

                        <div class="mt-4 pt-2">
                            <button type="submit" id="btnSubmitPurchase" class="btn btn-warning w-100 py-3 fw-bold fs-5 shadow text-white d-flex align-items-center justify-content-center gap-2" style="border-radius: 12px; background: linear-gradient(135deg, #ea580c 0%, #f97316 100%); border: none;">
                                <i class="bi bi-check2-circle fs-4"></i> Save Credit Purchase
                            </button>
                        </div>
                    </div>
                </div>

            </div>

        </form>

    </div>
</main>

<!-- Bootstrap 5 JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<!-- Product Catalog & Supplier Data for Dynamic JS Execution -->
<script>
const SUPPLIERS_DATA = <?= json_encode($suppliers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
const CATALOG_PRODUCTS = <?= json_encode($products, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
let rowIdx = 0;

/**
 * Escape HTML to prevent injection in dropdown templates
 */
function escapeHtml(text) {
    if (!text) return '';
    return String(text)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

/* ==========================================================================
   WHOLESALE SUPPLIER SEARCH
   ========================================================================== */

function openSupplierDropdown() {
    renderSupplierDropdown();
}

function closeSupplierDropdown() {
    const dropdown = document.getElementById('supplierSearchDropdown');
    if (dropdown) dropdown.classList.add('d-none');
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
    const select = document.getElementById('supplierSelect');
    if (!input || !dropdown || !select) return;

    const query = input.value.trim().toLowerCase();
    const currentId = parseInt(select.value, 10) || 0;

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
            const isSelected = s.id === currentId;
            const due = parseFloat(s.current_due || 0);
            const dueBadge = due > 0 
                ? `<span class="badge bg-warning-subtle text-warning-emphasis fw-bold">Due: Rs. ${due.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</span>`
                : `<span class="badge bg-success-subtle text-success-emphasis fw-bold">Due: Rs. 0.00</span>`;
            
            let subText = [];
            if (s.phone) subText.push(`<i class="bi bi-telephone me-1"></i>${escapeHtml(s.phone)}`);
            if (s.address) subText.push(`<i class="bi bi-geo-alt me-1"></i>${escapeHtml(s.address)}`);

            html += `
                <div class="search-dropdown-item ${isSelected ? 'selected' : ''}" data-id="${s.id}" data-idx="${idx}" onclick="selectSupplier(${s.id})">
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
    const s = SUPPLIERS_DATA.find(item => item.id == id);
    if (!s) return;

    const select = document.getElementById('supplierSelect');
    select.value = s.id;

    const input = document.getElementById('supplierSearchInput');
    input.value = s.name;

    const clearBtn = document.getElementById('clearSupplierBtn');
    if (clearBtn) clearBtn.style.display = 'block';

    closeSupplierDropdown();
    onSupplierChange();
}

function clearSupplierSelection() {
    const select = document.getElementById('supplierSelect');
    select.value = '';

    const input = document.getElementById('supplierSearchInput');
    input.value = '';

    const clearBtn = document.getElementById('clearSupplierBtn');
    if (clearBtn) clearBtn.style.display = 'none';

    onSupplierChange();
    input.focus();
    openSupplierDropdown();
}

function onSupplierSearchKeydown(e) {
    const dropdown = document.getElementById('supplierSearchDropdown');
    if (dropdown.classList.contains('d-none')) {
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

function initSupplierSearch() {
    const select = document.getElementById('supplierSelect');
    const input = document.getElementById('supplierSearchInput');
    const clearBtn = document.getElementById('clearSupplierBtn');

    if (select && select.value) {
        const s = SUPPLIERS_DATA.find(item => item.id == select.value);
        if (s) {
            input.value = s.name;
            if (clearBtn) clearBtn.style.display = 'block';
        }
    }
    onSupplierChange();
}

/* ==========================================================================
   PRODUCT SEARCH & ROW MANAGEMENT
   ========================================================================== */

/**
 * Appends a new product entry row to the table
 */
function addProductRow(defaultProdId = null, defaultQty = 1, defaultPrice = null) {
    rowIdx++;
    const tbody = document.getElementById('productRowsBody');

    const tr = document.createElement('tr');
    tr.id = `item_row_${rowIdx}`;
    tr.className = 'product-data-row';

    // Build product options for underlying select
    let optionsHtml = '<option value="">-- Select Product from Catalog --</option>';
    CATALOG_PRODUCTS.forEach(p => {
        const isSelected = (defaultProdId && p.id == defaultProdId) ? 'selected' : '';
        optionsHtml += `<option value="${p.id}" data-price="${p.buying_price}" data-stock="${p.quantity}" data-barcode="${p.barcode || ''}" ${isSelected}>
            ${p.name} (Stock: ${p.quantity} | Buy: Rs. ${parseFloat(p.buying_price).toFixed(2)})
        </option>`;
    });

    tr.innerHTML = `
        <td class="text-center text-muted fw-bold row-num-label pt-3">
            ${tbody.children.length + 1}
        </td>
        <td>
            <div class="searchable-select-container position-relative" id="product_search_wrapper_${rowIdx}">
                <div class="input-group">
                    <span class="input-group-text bg-white text-muted border-end-0 p-2"><i class="bi bi-search"></i></span>
                    <input type="text" 
                        id="product_search_input_${rowIdx}" 
                        class="form-control form-control-md border-start-0 border-end-0 product-search-input" 
                        placeholder="Search Product from Catalog..." 
                        autocomplete="off"
                        onfocus="openProductDropdown(${rowIdx})"
                        oninput="onProductSearchInput(${rowIdx})"
                        onkeydown="onProductSearchKeydown(event, ${rowIdx})">
                    <button type="button" class="btn btn-outline-secondary border-start-0 bg-white p-2" id="product_clear_btn_${rowIdx}" onclick="clearProductSelection(${rowIdx})" title="Clear product" style="display: none;">
                        <i class="bi bi-x-lg text-muted"></i>
                    </button>
                </div>

                <!-- Underlying select for form submission name="product_id[]" -->
                <select name="product_id[]" class="product-select d-none" id="product_select_${rowIdx}">
                    ${optionsHtml}
                </select>

                <!-- Live Search Dropdown Menu -->
                <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none product-dropdown-menu" id="product_dropdown_${rowIdx}" onmousedown="event.preventDefault()">
                </div>
            </div>
            <div class="product-stock-hint" id="stock_hint_${rowIdx}">
                <i class="bi bi-box me-1"></i> Please choose a product
            </div>
        </td>
        <td>
            <input type="number" name="quantity[]" class="form-control form-control-md text-center fw-bold rounded-3 quantity-input" value="${defaultQty}" min="1" step="1" oninput="onRowValueChange(${rowIdx})" required>
        </td>
        <td>
            <div class="input-group">
                <span class="input-group-text bg-light text-muted small">Rs.</span>
                <input type="number" step="0.01" min="0" name="buying_price[]" class="form-control form-control-md text-end fw-bold rounded-end-3 price-input" value="${defaultPrice !== null ? parseFloat(defaultPrice).toFixed(2) : '0.00'}" oninput="onRowValueChange(${rowIdx})" required>
            </div>
        </td>
        <td class="text-end">
            <span class="fw-bold fs-6 text-dark line-total-text" id="line_total_${rowIdx}">
                Rs. 0.00
            </span>
        </td>
        <td class="text-center">
            <button type="button" class="btn btn-remove-row" onclick="removeProductRow(${rowIdx})" title="Remove product">
                <i class="bi bi-trash3"></i> Remove
            </button>
        </td>
    `;

    tbody.appendChild(tr);

    // If preselecting a product
    if (defaultProdId) {
        selectProduct(rowIdx, defaultProdId);
        if (defaultPrice !== null) {
            const priceInput = tr.querySelector('.price-input');
            if (priceInput) priceInput.value = parseFloat(defaultPrice).toFixed(2);
        }
    } else {
        calculateRow(rowIdx);
    }

    renumberRows();
    calculateTotals();
}

function openProductDropdown(rowId) {
    closeAllProductDropdowns();
    const row = document.getElementById(`item_row_${rowId}`);
    if (row) row.classList.add('dropdown-active');
    renderProductDropdown(rowId);
}

function closeProductDropdown(rowId) {
    const dropdown = document.getElementById(`product_dropdown_${rowId}`);
    if (dropdown) dropdown.classList.add('d-none');
    const row = document.getElementById(`item_row_${rowId}`);
    if (row) row.classList.remove('dropdown-active');
}

function closeAllProductDropdowns() {
    document.querySelectorAll('.product-dropdown-menu').forEach(dd => {
        dd.classList.add('d-none');
    });
    document.querySelectorAll('.product-data-row').forEach(r => {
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
    const select = document.getElementById(`product_select_${rowId}`);
    if (!input || !dropdown || !select) return;

    const query = input.value.trim().toLowerCase();
    const currentSelectedId = parseInt(select.value, 10) || 0;

    // Get product IDs already selected in other rows
    const otherSelectedIds = [];
    document.querySelectorAll('.product-select').forEach(s => {
        if (s !== select && s.value) {
            otherSelectedIds.push(parseInt(s.value, 10));
        }
    });

    let matches = CATALOG_PRODUCTS.filter(p => {
        if (!query) return true;
        const nameMatch = p.name && p.name.toLowerCase().includes(query);
        const barcodeMatch = p.barcode && p.barcode.toLowerCase().includes(query);
        return nameMatch || barcodeMatch;
    });

    if (matches.length === 0) {
        dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-search me-1"></i> No products found matching "${escapeHtml(query)}"</div>`;
    } else {
        let html = '';
        matches.forEach((p, idx) => {
            const isSelected = p.id === currentSelectedId;
            const isAlreadyAdded = otherSelectedIds.includes(parseInt(p.id, 10));
            const buyPrice = parseFloat(p.buying_price || 0);

            html += `
                <div class="search-dropdown-item ${isSelected ? 'selected' : ''}" 
                     data-id="${p.id}" 
                     data-idx="${idx}" 
                     onclick="selectProduct(${rowId}, ${p.id})">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="item-title">${escapeHtml(p.name)}</span>
                        <div>
                            ${isAlreadyAdded ? '<span class="badge bg-secondary-subtle text-secondary me-1">Already Added</span>' : ''}
                            <span class="badge bg-primary-subtle text-primary fw-bold">Buy: Rs. ${buyPrice.toFixed(2)}</span>
                        </div>
                    </div>
                    <div class="item-sub">
                        <span>Stock: <strong>${p.quantity}</strong></span>
                        ${p.barcode ? ` &bull; <span>Barcode: ${escapeHtml(p.barcode)}</span>` : ''}
                    </div>
                </div>
            `;
        });
        dropdown.innerHTML = html;
    }

    dropdown.classList.remove('d-none');
}

function selectProduct(rowId, productId) {
    const row = document.getElementById(`item_row_${rowId}`);
    if (!row) return;

    const select = document.getElementById(`product_select_${rowId}`);
    const input = document.getElementById(`product_search_input_${rowId}`);
    const clearBtn = document.getElementById(`product_clear_btn_${rowId}`);
    const priceInput = row.querySelector('.price-input');
    const stockHint = document.getElementById(`stock_hint_${rowId}`);

    const product = CATALOG_PRODUCTS.find(p => p.id == productId);
    if (!product) return;

    // Duplicate detection
    const allSelects = document.querySelectorAll('.product-select');
    let duplicateFound = false;
    allSelects.forEach(s => {
        if (s !== select && parseInt(s.value, 10) === parseInt(productId, 10)) {
            duplicateFound = true;
        }
    });

    if (duplicateFound) {
        alert("Warning: This product is already selected in another row.\nTo maintain accurate inventory, please adjust the quantity in the existing row rather than adding duplicate rows.");
        select.value = "";
        input.value = "";
        if (clearBtn) clearBtn.style.display = 'none';
        stockHint.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-circle me-1"></i> Duplicate product! Choose another.</span>';
        priceInput.value = "0.00";
        calculateRow(rowId);
        closeProductDropdown(rowId);
        return;
    }

    select.value = product.id;
    input.value = product.name;
    if (clearBtn) clearBtn.style.display = 'block';

    const defaultPrice = parseFloat(product.buying_price || 0);
    const currentStock = parseInt(product.quantity || 0, 10);
    const barcode = product.barcode || '';

    priceInput.value = defaultPrice.toFixed(2);
    stockHint.innerHTML = `<span class="text-success"><i class="bi bi-check-circle me-1"></i> Current Stock: <strong>${currentStock}</strong></span> ${barcode ? '| Code: ' + barcode : ''}`;

    closeProductDropdown(rowId);
    calculateRow(rowId);
}

function clearProductSelection(rowId) {
    const row = document.getElementById(`item_row_${rowId}`);
    if (!row) return;

    const select = document.getElementById(`product_select_${rowId}`);
    const input = document.getElementById(`product_search_input_${rowId}`);
    const clearBtn = document.getElementById(`product_clear_btn_${rowId}`);
    const priceInput = row.querySelector('.price-input');
    const stockHint = document.getElementById(`stock_hint_${rowId}`);

    select.value = "";
    input.value = "";
    if (clearBtn) clearBtn.style.display = 'none';

    stockHint.innerHTML = '<i class="bi bi-box me-1"></i> Please choose a product';
    priceInput.value = "0.00";

    calculateRow(rowId);
    input.focus();
    openProductDropdown(rowId);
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

/**
 * Removes a product row from the table
 */
function removeProductRow(id) {
    const tbody = document.getElementById('productRowsBody');
    if (tbody.children.length <= 1) {
        alert("The purchase order must have at least one product row.");
        return;
    }

    const row = document.getElementById(`item_row_${id}`);
    if (row) {
        closeProductDropdown(id);
        row.remove();
        renumberRows();
        calculateTotals();
    }
}

/**
 * Renumbers the 1, 2, 3 row index labels
 */
function renumberRows() {
    const rows = document.querySelectorAll('#productRowsBody tr');
    rows.forEach((r, idx) => {
        const numLabel = r.querySelector('.row-num-label');
        if (numLabel) {
            numLabel.textContent = idx + 1;
        }
    });
}

/**
 * Triggers when a product dropdown selection changes (for compatibility)
 */
function onProductChange(id) {
    const row = document.getElementById(`item_row_${id}`);
    if (!row) return;

    const select = row.querySelector('.product-select');
    if (select && select.value) {
        selectProduct(id, select.value);
    } else {
        clearProductSelection(id);
    }
}

/**
 * Called when quantity or price input changes in a row
 */
function onRowValueChange(id) {
    calculateRow(id);
}

/**
 * Calculates line total for a single row: Quantity * Buying Price
 */
function calculateRow(id) {
    const row = document.getElementById(`item_row_${id}`);
    if (!row) return;

    const qtyInput = row.querySelector('.quantity-input');
    const priceInput = row.querySelector('.price-input');
    const totalDisplay = document.getElementById(`line_total_${id}`);

    let qty = parseInt(qtyInput.value, 10);
    if (isNaN(qty) || qty < 1) {
        qty = 0;
    }

    let price = parseFloat(priceInput.value);
    if (isNaN(price) || price < 0) {
        price = 0;
    }

    const lineTotal = qty * price;
    totalDisplay.textContent = 'Rs. ' + lineTotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    calculateTotals();
}

/**
 * Calculates grand purchase total, paid now, and remaining due
 */
function calculateTotals() {
    let grandTotal = 0.00;

    const rows = document.querySelectorAll('.product-data-row');
    rows.forEach(r => {
        const qtyInput = r.querySelector('.quantity-input');
        const priceInput = r.querySelector('.price-input');

        const qty = parseInt(qtyInput ? qtyInput.value : 0, 10) || 0;
        const price = parseFloat(priceInput ? priceInput.value : 0) || 0;

        grandTotal += (qty * price);
    });

    const paidNowInput = document.getElementById('paidNowInput');
    let paidNow = parseFloat(paidNowInput ? paidNowInput.value : 0) || 0.00;

    if (paidNow < 0) {
        paidNow = 0.00;
    }

    const remainingDue = Math.max(0, grandTotal - paidNow);

    document.getElementById('displayGrandTotal').textContent = 'Rs. ' + grandTotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    document.getElementById('displayPaidNow').textContent = 'Rs. ' + paidNow.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    document.getElementById('displayRemainingDue').textContent = 'Rs. ' + remainingDue.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    // Status color
    const remDueEl = document.getElementById('displayRemainingDue');
    if (remainingDue <= 0.0001) {
        remDueEl.style.color = '#059669'; // Cleared green
    } else {
        remDueEl.style.color = '#ea580c'; // Outstanding orange
    }
}

/**
 * Update supplier contact and current due box when dropdown changes
 */
function onSupplierChange() {
    const select = document.getElementById('supplierSelect');
    const infoBox = document.getElementById('supplierInfoBox');
    const phoneText = document.getElementById('supplierPhoneText');
    const addrText = document.getElementById('supplierAddressText');
    const dueText = document.getElementById('supplierDueText');

    if (!select) return;
    const opt = select.options[select.selectedIndex];
    if (opt && opt.value) {
        const phone = opt.getAttribute('data-phone') || 'No phone number';
        const address = opt.getAttribute('data-address') || 'No address specified';
        const due = parseFloat(opt.getAttribute('data-due') || 0);

        phoneText.innerHTML = `<strong>Phone:</strong> ${phone}`;
        addrText.innerHTML = `<strong>Address:</strong> ${address}`;
        dueText.textContent = 'Rs. ' + due.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

        infoBox.classList.remove('d-none');
    } else {
        infoBox.classList.add('d-none');
    }
}

/**
 * Validates form submission on client before sending to server
 */
function validatePurchaseForm() {
    const supplierSelect = document.getElementById('supplierSelect');
    if (!supplierSelect || !supplierSelect.value) {
        alert("Please select a Wholesale Supplier.");
        const supplierInput = document.getElementById('supplierSearchInput');
        if (supplierInput) supplierInput.focus();
        return false;
    }

    const dateInput = document.getElementById('purchase_date');
    if (!dateInput.value) {
        alert("Please enter a valid Purchase Date.");
        dateInput.focus();
        return false;
    }

    const rows = document.querySelectorAll('.product-data-row');
    if (rows.length === 0) {
        alert("Please add at least one product row.");
        return false;
    }

    let hasSelectedProduct = false;
    for (let r of rows) {
        const sel = r.querySelector('.product-select');
        const qty = r.querySelector('.quantity-input');
        const price = r.querySelector('.price-input');

        if (sel && sel.value) {
            hasSelectedProduct = true;
            if (parseInt(qty.value, 10) < 1) {
                alert("Quantity must be at least 1 for all selected products.");
                qty.focus();
                return false;
            }
            if (parseFloat(price.value) < 0) {
                alert("Buying price cannot be negative.");
                price.focus();
                return false;
            }
        }
    }

    if (!hasSelectedProduct) {
        alert("Please select at least one product from the catalog.");
        const firstPInput = document.querySelector('.product-search-input');
        if (firstPInput) firstPInput.focus();
        return false;
    }

    return true;
}

// Global click-outside listener
document.addEventListener('click', function(e) {
    // 1. Supplier dropdown click outside
    const supWrapper = document.getElementById('supplierSearchWrapper');
    if (supWrapper && !supWrapper.contains(e.target)) {
        closeSupplierDropdown();
        const select = document.getElementById('supplierSelect');
        const input = document.getElementById('supplierSearchInput');
        if (select && input) {
            if (select.value) {
                const s = SUPPLIERS_DATA.find(item => item.id == select.value);
                if (s) input.value = s.name;
            } else {
                input.value = '';
            }
        }
    }

    // 2. Product dropdowns click outside
    document.querySelectorAll('.product-data-row').forEach(row => {
        const wrapper = row.querySelector('.searchable-select-container');
        if (wrapper && !wrapper.contains(e.target)) {
            const rowId = row.id.replace('item_row_', '');
            closeProductDropdown(rowId);
            const select = row.querySelector('.product-select');
            const input = row.querySelector('.product-search-input');
            if (select && input) {
                if (select.value) {
                    const p = CATALOG_PRODUCTS.find(item => item.id == select.value);
                    if (p) input.value = p.name;
                } else {
                    input.value = '';
                }
            }
        }
    });
});

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    // Initialize supplier searchable field
    initSupplierSearch();

    // Start with 1 default product row
    addProductRow();
});
</script>

</body>
</html>

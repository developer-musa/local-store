<?php
/**
 * Customer Sale Return Page
 * Abbas Wholesale / Irshad Super Store
 * 
 * Requirements:
 * - Return form containing: Customer Name, Product Name + original sale price (the price at which customer originally bought it), Return Quantity, and Return Date.
 * - Customer may return a product 1-5 months after purchase, but ONLY IF that product currently exists in stock and return quantity is valid (<= available stock and <= sold quantity).
 * - "This Month Customer Returns" section below the form styled like the Products page, listing each returned product, customer name, returned quantity, original price, and exact date on which the product was returned.
 * - Wholesale Return functionality remains 100% untouched.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$error_msg   = "";
$success_msg = "";
$processed_return_id = 0;

// Helper function to display how long ago a sale occurred
if (!function_exists('getSaleAgeText')) {
    function getSaleAgeText($sale_date_str) {
        if (empty($sale_date_str)) return "Unknown date";
        $sale_ts = strtotime($sale_date_str);
        $now_ts  = time();
        $diff_sec = max(0, $now_ts - $sale_ts);
        $diff_days = (int)floor($diff_sec / 86400);

        if ($diff_days === 0) {
            return "Today (" . date('h:i A', $sale_ts) . ")";
        } elseif ($diff_days === 1) {
            return "Yesterday";
        } elseif ($diff_days < 30) {
            return "$diff_days days ago";
        }

        $diff_months = (int)floor($diff_days / 30);
        $rem_days = $diff_days % 30;
        if ($rem_days > 0) {
            return "$diff_months month" . ($diff_months > 1 ? 's' : '') . ", $rem_days day" . ($rem_days > 1 ? 's' : '') . " ago";
        }
        return "$diff_months month" . ($diff_months > 1 ? 's' : '') . " ago";
    }
}

// -------------------------------------------------------------
// 1. HANDLE FORM SUBMISSION: PROCESS CUSTOMER SALE RETURN
// -------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'process_customer_return') {
    $sale_id         = (int)($_POST['sale_id'] ?? 0);
    $return_quantity = (int)($_POST['return_quantity'] ?? 0);
    $return_date_raw = trim($_POST['return_date'] ?? date('Y-m-d'));
    $return_date     = (!empty($return_date_raw) && strtotime($return_date_raw)) ? date('Y-m-d', strtotime($return_date_raw)) : date('Y-m-d');
    $return_reason   = trim($_POST['return_reason'] ?? '');

    if ($sale_id <= 0) {
        $error_msg = "Please select a valid Sold Product to return.";
    } elseif ($return_quantity <= 0) {
        $error_msg = "Return quantity must be at least 1 unit.";
    } else {
        try {
            // Begin Transaction
            $pdo->beginTransaction();

            // 1. Fetch sale record with row-level lock
            $stmt_sale = $pdo->prepare("SELECT 
                id, invoice_number, customer_id, customer_name, customer_phone, customer_address, 
                product_id, product_name, quantity, buying_price, sale_price, total, discount, 
                profit, payment_type, returned_quantity, return_status, sale_date 
                FROM sales 
                WHERE id = :id FOR UPDATE");
            $stmt_sale->execute([':id' => $sale_id]);
            $sale = $stmt_sale->fetch();

            if (!$sale) {
                throw new Exception("Sale record #$sale_id was not found.");
            }

            $current_sold_qty     = (int)$sale['quantity'];
            $current_returned_qty = (int)($sale['returned_quantity'] ?? 0);
            $product_id           = (int)$sale['product_id'];
            $product_name         = $sale['product_name'];
            $customer_name        = $sale['customer_name'] ?: 'Walk-in Customer';
            $customer_id          = !empty($sale['customer_id']) ? (int)$sale['customer_id'] : null;
            $invoice_number       = $sale['invoice_number'] ?: ('INV-' . $sale['id']);
            $original_sale_price  = (float)$sale['sale_price'];
            $buying_price         = (float)$sale['buying_price'];

            // 2. Validate sold quantity
            if ($current_sold_qty <= 0) {
                throw new Exception("This sale record has already been fully returned (0 units remaining).");
            }

            if ($return_quantity > $current_sold_qty) {
                throw new Exception("Return quantity ($return_quantity) exceeds the available sold quantity ($current_sold_qty).");
            }

            // 3. Fetch product inventory record with row-level lock
            $stmt_prod = $pdo->prepare("SELECT id, name, barcode, quantity, buying_price, sale_price FROM products WHERE id = :pid FOR UPDATE");
            $stmt_prod->execute([':pid' => $product_id]);
            $product = $stmt_prod->fetch();

            if (!$product) {
                throw new Exception("Product #$product_id ('$product_name') no longer exists in inventory catalog.");
            }

            $current_stock = (int)$product['quantity'];

            // 4. RULE: Return is permitted ONLY if product currently exists in stock (quantity > 0)
            if ($current_stock <= 0) {
                throw new Exception("Return Rejected: Product '{$product['name']}' currently has 0 units in store stock. As per policy, customer returns are only accepted for products that currently exist in your stock.");
            }

            // 5. RULE: Return quantity cannot exceed available stock in inventory
            if ($return_quantity > $current_stock) {
                throw new Exception("Return Rejected: Return quantity ($return_quantity) exceeds available stock in your inventory ($current_stock units). Return quantity cannot exceed available stock.");
            }

            // 6. Compute updated figures
            $new_sale_qty     = $current_sold_qty - $return_quantity;
            $new_returned_qty = $current_returned_qty + $return_quantity;
            $new_total        = round($new_sale_qty * $original_sale_price, 2);
            $new_profit       = round($new_sale_qty * ($original_sale_price - $buying_price), 2);
            $new_status       = ($new_sale_qty === 0) ? 'full' : 'partial';

            $return_amount = round($return_quantity * $original_sale_price, 2);
            $return_time   = date('H:i:s');

            // 7. Update Sales record
            $stmt_update_sale = $pdo->prepare("UPDATE sales SET 
                quantity = :qty, 
                total = :total, 
                profit = :profit, 
                returned_quantity = :ret_qty, 
                return_status = :ret_status 
                WHERE id = :id");
            $stmt_update_sale->execute([
                ':qty'        => $new_sale_qty,
                ':total'      => $new_total,
                ':profit'     => $new_profit,
                ':ret_qty'    => $new_returned_qty,
                ':ret_status' => $new_status,
                ':id'         => $sale_id
            ]);

            // 8. Restock product in products table
            $stmt_update_stock = $pdo->prepare("UPDATE products SET quantity = quantity + :ret_qty WHERE id = :prod_id");
            $stmt_update_stock->execute([
                ':ret_qty' => $return_quantity,
                ':prod_id' => $product_id
            ]);

            // 9. Record in returns table
            $stmt_insert_return = $pdo->prepare("INSERT INTO returns (
                sale_id, customer_id, invoice_number, product_id, customer_name, product_name, 
                returned_quantity, sale_price, return_amount, notes, return_date, return_time
            ) VALUES (
                :sale_id, :customer_id, :invoice_number, :product_id, :customer_name, :product_name, 
                :returned_qty, :sale_price, :return_amount, :notes, :return_date, :return_time
            )");
            $stmt_insert_return->execute([
                ':sale_id'        => $sale_id,
                ':customer_id'    => $customer_id,
                ':invoice_number' => $invoice_number,
                ':product_id'     => $product_id,
                ':customer_name'  => $customer_name,
                ':product_name'   => $product_name,
                ':returned_qty'   => $return_quantity,
                ':sale_price'     => $original_sale_price,
                ':return_amount'  => $return_amount,
                ':notes'          => $return_reason,
                ':return_date'    => $return_date,
                ':return_time'    => $return_time
            ]);
            $processed_return_id = (int)$pdo->lastInsertId();

            // 10. Synchronize customer khata (credit_transactions) if linked
            $stmt_update_credit_tx = $pdo->prepare("UPDATE credit_transactions SET 
                returned_quantity = returned_quantity + :ret_qty,
                total_amount = (quantity - (returned_quantity + :ret_qty)) * sale_price
                WHERE sale_id = :sale_id");
            $stmt_update_credit_tx->execute([
                ':ret_qty' => $return_quantity,
                ':sale_id' => $sale_id
            ]);

            // 11. Activity Log
            if (function_exists('logActivity')) {
                logActivity("Customer Return", "Processed return of $return_quantity unit(s) of '$product_name' for customer '$customer_name'. Refund: Rs. " . number_format($return_amount, 2));
            }

            // Commit transaction
            $pdo->commit();

            $new_stock_after = $current_stock + $return_quantity;
            $success_msg = "Customer return processed successfully! Returned {$return_quantity} unit(s) of '{$product_name}' originally sold at Rs. " . number_format($original_sale_price, 2) . ". Refund: Rs. " . number_format($return_amount, 2) . ". Restocked inventory from {$current_stock} &rarr; {$new_stock_after} units.";

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_msg = "Return Failed: " . $e->getMessage();
        }
    }
}

// -------------------------------------------------------------
// 2. FETCH CUSTOMERS LIST (Registered & Walk-in from Sales)
// -------------------------------------------------------------
// Registered Customers
$stmt_cust = $pdo->query("SELECT 
    c.id, 
    c.name, 
    c.phone, 
    c.address,
    COUNT(DISTINCT s.id) AS sales_count,
    COALESCE(SUM(s.total), 0.00) AS total_spent
FROM customers c
LEFT JOIN sales s ON c.id = s.customer_id
GROUP BY c.id, c.name, c.phone, c.address
ORDER BY c.name ASC");
$registered_customers = $stmt_cust->fetchAll();

// Walk-in / non-registered customer names recorded in sales
$stmt_walkin = $pdo->query("SELECT 
    customer_name, 
    customer_phone,
    COUNT(DISTINCT id) AS sales_count,
    COALESCE(SUM(total), 0.00) AS total_spent
FROM sales
WHERE (customer_id IS NULL OR customer_id = 0)
  AND customer_name IS NOT NULL
  AND TRIM(customer_name) != ''
GROUP BY customer_name, customer_phone
ORDER BY customer_name ASC");
$walkin_customers = $stmt_walkin->fetchAll();

// Active Selected Customer
$selected_customer_id   = isset($_GET['customer_id']) && is_numeric($_GET['customer_id']) ? (int)$_GET['customer_id'] : 0;
$selected_customer_name = isset($_GET['customer_name']) ? trim($_GET['customer_name']) : '';
$preselected_sale_id    = isset($_GET['sale_id']) && is_numeric($_GET['sale_id']) ? (int)$_GET['sale_id'] : 0;

// Resolve current customer profile
$current_customer_profile = null;
if ($selected_customer_id > 0) {
    foreach ($registered_customers as $rc) {
        if ((int)$rc['id'] === $selected_customer_id) {
            $current_customer_profile = [
                'type'        => 'registered',
                'id'          => (int)$rc['id'],
                'name'        => $rc['name'],
                'phone'       => $rc['phone'] ?? '',
                'address'     => $rc['address'] ?? '',
                'sales_count' => (int)$rc['sales_count'],
                'total_spent' => (float)$rc['total_spent']
            ];
            break;
        }
    }
} elseif ($selected_customer_name !== '') {
    $current_customer_profile = [
        'type'        => 'walkin',
        'id'          => 0,
        'name'        => $selected_customer_name,
        'phone'       => '',
        'address'     => '',
        'sales_count' => 0,
        'total_spent' => 0.00
    ];
    foreach ($walkin_customers as $wc) {
        if (strcasecmp($wc['customer_name'], $selected_customer_name) === 0) {
            $current_customer_profile['phone']       = $wc['customer_phone'] ?? '';
            $current_customer_profile['sales_count'] = (int)$wc['sales_count'];
            $current_customer_profile['total_spent'] = (float)$wc['total_spent'];
            break;
        }
    }
}

// -------------------------------------------------------------
// 3. FETCH SOLD PRODUCTS FOR SELECTED CUSTOMER (ANY DATE: 1 - 5+ MONTHS)
// -------------------------------------------------------------
$sold_products = [];
if ($current_customer_profile) {
    $stmt_sold = $pdo->prepare("SELECT 
        s.id AS sale_id,
        s.invoice_number,
        s.product_id,
        s.product_name,
        s.quantity AS remaining_qty,
        s.returned_quantity,
        (s.quantity + s.returned_quantity) AS orig_qty,
        s.buying_price,
        s.sale_price,
        s.total AS current_total,
        s.payment_type,
        s.sale_date,
        s.customer_id,
        s.customer_name,
        p.id AS live_prod_id,
        p.name AS live_prod_name,
        p.barcode,
        p.quantity AS current_stock
    FROM sales s
    LEFT JOIN products p ON s.product_id = p.id
    WHERE (
        (:cid > 0 AND s.customer_id = :cid)
        OR (:cname != '' AND s.customer_name = :cname)
    )
    AND s.quantity > 0
    AND s.return_status != 'full'
    ORDER BY s.sale_date DESC, s.id DESC");

    $stmt_sold->execute([
        ':cid'   => $current_customer_profile['id'],
        ':cname' => $current_customer_profile['name']
    ]);
    $sold_products = $stmt_sold->fetchAll();
}

// -------------------------------------------------------------
// 4. FETCH "THIS MONTH CUSTOMER RETURNS" (STYLED LIKE PRODUCTS PAGE)
// -------------------------------------------------------------
$search_return = trim($_GET['return_search'] ?? '');
$sql_this_month = "SELECT 
    r.*,
    s.invoice_number AS orig_invoice,
    s.sale_date AS orig_sale_date,
    p.barcode AS product_barcode,
    p.quantity AS current_stock
FROM returns r
LEFT JOIN sales s ON r.sale_id = s.id
LEFT JOIN products p ON r.product_id = p.id
WHERE MONTH(r.return_date) = MONTH(CURDATE()) 
  AND YEAR(r.return_date) = YEAR(CURDATE())";

$params_tm = [];
if ($search_return !== '') {
    $sql_this_month .= " AND (r.product_name LIKE :srch OR r.customer_name LIKE :srch OR r.invoice_number LIKE :srch OR s.invoice_number LIKE :srch)";
    $params_tm[':srch'] = "%$search_return%";
}

$sql_this_month .= " ORDER BY r.return_date DESC, r.return_time DESC, r.id DESC";

$stmt_tm = $pdo->prepare($sql_this_month);
$stmt_tm->execute($params_tm);
$this_month_returns = $stmt_tm->fetchAll();

// Calculate Monthly Summary Stats
$month_units_returned = 0;
$month_refund_total = 0.00;
foreach ($this_month_returns as $tmr) {
    $month_units_returned += (int)$tmr['returned_quantity'];
    $month_refund_total += (float)$tmr['return_amount'];
}
$month_returns_count = count($this_month_returns);

// Prepare customer options array for JS live searchable field
$customer_options_js = [];
foreach ($registered_customers as $c) {
    $customer_options_js[] = [
        'val'   => 'id:' . (int)$c['id'],
        'name'  => $c['name'],
        'phone' => $c['phone'] ?? '',
        'type'  => 'Registered Khata',
        'sales' => (int)$c['sales_count'],
        'spent' => (float)$c['total_spent']
    ];
}
foreach ($walkin_customers as $wc) {
    $customer_options_js[] = [
        'val'   => 'name:' . $wc['customer_name'],
        'name'  => $wc['customer_name'],
        'phone' => $wc['customer_phone'] ?? '',
        'type'  => 'Walk-in',
        'sales' => (int)$wc['sales_count'],
        'spent' => (float)$wc['total_spent']
    ];
}

// Prepare sold products array for JS live searchable field
$sold_products_js = [];
foreach ($sold_products as $sp) {
    $stock = (int)($sp['current_stock'] ?? 0);
    $rem = (int)$sp['remaining_qty'];
    $in_stk = ($sp['live_prod_id'] !== null && $stock > 0);
    $max_ret = min($rem, $stock);
    $sold_products_js[] = [
        'sale_id'       => (int)$sp['sale_id'],
        'product_name'  => $sp['product_name'],
        'barcode'       => $sp['barcode'] ?? '',
        'sale_price'    => (float)$sp['sale_price'],
        'sale_date'     => date('d M, Y', strtotime($sp['sale_date'])),
        'sale_age'      => getSaleAgeText($sp['sale_date']),
        'invoice'       => $sp['invoice_number'] ?: ('INV-' . $sp['sale_id']),
        'rem_qty'       => $rem,
        'stock'         => $stock,
        'in_stock'      => $in_stk,
        'max_allowed'   => $max_ret
    ];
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
        .page-header-box {
            background: linear-gradient(135deg, #0f172a 0%, #1e1b4b 50%, #312e81 100%);
            color: #ffffff;
            border-radius: 16px;
            padding: 1.75rem 2rem;
            margin-bottom: 2rem;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.25);
            position: relative;
            overflow: hidden;
        }
        .page-header-box::after {
            content: "";
            position: absolute;
            top: -40%;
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
            margin-bottom: 2rem;
        }
        .table-products-style th {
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
        .table-products-style td {
            padding: 14px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }
        .stat-card-custom {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.4rem;
            display: flex;
            align-items: center;
            gap: 16px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
            height: 100%;
        }
        .stat-icon-custom {
            width: 50px;
            height: 50px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            flex-shrink: 0;
        }
        .stat-icon-custom.red {
            background: #fef2f2;
            color: #ef4444;
        }
        .stat-icon-custom.blue {
            background: #eff6ff;
            color: #3b82f6;
        }
        .stat-icon-custom.green {
            background: #f0fdf4;
            color: #10b981;
        }
        .stat-label-custom {
            font-size: 0.8rem;
            font-weight: 600;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .stat-value-custom {
            font-size: 1.5rem;
            font-weight: 700;
            color: #FFFFFF;
            line-height: 1.2;
        }
        .selected-prod-badge {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            border-radius: 10px;
            padding: 12px 16px;
        }
        /* Searchable Select & Dropdown Styling */
        .searchable-select-container {
            position: relative;
        }
        .search-dropdown-menu {
            border-color: #cbd5e1;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            background-color: #ffffff;
            border-radius: 12px;
            max-height: 280px;
            overflow-y: auto;
            z-index: 1070;
            left: 0;
            right: 0;
            top: 100%;
        }
        .search-dropdown-item {
            padding: 10px 14px;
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
            font-size: 0.925rem;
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
    <div class="container-fluid" style="max-width: 1350px;">

        <!-- Back Link & Action Bar -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <a href="dashboard.php" class="text-decoration-none fw-semibold text-muted d-inline-flex align-items-center gap-1 small">
                <i class="bi bi-arrow-left"></i> Back to Dashboard
            </a>
            <div class="d-flex gap-2">
                <a href="customer_credits.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-journal-bookmark"></i> Customer Khata
                </a>
                <a href="products.php" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-boxes"></i> View Products Stock
                </a>
            </div>
        </div>

        <!-- Success & Error Alerts -->
        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm rounded-3 mb-4" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-5 text-danger"></i>
                <div class="fw-medium"><?= htmlspecialchars($error_msg) ?></div>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($success_msg)): ?>
            <div class="alert alert-success alert-dismissible fade show d-flex align-items-center justify-content-between gap-3 shadow-sm rounded-3 mb-4" role="alert">
                <div class="d-flex align-items-center gap-2">
                    <i class="bi bi-check-circle-fill fs-4 text-success"></i>
                    <div class="fw-bold text-success mb-0"><?= $success_msg ?></div>
                </div>
                <?php if ($processed_return_id > 0): ?>
                    <button type="button" onclick="printReturnSlip(<?= $processed_return_id ?>)" class="btn btn-sm btn-outline-success d-inline-flex align-items-center gap-1 fw-bold text-nowrap">
                        <i class="bi bi-printer-fill"></i> Print Return Slip
                    </button>
                <?php endif; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Page Header Box -->
        <div class="page-header-box">
            <div class="row align-items-center">
                <div class="col-lg-8">
                    <span class="badge bg-danger px-3 py-1 rounded-pill mb-2 fw-bold" style="font-size: 0.8rem;">
                        <i class="bi bi-arrow-return-left me-1"></i> Customer Sale Return
                    </span>
                    <h2 class="fw-bold mb-2 text-white">Customer Sale Return Form (سیل واپسی فارم)</h2>
                    <p class="mb-0 text-light opacity-75 small" style="max-width: 780px;">
                        Return customer sold products and restock inventory. Customers can return a product <strong>1 to 5+ months</strong> after purchase, 
                        provided the product <strong>currently exists in store stock</strong>. Return quantity cannot exceed available stock.
                    </p>
                </div>
                <div class="col-lg-4 text-lg-end mt-3 mt-lg-0">
                    <div class="d-inline-flex flex-column gap-2 text-start bg-white bg-opacity-10 p-3 rounded-3 border border-white border-opacity-10">
                        <div class="d-flex align-items-center gap-2 text-white small">
                            <i class="bi bi-clock-history text-warning"></i>
                            <span><strong>1–5 Months Allowed:</strong> Anytime return</span>
                        </div>
                        <div class="d-flex align-items-center gap-2 text-white small">
                            <i class="bi bi-box-seam text-info"></i>
                            <span><strong>Stock Requirement:</strong> Must exist in stock</span>
                        </div>
                        <div class="d-flex align-items-center gap-2 text-white small">
                            <i class="bi bi-check-circle text-success"></i>
                            <span><strong>Validation:</strong> Return Qty &le; Available Stock</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- =============================================================
             1. THE CUSTOMER SALE RETURN FORM
             Contains: Customer Name, Product Name + original sale price,
             Return Quantity, and Return Date.
             ============================================================= -->
        <div class="form-card p-4">
            <div class="border-bottom pb-3 mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h4 class="fw-bold text-dark mb-1 d-flex align-items-center gap-2">
                        <i class="bi bi-pencil-square text-danger"></i> Process Customer Sale Return
                    </h4>
                    <span class="text-muted small">Fill out the return details below to update sales and restock inventory:</span>
                </div>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-2 fw-semibold">
                    <i class="bi bi-shield-check me-1"></i> Stock Verified Return
                </span>
            </div>

            <form method="POST" action="customer_sale_return.php<?= !empty($_SERVER['QUERY_STRING']) ? '?' . htmlspecialchars($_SERVER['QUERY_STRING']) : '' ?>" id="customerReturnMainForm">
                <input type="hidden" name="action" value="process_customer_return">

                <div class="row g-4">
                    <!-- FIELD 1: Customer Name (Searchable with placeholder: Search Customer...) -->
                    <div class="col-lg-6 col-md-12">
                        <label for="customerSearchInput" class="form-label fw-bold text-dark d-flex align-items-center gap-1">
                            <i class="bi bi-person-fill text-primary"></i> 1. Customer Name <span class="text-danger">*</span>
                        </label>
                        <div class="searchable-select-container position-relative" id="customerSearchWrapper">
                            <div class="input-group input-group-lg shadow-sm">
                                <span class="input-group-text bg-white text-muted border-end-0 border-2">
                                    <i class="bi bi-search"></i>
                                </span>
                                <input 
                                    type="text" 
                                    id="customerSearchInput" 
                                    class="form-control form-control-lg border-start-0 border-end-0 border-2" 
                                    placeholder="Search Customer..." 
                                    autocomplete="off"
                                    value="<?= $current_customer_profile ? htmlspecialchars($current_customer_profile['name']) : '' ?>"
                                    onfocus="openCustomerDropdown()"
                                    oninput="filterCustomers(this.value)"
                                    onkeydown="handleCustomerKeyDown(event)"
                                >
                                <button 
                                    type="button" 
                                    class="btn btn-outline-secondary border-start-0 border-2 bg-white text-muted" 
                                    id="clearCustomerBtn"
                                    onclick="clearCustomerSelection()" 
                                    title="Clear / Change Customer"
                                    style="<?= $current_customer_profile ? '' : 'display: none;' ?>"
                                >
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </div>

                            <!-- Customer Live Search Dropdown Menu -->
                            <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none" id="customerSearchDropdown" onmousedown="event.preventDefault()">
                            </div>
                        </div>
                        <div class="form-text text-muted">
                            Search by customer name or phone to load their previously sold products.
                        </div>

                        <!-- Customer Details Pill -->
                        <?php if ($current_customer_profile): ?>
                            <div class="p-3 bg-light rounded-3 border mt-3 d-flex justify-content-between align-items-center">
                                <div>
                                    <div class="fw-bold text-dark fs-6"><?= htmlspecialchars($current_customer_profile['name']) ?></div>
                                    <div class="small text-muted">
                                        <?php if (!empty($current_customer_profile['phone'])): ?>
                                            <i class="bi bi-telephone text-secondary"></i> <?= htmlspecialchars($current_customer_profile['phone']) ?> &bull;
                                        <?php endif; ?>
                                        <span>Total Orders: <strong><?= (int)$current_customer_profile['sales_count'] ?></strong></span>
                                    </div>
                                </div>
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                                    <?= count($sold_products) ?> Returnable Items
                                </span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- FIELD 2: Product Name + Original Sale Price (Searchable with placeholder: Search Sold Product...) -->
                    <div class="col-lg-6 col-md-12">
                        <label for="productSearchInput" class="form-label fw-bold text-dark d-flex align-items-center gap-1">
                            <i class="bi bi-box-seam text-danger"></i> 2. Product Name + Original Sale Price <span class="text-danger">*</span>
                        </label>
                        
                        <!-- Hidden input required for form submission -->
                        <input type="hidden" name="sale_id" id="formSaleId" value="<?= $preselected_sale_id > 0 ? $preselected_sale_id : 0 ?>" required>

                        <div class="searchable-select-container position-relative" id="productSearchWrapper">
                            <div class="input-group input-group-lg shadow-sm">
                                <span class="input-group-text bg-white text-muted border-end-0 border-2">
                                    <i class="bi bi-search"></i>
                                </span>
                                <input 
                                    type="text" 
                                    id="productSearchInput" 
                                    class="form-control form-control-lg border-start-0 border-end-0 border-2" 
                                    placeholder="Search Sold Product..." 
                                    autocomplete="off"
                                    <?= !$current_customer_profile ? 'disabled' : '' ?>
                                    onfocus="openProductDropdown()"
                                    oninput="filterProducts(this.value)"
                                    onkeydown="handleProductKeyDown(event)"
                                >
                                <button 
                                    type="button" 
                                    class="btn btn-outline-secondary border-start-0 border-2 bg-white text-muted" 
                                    id="clearProductBtn"
                                    onclick="clearProductSelection()" 
                                    title="Clear / Change Product"
                                    style="display: none;"
                                >
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </div>

                            <!-- Sold Product Live Search Dropdown Menu -->
                            <div class="search-dropdown-menu shadow-lg border position-absolute w-100 mt-1 d-none" id="productSearchDropdown" onmousedown="event.preventDefault()">
                            </div>
                        </div>

                        <?php if (!$current_customer_profile): ?>
                            <div class="form-text text-muted">
                                Search and select a customer above first to load their previously sold products.
                            </div>
                        <?php elseif (empty($sold_products)): ?>
                            <div class="form-text text-danger">
                                This customer has no active returnable purchases.
                            </div>
                        <?php else: ?>
                            <div class="form-text text-muted">
                                Search and select sold products directly by name, barcode, invoice, or price.
                            </div>
                        <?php endif; ?>

                        <!-- Interactive Selected Product Info Card -->
                        <div id="selectedProductCard" class="selected-prod-badge mt-3 d-none">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <div>
                                    <span class="text-muted small fw-bold text-uppercase">Product:</span>
                                    <div class="fw-bold text-dark fs-5" id="dispProdName">-</div>
                                    <small class="text-muted" id="dispBarcode"></small>
                                </div>
                                <div class="text-end">
                                    <span class="text-muted small fw-bold text-uppercase">Original Sale Price:</span>
                                    <div class="fw-bold text-primary fs-5" id="dispSalePrice">Rs. 0.00</div>
                                    <small class="text-muted">(Customer bought at this price)</small>
                                </div>
                            </div>
                            <div class="row g-2 pt-2 border-top text-center">
                                <div class="col-4">
                                    <div class="small text-muted">Sold Units Rem.</div>
                                    <div class="fw-bold text-dark fs-6" id="dispRemQty">0</div>
                                </div>
                                <div class="col-4">
                                    <div class="small text-muted">Store Stock</div>
                                    <div class="fw-bold fs-6" id="dispStock">-</div>
                                </div>
                                <div class="col-4">
                                    <div class="small text-muted">Max Return</div>
                                    <div class="fw-bold text-danger fs-6" id="dispMaxReturn">0</div>
                                </div>
                            </div>
                            <div class="small text-muted mt-2 border-top pt-2">
                                <i class="bi bi-receipt me-1"></i> <span id="dispInvoice">-</span> &bull; Sold on <span id="dispSaleDate">-</span> (<span id="dispSaleAge">-</span>)
                            </div>
                        </div>

                        <!-- Out of Stock Warning -->
                        <div id="stockAlertZero" class="alert alert-danger py-2 px-3 small mt-3 d-none">
                            <i class="bi bi-exclamation-triangle-fill me-1"></i>
                            <strong>Out of Stock:</strong> This product currently has <strong>0 units</strong> in your store inventory. 
                            As per policy, customer returns are only accepted if the product currently exists in your stock.
                        </div>
                    </div>

                    <!-- FIELD 3: Return Quantity -->
                    <div class="col-lg-4 col-md-6">
                        <label for="formReturnQty" class="form-label fw-bold text-dark d-flex align-items-center justify-content-between">
                            <span><i class="bi bi-123 text-danger"></i> 3. Return Quantity <span class="text-danger">*</span></span>
                            <span class="badge bg-light text-muted border small" id="badgeMaxQtyLabel">Max: 1</span>
                        </label>
                        <div class="input-group input-group-lg">
                            <input 
                                type="number" 
                                id="formReturnQty" 
                                name="return_quantity" 
                                min="1" 
                                max="1" 
                                value="1" 
                                required 
                                class="form-control text-center fw-bold border-2" 
                                oninput="validateFormQuantity()"
                            >
                            <button type="button" class="btn btn-outline-secondary" onclick="fillMaxQuantity()">
                                Max
                            </button>
                        </div>
                        <div class="form-text text-danger d-none fw-semibold" id="formQtyError"></div>
                        <div class="form-text text-muted" id="formQtyHint">
                            Cannot exceed available inventory stock nor sold quantity.
                        </div>
                    </div>

                    <!-- FIELD 4: Return Date -->
                    <div class="col-lg-4 col-md-6">
                        <label for="formReturnDate" class="form-label fw-bold text-dark d-flex align-items-center gap-1">
                            <i class="bi bi-calendar-event text-primary"></i> 4. Return Date <span class="text-danger">*</span>
                        </label>
                        <input 
                            type="date" 
                            id="formReturnDate" 
                            name="return_date" 
                            value="<?= date('Y-m-d') ?>" 
                            required 
                            class="form-control form-control-lg border-2 shadow-sm"
                        >
                        <div class="form-text text-muted">
                            Exact date when the customer returned the product to store.
                        </div>
                    </div>

                    <!-- Live Refund Summary Card -->
                    <div class="col-lg-4 col-md-12">
                        <div class="p-3 rounded-3 border h-100 d-flex flex-column justify-content-between" style="background-color: #fef2f2; border-color: #fecaca !important;">
                            <div>
                                <span class="text-danger text-uppercase fw-bold" style="font-size: 11px; letter-spacing: 0.05em;">Refund Calculation</span>
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <span class="small text-muted">Price &times; Qty:</span>
                                    <span class="small text-dark fw-semibold" id="dispCalcBreakdown">0 &times; Rs. 0.00</span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mt-1">
                                    <span class="small text-muted">Stock after return:</span>
                                    <span class="small text-success fw-bold" id="dispNewStockPreview">-</span>
                                </div>
                            </div>
                            <div class="pt-2 border-top border-danger-subtle mt-2 d-flex justify-content-between align-items-center">
                                <span class="fw-bold text-dark">Total Refund:</span>
                                <span class="fw-bold text-danger fs-4" id="dispTotalRefund">Rs. 0.00</span>
                            </div>
                        </div>
                    </div>

                    <!-- Optional Return Reason -->
                    <div class="col-12">
                        <label for="formReturnReason" class="form-label text-muted small fw-semibold">
                            Return Reason / Notes (Optional)
                        </label>
                        <input 
                            type="text" 
                            id="formReturnReason" 
                            name="return_reason" 
                            class="form-control" 
                            placeholder="e.g. Wrong size, customer changed mind, slight defect, etc."
                        >
                    </div>

                    <!-- Submit Button -->
                    <div class="col-12 text-end pt-2">
                        <button type="submit" id="formSubmitBtn" class="btn btn-danger btn-lg px-4 py-2 fw-bold d-inline-flex align-items-center gap-2 shadow">
                            <i class="bi bi-arrow-return-left fs-5"></i> Process Customer Return
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <!-- =============================================================
             2. THIS MONTH CUSTOMER RETURNS SECTION (LIKE PRODUCTS PAGE)
             Lists each returned product, customer name, returned quantity,
             original price, and the exact date on which product was returned.
             ============================================================= -->
        <div class="mb-4">
            <!-- Section Header -->
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <h3 class="page-title mb-0 fw-bold text-dark">This Month Customer Returns</h3>
                        <span class="badge bg-danger px-3 py-2 rounded-pill" style="font-size: 0.85rem;">
                            <i class="bi bi-calendar-check me-1"></i> <?= date('F Y') ?>
                        </span>
                    </div>
                    <p class="text-muted mb-0 small">
                        Real database record of all products returned by customers during the month of <strong><?= date('F Y') ?></strong>.
                    </p>
                </div>
            </div>

            <!-- Metric Cards (Styled like Products page stat-cards) -->
            <div class="row g-3 mb-4">
                <div class="col-12 col-sm-4">
                    <div class="stat-card-custom">
                        <div class="stat-icon-custom red"><i class="bi bi-arrow-return-left"></i></div>
                        <div>
                            <div class="stat-label-custom">Total Returns This Month</div>
                            <div class="stat-value-custom"><?= number_format($month_returns_count) ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-4">
                    <div class="stat-card-custom">
                        <div class="stat-icon-custom blue"><i class="bi bi-boxes"></i></div>
                        <div>
                            <div class="stat-label-custom">Total Units Restocked</div>
                            <div class="stat-value-custom"><?= number_format($month_units_returned) ?> Units</div>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-sm-4">
                    <div class="stat-card-custom">
                        <div class="stat-icon-custom green"><i class="bi bi-cash-stack"></i></div>
                        <div>
                            <div class="stat-label-custom">Total Refunded Amount</div>
                            <div class="stat-value-custom">Rs <?= number_format($month_refund_total, 2) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Table Card (Styled exactly like Products Page Table Card) -->
            <div class="card shadow-sm border-0" style="border-radius: 14px; overflow: hidden;">
                <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                    <div>
                        <h5 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                            <i class="bi bi-clock-history text-danger"></i> Returned Products Log (<?= date('F Y') ?>)
                        </h5>
                        <span class="text-muted small">
                            Showing <?= count($this_month_returns) ?> return record(s) for this month
                        </span>
                    </div>

                    <!-- Search Filter Form for This Month's Returns -->
                    <form method="GET" action="customer_sale_return.php" class="d-flex align-items-center gap-2 flex-grow-1 flex-sm-grow-0" style="max-width: 420px; width: 100%;">
                        <?php if ($selected_customer_id > 0): ?>
                            <input type="hidden" name="customer_id" value="<?= $selected_customer_id ?>">
                        <?php elseif ($selected_customer_name !== ''): ?>
                            <input type="hidden" name="customer_name" value="<?= htmlspecialchars($selected_customer_name) ?>">
                        <?php endif; ?>
                        
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0 text-muted">
                                <i class="bi bi-search"></i>
                            </span>
                            <input 
                                type="text" 
                                name="return_search" 
                                class="form-control border-start-0 ps-0" 
                                placeholder="Search product, customer, invoice..." 
                                value="<?= htmlspecialchars($search_return) ?>"
                                autocomplete="off"
                            >
                            <?php if ($search_return !== ''): ?>
                                <a href="customer_sale_return.php<?= $selected_customer_id ? '?customer_id='.$selected_customer_id : ($selected_customer_name ? '?customer_name='.urlencode($selected_customer_name) : '') ?>" class="btn btn-outline-secondary" title="Clear Search">
                                    <i class="bi bi-x-lg"></i>
                                </a>
                            <?php endif; ?>
                            <button type="submit" class="btn btn-danger">
                                Search
                            </button>
                        </div>
                    </form>
                </div>

                <!-- Table Body -->
                <div class="table-responsive">
                    <table class="table table-products-style table-hover mb-0">
                        <thead>
                            <tr>
                                <th scope="col" style="width: 5%;">#</th>
                                <th scope="col" style="width: 25%;">Product Name</th>
                                <th scope="col" style="width: 20%;">Customer Name</th>
                                <th scope="col" class="text-center" style="width: 12%;">Returned Qty</th>
                                <th scope="col" class="text-end" style="width: 13%;">Original Price</th>
                                <th scope="col" class="text-end" style="width: 13%;">Refund Amount</th>
                                <th scope="col" class="text-center" style="width: 12%;">Exact Return Date</th>
                                <th scope="col" class="text-center" style="width: 10%;">Receipt</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($this_month_returns)): ?>
                                <tr>
                                    <td colspan="8" class="text-center py-5">
                                        <div class="text-muted">
                                            <div style="font-size: 2.5rem;" class="mb-2">📦</div>
                                            <h5 class="fw-semibold text-dark">No Customer Returns This Month</h5>
                                            <?php if ($search_return !== ''): ?>
                                                <p class="small text-muted mb-3">No return records matched your search "<strong><?= htmlspecialchars($search_return) ?></strong>".</p>
                                                <a href="customer_sale_return.php" class="btn btn-sm btn-outline-primary">Reset Filter</a>
                                            <?php else: ?>
                                                <p class="small text-muted mb-0">No customer product returns have been recorded for <?= date('F Y') ?> yet.</p>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php 
                                $row_num = 1;
                                foreach ($this_month_returns as $r): 
                                    $ret_date_formatted = date('d M, Y', strtotime($r['return_date']));
                                    $ret_time_formatted = date('h:i A', strtotime($r['return_time']));
                                ?>
                                    <tr>
                                        <td class="text-muted fw-bold"><?= $row_num++ ?></td>
                                        <td>
                                            <div class="fw-bold text-dark fs-6"><?= htmlspecialchars($r['product_name']) ?></div>
                                            <div class="small text-muted">
                                                ID: #<?= (int)$r['product_id'] ?>
                                                <?php if (!empty($r['product_barcode'])): ?>
                                                    &bull; Barcode: <code><?= htmlspecialchars($r['product_barcode']) ?></code>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="fw-bold text-dark"><?= htmlspecialchars($r['customer_name'] ?: 'Walk-in Customer') ?></div>
                                            <span class="badge bg-light text-muted border" style="font-size: 0.725rem;">
                                                Inv: <?= htmlspecialchars($r['invoice_number'] ?? $r['orig_invoice'] ?? ('INV-' . $r['sale_id'])) ?>
                                            </span>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-danger-subtle text-danger fs-6 px-3 py-1 rounded-pill fw-bold">
                                                <?= (int)$r['returned_quantity'] ?>
                                            </span>
                                        </td>
                                        <td class="text-end">
                                            <span class="fw-bold text-dark">Rs <?= number_format($r['sale_price'], 2) ?></span>
                                            <div class="text-muted" style="font-size: 0.725rem;">Orig. Unit Price</div>
                                        </td>
                                        <td class="text-end">
                                            <span class="fw-bold text-danger fs-6">Rs <?= number_format($r['return_amount'], 2) ?></span>
                                        </td>
                                        <td class="text-center">
                                            <div class="fw-bold text-dark small"><i class="bi bi-calendar-event text-primary me-1"></i><?= $ret_date_formatted ?></div>
                                            <div class="text-muted small"><i class="bi bi-clock me-1"></i><?= $ret_time_formatted ?></div>
                                        </td>
                                        <td class="text-center">
                                            <button type="button" onclick="printReturnSlip(<?= (int)$r['id'] ?>)" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" title="Print Return Receipt">
                                                <i class="bi bi-printer"></i> Slip
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</main>

<!-- Bootstrap 5 Bundle JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
    const customersData = <?= json_encode($customer_options_js, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const soldProductsData = <?= json_encode($sold_products_js, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    const preselectedSaleId = <?= (int)$preselected_sale_id ?>;

    let activeProductData = null;

    // Helper: escape HTML strings for safe innerHTML injection
    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // -----------------------------------------------------------------
    // 1. SEARCHABLE CUSTOMER FIELD LOGIC
    // -----------------------------------------------------------------
    function openCustomerDropdown() {
        const input = document.getElementById('customerSearchInput');
        filterCustomers(input ? input.value : '');
    }

    function closeCustomerDropdown() {
        const dropdown = document.getElementById('customerSearchDropdown');
        if (dropdown) dropdown.classList.add('d-none');
    }

    function filterCustomers(query) {
        const dropdown = document.getElementById('customerSearchDropdown');
        if (!dropdown) return;

        const q = (query || '').trim().toLowerCase();
        let matches = [];

        if (q === '') {
            matches = customersData.slice(0, 30);
        } else {
            matches = customersData.filter(c => {
                const nameMatch = c.name.toLowerCase().includes(q);
                const phoneMatch = c.phone && c.phone.toLowerCase().includes(q);
                return nameMatch || phoneMatch;
            }).slice(0, 30);
        }

        if (matches.length === 0) {
            dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-search me-1"></i> No customers found matching "${escapeHtml(query)}"</div>`;
        } else {
            let html = '';
            matches.forEach((c, idx) => {
                const phoneText = c.phone ? ` &bull; <i class="bi bi-telephone"></i> ${escapeHtml(c.phone)}` : '';
                const typeBadge = c.type === 'Registered Khata' 
                    ? '<span class="badge bg-primary-subtle text-primary border" style="font-size: 0.7rem;">Registered</span>' 
                    : '<span class="badge bg-secondary-subtle text-secondary border" style="font-size: 0.7rem;">Walk-in</span>';

                html += `
                    <div class="search-dropdown-item" data-idx="${idx}" onclick="selectCustomer('${escapeHtml(c.val)}', '${escapeHtml(c.name)}')">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="item-title">${escapeHtml(c.name)}</span>
                            ${typeBadge}
                        </div>
                        <div class="item-sub text-muted">
                            ${c.sales} sale(s)${phoneText}
                        </div>
                    </div>
                `;
            });
            dropdown.innerHTML = html;
        }

        dropdown.classList.remove('d-none');
    }

    function selectCustomer(val, name) {
        closeCustomerDropdown();
        if (val.startsWith('id:')) {
            const cid = val.replace('id:', '');
            window.location.href = 'customer_sale_return.php?customer_id=' + encodeURIComponent(cid);
        } else if (val.startsWith('name:')) {
            const cname = val.replace('name:', '');
            window.location.href = 'customer_sale_return.php?customer_name=' + encodeURIComponent(cname);
        }
    }

    function clearCustomerSelection() {
        window.location.href = 'customer_sale_return.php';
    }

    function handleCustomerKeyDown(e) {
        const dropdown = document.getElementById('customerSearchDropdown');
        if (!dropdown || dropdown.classList.contains('d-none')) return;

        const items = dropdown.querySelectorAll('.search-dropdown-item');
        if (items.length === 0) return;

        let activeIdx = -1;
        items.forEach((item, idx) => {
            if (item.classList.contains('active')) activeIdx = idx;
        });

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            activeIdx = (activeIdx + 1) % items.length;
            highlightDropdownItem(items, activeIdx);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIdx = (activeIdx - 1 + items.length) % items.length;
            highlightDropdownItem(items, activeIdx);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (activeIdx >= 0 && items[activeIdx]) {
                items[activeIdx].click();
            }
        } else if (e.key === 'Escape') {
            closeCustomerDropdown();
        }
    }

    // -----------------------------------------------------------------
    // 2. SEARCHABLE SOLD PRODUCT FIELD LOGIC
    // -----------------------------------------------------------------
    function openProductDropdown() {
        const input = document.getElementById('productSearchInput');
        if (input && input.disabled) return;
        filterProducts(input ? input.value : '');
    }

    function closeProductDropdown() {
        const dropdown = document.getElementById('productSearchDropdown');
        if (dropdown) dropdown.classList.add('d-none');
    }

    function filterProducts(query) {
        const dropdown = document.getElementById('productSearchDropdown');
        if (!dropdown) return;

        if (soldProductsData.length === 0) {
            dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-info-circle me-1"></i> No returnable sold products found for this customer.</div>`;
            dropdown.classList.remove('d-none');
            return;
        }

        const q = (query || '').trim().toLowerCase();
        let matches = [];

        if (q === '') {
            matches = soldProductsData;
        } else {
            matches = soldProductsData.filter(sp => {
                const nameMatch = sp.product_name.toLowerCase().includes(q);
                const barcodeMatch = sp.barcode && sp.barcode.toLowerCase().includes(q);
                const invMatch = sp.invoice && sp.invoice.toLowerCase().includes(q);
                const priceMatch = sp.sale_price.toString().includes(q);
                const dateMatch = sp.sale_date.toLowerCase().includes(q);
                return nameMatch || barcodeMatch || invMatch || priceMatch || dateMatch;
            });
        }

        if (matches.length === 0) {
            dropdown.innerHTML = `<div class="search-dropdown-empty"><i class="bi bi-search me-1"></i> No sold products found matching "${escapeHtml(query)}"</div>`;
        } else {
            let html = '';
            matches.forEach((sp, idx) => {
                const isSelected = (activeProductData && activeProductData.sale_id === sp.sale_id);
                const stockBadge = sp.in_stock 
                    ? `<span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size: 0.725rem;"><i class="bi bi-check-circle-fill"></i> In Stock: ${sp.stock}</span>`
                    : `<span class="badge bg-danger-subtle text-danger border border-danger-subtle" style="font-size: 0.725rem;"><i class="bi bi-x-circle-fill"></i> Out of Stock (0)</span>`;

                html += `
                    <div class="search-dropdown-item ${isSelected ? 'selected' : ''}" data-idx="${idx}" onclick="selectSoldProduct(${sp.sale_id})">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="item-title">${escapeHtml(sp.product_name)}</span>
                            ${stockBadge}
                        </div>
                        <div class="d-flex justify-content-between align-items-center item-sub">
                            <div>
                                <span class="fw-bold text-primary">Original Price: Rs. ${sp.sale_price.toFixed(2)}</span>
                                ${sp.barcode ? ` &bull; <code>${escapeHtml(sp.barcode)}</code>` : ''}
                            </div>
                            <div class="text-muted">
                                Sold Rem: <strong>${sp.rem_qty}</strong> &bull; ${escapeHtml(sp.sale_age)}
                            </div>
                        </div>
                    </div>
                `;
            });
            dropdown.innerHTML = html;
        }

        dropdown.classList.remove('d-none');
    }

    function selectSoldProduct(saleId) {
        const sp = soldProductsData.find(p => p.sale_id === saleId);
        if (!sp) return;

        activeProductData = sp;
        document.getElementById('formSaleId').value = sp.sale_id;
        document.getElementById('productSearchInput').value = sp.product_name + ' — Original Price: Rs. ' + sp.sale_price.toFixed(2);
        
        const clearBtn = document.getElementById('clearProductBtn');
        if (clearBtn) clearBtn.style.display = 'block';
        
        closeProductDropdown();

        // Populate Selected Product Card
        document.getElementById('dispProdName').textContent = sp.product_name;
        document.getElementById('dispBarcode').textContent = sp.barcode ? ('Barcode: ' + sp.barcode) : '';
        document.getElementById('dispSalePrice').textContent = 'Rs. ' + sp.sale_price.toFixed(2);
        document.getElementById('dispRemQty').textContent = sp.rem_qty;
        document.getElementById('dispInvoice').textContent = sp.invoice;
        document.getElementById('dispSaleDate').textContent = sp.sale_date;
        document.getElementById('dispSaleAge').textContent = sp.sale_age;

        const stockElem = document.getElementById('dispStock');
        if (sp.in_stock) {
            stockElem.innerHTML = '<span class="text-success"><i class="bi bi-check-circle-fill"></i> ' + sp.stock + ' in stock</span>';
            document.getElementById('stockAlertZero').classList.add('d-none');
        } else {
            stockElem.innerHTML = '<span class="text-danger"><i class="bi bi-x-circle-fill"></i> 0 in stock</span>';
            document.getElementById('stockAlertZero').classList.remove('d-none');
        }

        document.getElementById('dispMaxReturn').textContent = sp.max_allowed;
        document.getElementById('badgeMaxQtyLabel').textContent = 'Max: ' + sp.max_allowed;

        const qtyInput = document.getElementById('formReturnQty');
        qtyInput.min = 1;
        qtyInput.max = sp.max_allowed;
        qtyInput.value = sp.max_allowed >= 1 ? 1 : 0;

        document.getElementById('selectedProductCard').classList.remove('d-none');
        validateFormQuantity();
    }

    function clearProductSelection() {
        activeProductData = null;
        document.getElementById('formSaleId').value = 0;
        document.getElementById('productSearchInput').value = '';
        
        const clearBtn = document.getElementById('clearProductBtn');
        if (clearBtn) clearBtn.style.display = 'none';

        document.getElementById('selectedProductCard').classList.add('d-none');
        document.getElementById('stockAlertZero').classList.add('d-none');
        resetReturnCalculation();
        openProductDropdown();
    }

    function handleProductKeyDown(e) {
        const dropdown = document.getElementById('productSearchDropdown');
        if (!dropdown || dropdown.classList.contains('d-none')) return;

        const items = dropdown.querySelectorAll('.search-dropdown-item');
        if (items.length === 0) return;

        let activeIdx = -1;
        items.forEach((item, idx) => {
            if (item.classList.contains('active')) activeIdx = idx;
        });

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            activeIdx = (activeIdx + 1) % items.length;
            highlightDropdownItem(items, activeIdx);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIdx = (activeIdx - 1 + items.length) % items.length;
            highlightDropdownItem(items, activeIdx);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            if (activeIdx >= 0 && items[activeIdx]) {
                items[activeIdx].click();
            }
        } else if (e.key === 'Escape') {
            closeProductDropdown();
        }
    }

    function highlightDropdownItem(items, idx) {
        items.forEach(it => it.classList.remove('active'));
        if (idx >= 0 && items[idx]) {
            items[idx].classList.add('active');
            items[idx].scrollIntoView({ block: 'nearest' });
        }
    }

    // Close dropdowns when clicking outside
    document.addEventListener('click', function(e) {
        const custWrapper = document.getElementById('customerSearchWrapper');
        if (custWrapper && !custWrapper.contains(e.target)) {
            closeCustomerDropdown();
        }

        const prodWrapper = document.getElementById('productSearchWrapper');
        if (prodWrapper && !prodWrapper.contains(e.target)) {
            closeProductDropdown();
        }
    });

    // -----------------------------------------------------------------
    // 3. RETURN QUANTITY VALIDATION & CALCULATIONS
    // -----------------------------------------------------------------
    function fillMaxQuantity() {
        if (!activeProductData) return;
        document.getElementById('formReturnQty').value = activeProductData.max_allowed;
        validateFormQuantity();
    }

    function validateFormQuantity() {
        const qtyInput = document.getElementById('formReturnQty');
        const submitBtn = document.getElementById('formSubmitBtn');
        const errElem = document.getElementById('formQtyError');
        const hintElem = document.getElementById('formQtyHint');
        const calcBreakdown = document.getElementById('dispCalcBreakdown');
        const totalRefund = document.getElementById('dispTotalRefund');
        const newStockPreview = document.getElementById('dispNewStockPreview');

        if (!activeProductData) {
            resetReturnCalculation();
            return;
        }

        const enteredQty = parseInt(qtyInput.value, 10) || 0;
        let hasError = false;
        let errorMsg = '';

        if (!activeProductData.in_stock || activeProductData.stock <= 0) {
            hasError = true;
            errorMsg = 'This product currently has 0 units in stock. Return rejected.';
        } else if (enteredQty <= 0) {
            hasError = true;
            errorMsg = 'Return quantity must be at least 1 unit.';
        } else if (enteredQty > activeProductData.stock) {
            hasError = true;
            errorMsg = `Return quantity (${enteredQty}) exceeds available stock in inventory (${activeProductData.stock} units).`;
        } else if (enteredQty > activeProductData.rem_qty) {
            hasError = true;
            errorMsg = `Return quantity (${enteredQty}) exceeds remaining sold quantity (${activeProductData.rem_qty} units).`;
        }

        if (hasError) {
            errElem.textContent = errorMsg;
            errElem.classList.remove('d-none');
            hintElem.classList.add('d-none');
            qtyInput.classList.add('is-invalid');
            submitBtn.disabled = true;
            calcBreakdown.textContent = '0 × Rs. 0.00';
            totalRefund.textContent = 'Rs. 0.00';
            newStockPreview.textContent = '-';
        } else {
            errElem.classList.add('d-none');
            hintElem.classList.remove('d-none');
            qtyInput.classList.remove('is-invalid');
            submitBtn.disabled = false;

            const refundVal = enteredQty * activeProductData.sale_price;
            calcBreakdown.textContent = enteredQty + ' × Rs. ' + activeProductData.sale_price.toFixed(2);
            totalRefund.textContent = 'Rs. ' + refundVal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            newStockPreview.textContent = (activeProductData.stock + enteredQty) + ' units (Restocked)';
        }
    }

    function resetReturnCalculation() {
        document.getElementById('dispCalcBreakdown').textContent = '0 × Rs. 0.00';
        document.getElementById('dispTotalRefund').textContent = 'Rs. 0.00';
        document.getElementById('dispNewStockPreview').textContent = '-';
        document.getElementById('formQtyError').classList.add('d-none');
        document.getElementById('formQtyHint').classList.remove('d-none');
        document.getElementById('formReturnQty').classList.remove('is-invalid');
        document.getElementById('formSubmitBtn').disabled = true;
    }

    // Auto-select product on page load if preselected_sale_id is set
    window.addEventListener('DOMContentLoaded', () => {
        if (preselectedSaleId > 0) {
            selectSoldProduct(preselectedSaleId);
        }
    });

    // Single-tab / in-page Return Slip printing via hidden iframe
    let printSlipLock = false;
    function printReturnSlip(returnId) {
        if (!returnId || isNaN(returnId) || returnId <= 0) return;
        if (printSlipLock) return;
        printSlipLock = true;
        setTimeout(() => { printSlipLock = false; }, 1500);

        let printIframe = document.getElementById('returnPrintFrame');
        if (!printIframe) {
            printIframe = document.createElement('iframe');
            printIframe.id = 'returnPrintFrame';
            printIframe.name = 'returnPrintFrame';
            printIframe.style.position = 'fixed';
            printIframe.style.top = '-9999px';
            printIframe.style.left = '-9999px';
            printIframe.style.width = '1px';
            printIframe.style.height = '1px';
            printIframe.style.opacity = '0';
            printIframe.style.pointerEvents = 'none';
            printIframe.style.border = 'none';
            document.body.appendChild(printIframe);
        }

        printIframe.onload = function() {
            try {
                if (printIframe.contentWindow) {
                    printIframe.contentWindow.focus();
                    printIframe.contentWindow.print();
                }
            } catch (e) {
                console.error('Print dialog failed:', e);
            }
        };

        printIframe.src = 'print_customer_return.php?id=' + encodeURIComponent(returnId);
    }
</script>
</body>
</html>

<?php
/**
 * Supplier Khata (Individual Wholesaler Credit Ledger)
 * Abbas Wholesale / Irshad Super Store
 * Shows detailed credit purchases, payments, and chronological running ledger for a specific supplier.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$supplier_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($supplier_id <= 0) {
    header("Location: wholesale_khata.php");
    exit;
}

// Handle POST Delete Khata Data
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_khata_data') {
    $post_supplier_id = (int)($_POST['supplier_id'] ?? 0);
    if ($post_supplier_id > 0 && $post_supplier_id === $supplier_id) {
        // Recalculate Current Due from the database before deleting
        $stats = getSupplierKhataStats($pdo, $supplier_id);
        $check_due = (float)$stats['current_due'];
        if ($check_due > 0.0001) {
            $due_formatted = number_format($check_due, 2);
            header("Location: supplier_khata.php?id={$supplier_id}&error=" . urlencode("Cannot Delete Khata Data: This supplier still has an outstanding due amount of Rs. {$due_formatted}. Please clear the full balance before deleting the Khata records."));
            exit;
        }

        try {
            $pdo->beginTransaction();

            $stmt_del_ret_items = $pdo->prepare("DELETE FROM supplier_return_items WHERE supplier_id = :sid");
            $stmt_del_ret_items->execute([':sid' => $supplier_id]);

            $stmt_del_returns = $pdo->prepare("DELETE FROM supplier_returns WHERE supplier_id = :sid");
            $stmt_del_returns->execute([':sid' => $supplier_id]);

            $stmt_del_items = $pdo->prepare("DELETE FROM supplier_purchase_items WHERE supplier_id = :sid OR purchase_id IN (SELECT id FROM (SELECT id FROM supplier_purchases WHERE supplier_id = :sid2) AS tmp_purch)");
            $stmt_del_items->execute([':sid' => $supplier_id, ':sid2' => $supplier_id]);

            $stmt_del_purch = $pdo->prepare("DELETE FROM supplier_purchases WHERE supplier_id = :sid");
            $stmt_del_purch->execute([':sid' => $supplier_id]);

            $stmt_del_pay = $pdo->prepare("DELETE FROM supplier_payments WHERE supplier_id = :sid");
            $stmt_del_pay->execute([':sid' => $supplier_id]);

            $pdo->commit();

            header("Location: supplier_khata.php?id={$supplier_id}&msg=" . urlencode("All Khata transaction data has been permanently deleted."));
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            header("Location: supplier_khata.php?id={$supplier_id}&error=" . urlencode("Database error: " . $e->getMessage()));
            exit;
        }
    }
}

// Flash notifications
$msg = trim($_GET['msg'] ?? '');
$error = trim($_GET['error'] ?? '');

// Filter params
$filter_from = trim($_GET['from_date'] ?? '');
$filter_to   = trim($_GET['to_date'] ?? '');
$filter_month = trim($_GET['month'] ?? '');

if (!empty($filter_month)) {
    $filter_from = $filter_month . '-01';
    $filter_to   = date('Y-m-t', strtotime($filter_from));
}

$db_error = "";
$supplier = null;
$purchases = [];
$purchase_items = [];
$returned_items = [];
$payments = [];
$ledger_entries = [];

$total_purchases    = 0.00;
$total_returns      = 0.00;
$adjusted_purchases = 0.00;
$total_paid         = 0.00;
$current_due        = 0.00;

try {
    // 1. Fetch Supplier Info
    $stmt_supp = $pdo->prepare("SELECT id, name, phone, address, notes, created_at FROM supplier_accounts WHERE id = :id");
    $stmt_supp->execute([':id' => $supplier_id]);
    $supplier = $stmt_supp->fetch();

    if (!$supplier) {
        header("Location: wholesale_khata.php?error=" . urlencode("Wholesale supplier record not found."));
        exit;
    }

    // 2. Calculate Khata Lifetime & Current Totals
    $stats = getSupplierKhataStats($pdo, $supplier_id);
    $total_purchases    = (float)$stats['total_purchases'];
    $total_returns      = (float)$stats['total_returns'];
    $adjusted_purchases = (float)$stats['adjusted_purchases'];
    $total_paid         = (float)$stats['total_paid'];
    $current_due        = (float)$stats['current_due'];

    // 3. Date Filter SQL setup
    $p_date_filter  = "";
    $r_date_filter  = "";
    $pm_date_filter = "";
    $filter_params  = [':sid' => $supplier_id];

    if (!empty($filter_from) && !empty($filter_to)) {
        $p_date_filter  = " AND purchase_date BETWEEN :d_from AND :d_to ";
        $r_date_filter  = " AND return_date BETWEEN :d_from AND :d_to ";
        $pm_date_filter = " AND payment_date BETWEEN :d_from AND :d_to ";
        $filter_params[':d_from'] = $filter_from;
        $filter_params[':d_to']   = $filter_to;
    } elseif (!empty($filter_from)) {
        $p_date_filter  = " AND purchase_date >= :d_from ";
        $r_date_filter  = " AND return_date >= :d_from ";
        $pm_date_filter = " AND payment_date >= :d_from ";
        $filter_params[':d_from'] = $filter_from;
    } elseif (!empty($filter_to)) {
        $p_date_filter  = " AND purchase_date <= :d_to ";
        $r_date_filter  = " AND return_date <= :d_to ";
        $pm_date_filter = " AND payment_date <= :d_to ";
        $filter_params[':d_to'] = $filter_to;
    }

    // 4. Fetch Purchases
    $stmt_p = $pdo->prepare("SELECT id, supplier_id, invoice_no, purchase_date, total_amount, notes, created_at 
        FROM supplier_purchases 
        WHERE supplier_id = :sid $p_date_filter 
        ORDER BY purchase_date ASC, id ASC");
    $stmt_p->execute($filter_params);
    $purchases = $stmt_p->fetchAll();

    // 5. Fetch Itemized Purchase Items (For Detailed Purchase History)
    $stmt_pi = $pdo->prepare("SELECT pi.*, p.purchase_date, p.invoice_no 
        FROM supplier_purchase_items pi
        JOIN supplier_purchases p ON pi.purchase_id = p.id
        WHERE p.supplier_id = :sid $p_date_filter 
        ORDER BY p.purchase_date DESC, pi.id DESC");
    $stmt_pi->execute($filter_params);
    $purchase_items = $stmt_pi->fetchAll();

    // 5b. Fetch Itemized Products Returned to Wholesale (Requirement 9)
    $stmt_sri = $pdo->prepare("SELECT sri.*, sr.return_no, sr.return_date, sr.return_time, sr.notes AS return_notes, sr.id AS return_main_id, sp.invoice_no AS orig_invoice_no
        FROM supplier_return_items sri
        JOIN supplier_returns sr ON sri.return_id = sr.id
        LEFT JOIN supplier_purchases sp ON sri.purchase_id = sp.id
        WHERE sri.supplier_id = :sid $r_date_filter 
        ORDER BY sr.return_date DESC, sr.id DESC, sri.id DESC");
    $stmt_sri->execute($filter_params);
    $returned_items = $stmt_sri->fetchAll();

    // 6. Fetch Payments
    $stmt_pm = $pdo->prepare("SELECT id, supplier_id, amount, payment_date, payment_time, payment_method, reference_note, created_at 
        FROM supplier_payments 
        WHERE supplier_id = :sid $pm_date_filter 
        ORDER BY payment_date ASC, payment_time ASC, id ASC");
    $stmt_pm->execute($filter_params);
    $payments = $stmt_pm->fetchAll();

    // 7. Build Chronological Unified Running Ledger (Requirement 10)
    // Note: For accurate running balance throughout history, we fetch all events chronologically
    $stmt_all_p = $pdo->prepare("SELECT id, invoice_no, purchase_date, total_amount, notes, created_at 
        FROM supplier_purchases 
        WHERE supplier_id = :sid 
        ORDER BY purchase_date ASC, id ASC");
    $stmt_all_p->execute([':sid' => $supplier_id]);
    $all_purchases = $stmt_all_p->fetchAll();

    $stmt_all_r = $pdo->prepare("SELECT id, return_no, return_date, return_time, total_amount, notes, created_at 
        FROM supplier_returns 
        WHERE supplier_id = :sid 
        ORDER BY return_date ASC, return_time ASC, id ASC");
    $stmt_all_r->execute([':sid' => $supplier_id]);
    $all_returns = $stmt_all_r->fetchAll();

    $stmt_all_pm = $pdo->prepare("SELECT id, amount, payment_date, payment_time, payment_method, reference_note, created_at 
        FROM supplier_payments 
        WHERE supplier_id = :sid 
        ORDER BY payment_date ASC, payment_time ASC, id ASC");
    $stmt_all_pm->execute([':sid' => $supplier_id]);
    $all_payments = $stmt_all_pm->fetchAll();

    $raw_events = [];

    // Map Purchases
    foreach ($all_purchases as $p) {
        $ts = strtotime($p['purchase_date'] . ' 00:00:00');
        $amt = (float)$p['total_amount'];
        $raw_events[] = [
            'type'        => 'purchase',
            'id'          => $p['id'],
            'timestamp'   => $ts,
            'date'        => $p['purchase_date'],
            'ref_no'      => $p['invoice_no'],
            'description' => "Credit Purchase - Invoice #" . htmlspecialchars($p['invoice_no']),
            'notes'       => $p['notes'],
            'purchase'    => $amt,
            'return'      => 0.00,
            'payment'     => 0.00,
            'impact'      => $amt
        ];
    }

    // Map Returns (Requirement 10)
    foreach ($all_returns as $r) {
        $ts = strtotime($r['return_date'] . ' ' . $r['return_time']);
        $amt = (float)$r['total_amount'];
        $raw_events[] = [
            'type'        => 'return',
            'id'          => $r['id'],
            'timestamp'   => $ts,
            'date'        => $r['return_date'],
            'ref_no'      => $r['return_no'],
            'description' => "Product Return - Ref #" . htmlspecialchars($r['return_no']),
            'notes'       => $r['notes'],
            'purchase'    => 0.00,
            'return'      => $amt,
            'payment'     => 0.00,
            'impact'      => -$amt
        ];
    }

    // Map Payments
    foreach ($all_payments as $pm) {
        $ts = strtotime($pm['payment_date'] . ' ' . $pm['payment_time']);
        $amt = (float)$pm['amount'];
        $raw_events[] = [
            'type'        => 'payment',
            'id'          => $pm['id'],
            'timestamp'   => $ts,
            'date'        => $pm['payment_date'],
            'ref_no'      => $pm['payment_method'],
            'description' => "Payment Made (" . htmlspecialchars($pm['payment_method']) . ")",
            'notes'       => $pm['reference_note'],
            'purchase'    => 0.00,
            'return'      => 0.00,
            'payment'     => $amt,
            'impact'      => -$amt
        ];
    }

    // Sort chronologically (purchases, then returns, then payments if same timestamp)
    usort($raw_events, function($a, $b) {
        if ($a['timestamp'] === $b['timestamp']) {
            $order = ['purchase' => 1, 'return' => 2, 'payment' => 3];
            return ($order[$a['type']] ?? 2) <=> ($order[$b['type']] ?? 2);
        }
        return $a['timestamp'] <=> $b['timestamp'];
    });

    // Compute running balance
    $running_bal = 0.00;
    foreach ($raw_events as &$ev) {
        $running_bal += $ev['impact'];
        $ev['running_balance'] = max(0.00, $running_bal);

        // Apply display filter if date filter is active
        $ev_date = $ev['date'];
        $include = true;
        if (!empty($filter_from) && $ev_date < $filter_from) {
            $include = false;
        }
        if (!empty($filter_to) && $ev_date > $filter_to) {
            $include = false;
        }

        if ($include) {
            $ledger_entries[] = $ev;
        }
    }
    unset($ev);

    // 8. Fetch products catalog for the Add Purchase modal
    $stmt_prods = $pdo->query("SELECT id, name, barcode, buying_price, quantity FROM products ORDER BY name ASC");
    $products_list = $stmt_prods->fetchAll();

} catch (PDOException $e) {
    $db_error = "Database Error: " . $e->getMessage();
}

$brand_title = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
$is_cleared = ($current_due <= 0.0001);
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
    <title><?= htmlspecialchars($supplier['name'] ?? 'Supplier') ?> - Wholesale Khata Ledger</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .supplier-header-banner {
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #ffffff;
            border-radius: 18px;
            padding: 2rem 2.25rem;
            margin-bottom: 2rem;
            box-shadow: 0 10px 25px -5px rgba(15, 23, 42, 0.25);
            position: relative;
            overflow: hidden;
        }
        .supplier-header-banner::after {
            content: "";
            position: absolute;
            top: -60%;
            right: -10%;
            width: 320px;
            height: 320px;
            background: radial-gradient(circle, rgba(234, 88, 12, 0.15) 0%, rgba(234, 88, 12, 0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }
        .khata-summary-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.35rem 1.5rem;
            box-shadow: 0 4px 6px -1px rgba(0,0,0,0.03);
            position: relative;
            overflow: hidden;
            transition: transform 0.2s ease;
        }
        .khata-summary-card:hover {
            transform: translateY(-2px);
        }
        .khata-summary-card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: var(--summary-color, #4f46e5);
        }
        .summary-icon-wrapper {
            width: 46px;
            height: 46px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.35rem;
        }
        .nav-tabs-supplier .nav-link {
            font-weight: 700;
            color: #64748b;
            border: none;
            border-bottom: 3px solid transparent;
            padding: 12px 20px;
            font-size: 0.925rem;
            transition: all 0.2s ease;
        }
        .nav-tabs-supplier .nav-link:hover {
            color: #ea580c;
        }
        .nav-tabs-supplier .nav-link.active {
            color: #ea580c;
            background: transparent;
            border-bottom: 3px solid #ea580c;
        }
        .table-supplier-khata th {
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
        .table-supplier-khata td {
            padding: 13px 14px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.885rem;
        }
        .table-supplier-khata tbody tr:hover {
            background-color: #fbfcfe;
        }
        .running-balance-pill {
            display: inline-block;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 0.85rem;
        }
        .running-balance-pill.due-active {
            background: #fff7ed;
            color: #ea580c;
            border: 1px solid #fed7aa;
        }
        .running-balance-pill.due-zero {
            background: #ecfdf5;
            color: #059669;
            border: 1px solid #a7f3d0;
        }
        .product-item-row {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            padding: 10px 14px;
            margin-bottom: 10px;
        }
        @media print {
            .navbar, .btn-no-print, .filter-card, .nav-tabs-supplier {
                display: none !important;
            }
            body {
                background: #ffffff !important;
            }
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

        <?php if (!empty($error) || !empty($db_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 shadow-sm rounded-3 mb-4" role="alert">
                <i class="bi bi-exclamation-triangle-fill fs-5 text-danger"></i>
                <div class="fw-medium"><?= htmlspecialchars($error ?: $db_error) ?></div>
                <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Top Navigation Breadcrumbs / Return Link -->
        <div class="d-flex justify-content-between align-items-center mb-3">
            <a href="wholesale_khata.php" class="text-decoration-none fw-semibold text-muted d-inline-flex align-items-center gap-1 small">
                <i class="bi bi-arrow-left"></i> Back to Wholesale Khata
            </a>
            <div class="d-flex gap-2 btn-no-print">
                <a href="print_supplier_khata.php?id=<?= $supplier_id ?>" target="_blank" class="btn btn-outline-dark btn-sm rounded-3 d-inline-flex align-items-center gap-1">
                    <i class="bi bi-printer"></i> Print Khata
                </a>
            </div>
        </div>

        <!-- Supplier Info Banner -->
        <div class="supplier-header-banner">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <div class="d-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill bg-white bg-opacity-10 text-warning mb-2" style="font-size: 0.8rem; font-weight: 600; text-transform: uppercase;">
                        <i class="bi bi-truck"></i> Wholesale Supplier Ledger
                    </div>
                    <h2 class="fw-bold mb-1 text-white"><?= htmlspecialchars($supplier['name']) ?></h2>
                    <div class="d-flex flex-wrap align-items-center gap-4 text-white-50 mt-2" style="font-size: 0.9rem;">
                        <div>
                            <i class="bi bi-telephone text-warning me-1"></i>
                            <span class="text-white"><?= !empty($supplier['phone']) ? htmlspecialchars($supplier['phone']) : 'No phone' ?></span>
                        </div>
                        <div>
                            <i class="bi bi-geo-alt text-warning me-1"></i>
                            <span class="text-white"><?= !empty($supplier['address']) ? htmlspecialchars($supplier['address']) : 'No address provided' ?></span>
                        </div>
                        <?php if (!empty($supplier['notes'])): ?>
                            <div>
                                <i class="bi bi-info-circle text-warning me-1"></i>
                                <span class="text-white"><?= htmlspecialchars($supplier['notes']) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Action Buttons -->
                <div class="d-flex flex-wrap align-items-center gap-2 btn-no-print">
                    <a href="add_supplier_purchase.php?supplier_id=<?= $supplier_id ?>" class="btn btn-warning fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm rounded-3" style="background: linear-gradient(135deg, #f59e0b 0%, #ea580c 100%); border: none; color: white;">
                        <i class="bi bi-cart-plus-fill"></i> Add Credit Purchase
                    </a>
                    <a href="supplier_return.php?supplier_id=<?= $supplier_id ?>" class="btn btn-danger fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm rounded-3" style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); border: none; color: white;">
                        <i class="bi bi-arrow-return-left"></i> Return to Wholesale
                    </a>
                    <?php if ($current_due > 0.0001): ?>
                        <button type="button" class="btn btn-success fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm rounded-3" data-bs-toggle="modal" data-bs-target="#addPaymentModal">
                            <i class="bi bi-cash-stack"></i> Add Payment
                        </button>
                    <?php else: ?>
                        <span class="btn fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm rounded-3" style="background: rgba(16, 185, 129, 0.15); border: 2px solid #10b981; color: #10b981; cursor: default;">
                            <i class="bi bi-shield-check fs-6"></i> Paid / Cleared
                        </span>
                        <button type="button" class="btn btn-danger fw-bold d-inline-flex align-items-center gap-2 px-3 py-2 shadow-sm rounded-3" data-bs-toggle="modal" data-bs-target="#deleteKhataDataModal">
                            <i class="bi bi-trash3-fill"></i> Delete Khata Data
                        </button>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- 4 Summary Cards (Requirement 18 - Dynamic From Database) -->
        <div class="row g-3 mb-4">

            <!-- 1. Total Purchases -->
            <div class="col-12 col-md-3">
                <div class="khata-summary-card" style="--summary-color: #6366f1;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Total Purchase</div>
                            <div class="fs-4 fw-bold text-dark mb-0">
                                Rs. <?= number_format($total_purchases, 2) ?>
                            </div>
                            <div class="mt-2 text-muted small">
                                <i class="bi bi-box-seam me-1"></i> Lifetime credit orders
                            </div>
                        </div>
                        <div class="summary-icon-wrapper" style="background: #eef2ff; color: #4f46e5;">
                            <i class="bi bi-cart-check-fill"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 2. Total Returns (Requirement 18) -->
            <div class="col-12 col-md-3">
                <div class="khata-summary-card" style="--summary-color: #ef4444;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Total Returns</div>
                            <div class="fs-4 fw-bold text-danger mb-0">
                                Rs. <?= number_format($total_returns, 2) ?>
                            </div>
                            <div class="mt-2 text-muted small">
                                <i class="bi bi-arrow-return-left me-1"></i> <?= count($returned_items) ?> returned item(s)
                            </div>
                        </div>
                        <div class="summary-icon-wrapper" style="background: #fef2f2; color: #ef4444;">
                            <i class="bi bi-arrow-return-left"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 3. Total Paid -->
            <div class="col-12 col-md-3">
                <div class="khata-summary-card" style="--summary-color: #10b981;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Total Paid</div>
                            <div class="fs-4 fw-bold text-success mb-0">
                                Rs. <?= number_format($total_paid, 2) ?>
                            </div>
                            <div class="mt-2 text-muted small">
                                <i class="bi bi-check2-circle me-1"></i> Total payments cleared
                            </div>
                        </div>
                        <div class="summary-icon-wrapper" style="background: #ecfdf5; color: #10b981;">
                            <i class="bi bi-cash-coin"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- 4. Current Due (Amount Payable) -->
            <div class="col-12 col-md-3">
                <div class="khata-summary-card" style="--summary-color: <?= $is_cleared ? '#10b981' : '#ea580c' ?>;">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <div class="text-muted fw-semibold small text-uppercase mb-1" style="font-size: 0.75rem;">Current Due (Payable)</div>
                            <div class="fs-4 fw-bold mb-0" style="color: <?= $is_cleared ? '#059669' : '#ea580c' ?>;">
                                Rs. <?= number_format($current_due, 2) ?>
                            </div>
                            <div class="mt-2">
                                <?php if ($is_cleared): ?>
                                    <span class="badge bg-success-subtle text-success px-2 py-1 rounded-pill fw-bold" style="font-size: 0.8rem;">
                                        <i class="bi bi-shield-check"></i> PAID / CLEARED
                                    </span>
                                <?php else: ?>
                                    <span class="badge bg-danger-subtle text-danger px-2 py-1 rounded-pill fw-bold" style="font-size: 0.8rem;">
                                        <i class="bi bi-exclamation-circle-fill"></i> Due: Rs. <?= number_format($current_due, 2) ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="summary-icon-wrapper" style="background: <?= $is_cleared ? '#ecfdf5' : '#fff7ed' ?>; color: <?= $is_cleared ? '#10b981' : '#ea580c' ?>;">
                            <i class="bi <?= $is_cleared ? 'bi-patch-check-fill' : 'bi-exclamation-diamond-fill' ?>"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>


        <!-- Main Ledger Details Section (Tabs) -->
        <div class="card border-0 shadow-sm rounded-4 overflow-hidden mb-4">
            
            <div class="card-header bg-white px-4 pt-3 pb-0 border-bottom">
                <ul class="nav nav-tabs nav-tabs-supplier border-0" id="supplierKhataTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="ledger-tab" data-bs-toggle="tab" data-bs-target="#ledger-pane" type="button" role="tab" aria-controls="ledger-pane" aria-selected="true">
                            <i class="bi bi-journal-bookmark me-1"></i> Running Khata / Ledger
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="purchases-tab" data-bs-toggle="tab" data-bs-target="#purchases-pane" type="button" role="tab" aria-controls="purchases-pane" aria-selected="false">
                            <i class="bi bi-box-seam me-1"></i> Products Bought History (<?= count($purchase_items) ?>)
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="returns-tab" data-bs-toggle="tab" data-bs-target="#returns-pane" type="button" role="tab" aria-controls="returns-pane" aria-selected="false">
                            <i class="bi bi-arrow-return-left me-1"></i> Products Returned to Wholesale (<?= count($returned_items) ?>)
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="payments-tab" data-bs-toggle="tab" data-bs-target="#payments-pane" type="button" role="tab" aria-controls="payments-pane" aria-selected="false">
                            <i class="bi bi-cash-stack me-1"></i> Payment History (<?= count($payments) ?>)
                        </button>
                    </li>
                </ul>
            </div>

            <div class="card-body p-0">
                <div class="tab-content" id="supplierKhataTabContent">
                    
                    <!-- ==============================================
                         TAB 1: RUNNING KHATA / CHRONOLOGICAL LEDGER (Requirement 10)
                         ============================================== -->
                    <div class="tab-pane fade show active" id="ledger-pane" role="tabpanel" aria-labelledby="ledger-tab">
                        <div class="table-responsive">
                            <table class="table table-supplier-khata mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 120px;">Date</th>
                                        <th>Description / Transaction</th>
                                        <th class="text-end" style="width: 150px;">Purchase (+)</th>
                                        <th class="text-end" style="width: 150px;">Return (-)</th>
                                        <th class="text-end" style="width: 150px;">Payment (-)</th>
                                        <th class="text-end" style="width: 160px;">Balance (Payable)</th>
                                        <th class="text-center" style="width: 110px;">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($ledger_entries)): ?>
                                        <tr>
                                            <td colspan="7" class="text-center py-5">
                                                <div class="py-4">
                                                    <i class="bi bi-journal-x text-muted" style="font-size: 2.5rem; opacity: 0.4;"></i>
                                                    <h6 class="fw-bold text-dark mt-2 mb-1">No Ledger Transactions Recorded</h6>
                                                    <p class="text-muted small mb-0">Add a credit purchase, product return, or payment to populate this supplier ledger.</p>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($ledger_entries as $row): ?>
                                            <?php 
                                                $type = $row['type'];
                                                $bal = (float)$row['running_balance'];
                                            ?>
                                            <tr>
                                                <td class="fw-semibold text-muted">
                                                    <i class="bi bi-calendar3 me-1"></i><?= date('d M Y', strtotime($row['date'])) ?>
                                                </td>
                                                <td>
                                                    <div class="fw-bold text-dark d-flex align-items-center gap-2">
                                                        <?php if ($type === 'purchase'): ?>
                                                            <i class="bi bi-cart-check-fill text-warning"></i>
                                                        <?php elseif ($type === 'return'): ?>
                                                            <i class="bi bi-arrow-return-left text-danger"></i>
                                                        <?php else: ?>
                                                            <i class="bi bi-check-circle-fill text-success"></i>
                                                        <?php endif; ?>
                                                        <?= htmlspecialchars($row['description']) ?>
                                                    </div>
                                                    <?php if (!empty($row['notes'])): ?>
                                                        <div class="text-muted small ms-4">
                                                            <i class="bi bi-info-circle me-1"></i><?= htmlspecialchars($row['notes']) ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end fw-semibold text-dark">
                                                    <?php if ($type === 'purchase' && $row['purchase'] > 0): ?>
                                                        Rs. <?= number_format($row['purchase'], 2) ?>
                                                    <?php else: ?>
                                                        <span class="text-muted">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end fw-semibold text-danger">
                                                    <?php if ($type === 'return' && $row['return'] > 0): ?>
                                                        Rs. <?= number_format($row['return'], 2) ?>
                                                    <?php else: ?>
                                                        <span class="text-muted">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end fw-semibold text-success">
                                                    <?php if ($type === 'payment' && $row['payment'] > 0): ?>
                                                        Rs. <?= number_format($row['payment'], 2) ?>
                                                    <?php else: ?>
                                                        <span class="text-muted">—</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end">
                                                    <span class="running-balance-pill <?= $bal > 0.0001 ? 'due-active' : 'due-zero' ?>">
                                                        Rs. <?= number_format($bal, 2) ?>
                                                    </span>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($bal <= 0.0001): ?>
                                                        <span class="badge bg-success-subtle text-success rounded-pill fw-bold">Cleared</span>
                                                    <?php else: ?>
                                                        <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill fw-bold">Due</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- ==============================================
                         TAB 2: ITEMIZED PURCHASE HISTORY (PRODUCTS BOUGHT)
                         ============================================== -->
                    <div class="tab-pane fade" id="purchases-pane" role="tabpanel" aria-labelledby="purchases-tab">
                        <div class="table-responsive">
                            <table class="table table-supplier-khata mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 45px;">#</th>
                                        <th style="width: 110px;">Date</th>
                                        <th>Purchase / Invoice #</th>
                                        <th>Product Name</th>
                                        <th class="text-center" style="width: 100px;">Quantity</th>
                                        <th class="text-end" style="width: 140px;">Buying Price</th>
                                        <th class="text-end" style="width: 140px;">Total Amount</th>
                                        <th class="text-end" style="width: 100px;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($purchase_items)): ?>
                                        <tr>
                                            <td colspan="8" class="text-center py-5">
                                                <div class="py-4">
                                                    <i class="bi bi-box-seam text-muted" style="font-size: 2.5rem; opacity: 0.4;"></i>
                                                    <h6 class="fw-bold text-dark mt-2 mb-1">No Products Purchased Yet</h6>
                                                    <p class="text-muted small mb-0">Products bought on credit from this wholesaler will appear here with full itemized details.</p>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($purchase_items as $i => $item): ?>
                                            <tr>
                                                <td class="text-muted"><?= $i + 1 ?></td>
                                                <td class="text-muted fw-semibold">
                                                    <?= date('d M Y', strtotime($item['purchase_date'])) ?>
                                                </td>
                                                <td>
                                                    <span class="badge bg-light text-dark border fw-bold">
                                                        <?= htmlspecialchars($item['invoice_no']) ?>
                                                    </span>
                                                </td>
                                                <td class="fw-bold text-dark">
                                                    <i class="bi bi-box me-1 text-primary"></i>
                                                    <?= htmlspecialchars($item['product_name']) ?>
                                                </td>
                                                <td class="text-center">
                                                    <span class="badge bg-primary-subtle text-primary rounded-pill px-3 py-1 fw-bold fs-6">
                                                        <?= (int)$item['quantity'] ?>
                                                    </span>
                                                </td>
                                                <td class="text-end text-dark">
                                                    Rs. <?= number_format((float)$item['buying_price'], 2) ?>
                                                </td>
                                                <td class="text-end fw-bold" style="color: #ea580c;">
                                                    Rs. <?= number_format((float)$item['total_price'], 2) ?>
                                                </td>
                                                <td class="text-end">
                                                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="viewPurchaseInvoice(<?= (int)$item['purchase_id'] ?>)" title="View entire invoice details">
                                                        <i class="bi bi-eye"></i> View
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- ==============================================
                         TAB 3: PRODUCTS RETURNED TO WHOLESALE (Requirement 9)
                         ============================================== -->
                    <div class="tab-pane fade" id="returns-pane" role="tabpanel" aria-labelledby="returns-tab">
                        <div class="table-responsive">
                            <table class="table table-supplier-khata mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 45px;">#</th>
                                        <th style="width: 110px;">Return Date</th>
                                        <th>Return / Ref #</th>
                                        <th>Product Name</th>
                                        <th class="text-center" style="width: 110px;">Qty Returned</th>
                                        <th class="text-end" style="width: 140px;">Buying Price</th>
                                        <th class="text-end" style="width: 140px;">Return Amount</th>
                                        <th class="text-end" style="width: 120px;">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($returned_items)): ?>
                                        <tr>
                                            <td colspan="8" class="text-center py-5">
                                                <div class="py-4">
                                                    <i class="bi bi-arrow-return-left text-muted" style="font-size: 2.5rem; opacity: 0.4;"></i>
                                                    <h6 class="fw-bold text-dark mt-2 mb-1">No Products Returned to Wholesale</h6>
                                                    <p class="text-muted small mb-3">Any purchased products returned back to this supplier will appear here with complete details.</p>
                                                    <a href="supplier_return.php?supplier_id=<?= $supplier_id ?>" class="btn btn-outline-danger btn-sm rounded-3">
                                                        <i class="bi bi-arrow-return-left me-1"></i> Return Products to Wholesale
                                                    </a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($returned_items as $i => $item): ?>
                                            <tr>
                                                <td class="text-muted"><?= $i + 1 ?></td>
                                                <td class="text-muted fw-semibold">
                                                    <?= date('d M Y', strtotime($item['return_date'])) ?>
                                                    <div class="text-muted" style="font-size: 0.72rem;"><?= date('h:i A', strtotime($item['return_time'])) ?></div>
                                                </td>
                                                <td>
                                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle fw-bold">
                                                        <?= htmlspecialchars($item['return_no']) ?>
                                                    </span>
                                                    <?php if (!empty($item['orig_invoice_no'])): ?>
                                                        <div class="text-muted" style="font-size: 0.75rem;">From: <?= htmlspecialchars($item['orig_invoice_no']) ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="fw-bold text-dark">
                                                    <i class="bi bi-box me-1 text-danger"></i>
                                                    <?= htmlspecialchars($item['product_name']) ?>
                                                </td>
                                                <td class="text-center">
                                                    <span class="badge bg-danger-subtle text-danger rounded-pill px-3 py-1 fw-bold fs-6">
                                                        <?= (int)$item['quantity'] ?>
                                                    </span>
                                                </td>
                                                <td class="text-end text-dark">
                                                    Rs. <?= number_format((float)$item['buying_price'], 2) ?>
                                                </td>
                                                <td class="text-end fw-bold text-danger">
                                                    Rs. <?= number_format((float)$item['total_price'], 2) ?>
                                                </td>
                                                <td class="text-end">
                                                    <a href="print_supplier_return.php?id=<?= (int)$item['return_main_id'] ?>" target="_blank" class="btn btn-sm btn-outline-dark d-inline-flex align-items-center gap-1" title="Print Return Receipt">
                                                        <i class="bi bi-printer"></i> Print
                                                    </a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- ==============================================
                         TAB 3: PAYMENT HISTORY
                         ============================================== -->
                    <div class="tab-pane fade" id="payments-pane" role="tabpanel" aria-labelledby="payments-tab">
                        <div class="table-responsive">
                            <table class="table table-supplier-khata mb-0">
                                <thead>
                                    <tr>
                                        <th style="width: 50px;">#</th>
                                        <th style="width: 140px;">Payment Date</th>
                                        <th class="text-end" style="width: 180px;">Amount Paid (PKR)</th>
                                        <th style="width: 160px;">Payment Method</th>
                                        <th>Note / Reference</th>
                                        <th class="text-center" style="width: 120px;">Receipt</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($payments)): ?>
                                        <tr>
                                            <td colspan="6" class="text-center py-5">
                                                <div class="py-4">
                                                    <i class="bi bi-cash-stack text-muted" style="font-size: 2.5rem; opacity: 0.4;"></i>
                                                    <h6 class="fw-bold text-dark mt-2 mb-1">No Payments Recorded Yet</h6>
                                                    <p class="text-muted small mb-0">Click 'Add Payment' to record money paid to this wholesaler.</p>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php foreach ($payments as $idx => $pm): ?>
                                            <tr>
                                                <td class="text-muted"><?= $idx + 1 ?></td>
                                                <td class="text-muted fw-semibold">
                                                    <i class="bi bi-calendar3 me-1"></i><?= date('d M Y', strtotime($pm['payment_date'])) ?>
                                                    <div class="small text-muted"><?= date('h:i A', strtotime($pm['payment_time'])) ?></div>
                                                </td>
                                                <td class="text-end fw-bold text-success fs-6">
                                                    Rs. <?= number_format((float)$pm['amount'], 2) ?>
                                                </td>
                                                <td>
                                                    <span class="badge bg-light text-dark border px-2 py-1">
                                                        <i class="bi bi-wallet2 me-1 text-primary"></i> <?= htmlspecialchars($pm['payment_method']) ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php if (!empty($pm['reference_note'])): ?>
                                                        <span class="text-dark"><?= htmlspecialchars($pm['reference_note']) ?></span>
                                                    <?php else: ?>
                                                        <span class="text-muted fst-italic">Payment acknowledged</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <span class="badge bg-success-subtle text-success rounded-pill fw-bold">
                                                        <i class="bi bi-check-circle-fill me-1"></i> Recorded
                                                    </span>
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
        </div>

    </div>
</main>

<!-- ============================================================
     MODAL: ADD CREDIT PURCHASE
     ============================================================ -->
<div class="modal fade" id="addPurchaseModal" tabindex="-1" aria-labelledby="addPurchaseModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST" id="purchaseForm">
                <input type="hidden" name="action" value="add_purchase">
                <input type="hidden" name="supplier_id" value="<?= $supplier_id ?>">
                <input type="hidden" name="redirect_to" value="supplier_khata.php?id=<?= $supplier_id ?>">
                <div class="modal-header bg-dark text-white border-bottom py-3 px-4 rounded-top-4">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-cart-plus-fill text-warning fs-5"></i>
                        <div>
                            <h5 class="modal-title fw-bold text-white mb-0" id="addPurchaseModalLabel">
                                Add Credit Purchase — <?= htmlspecialchars($supplier['name']) ?>
                            </h5>
                            <span class="small text-white-50" style="font-size: 0.775rem;">Enter products bought on credit to update inventory and supplier due balance</span>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    
                    <!-- Header Info Row -->
                    <div class="row g-3 mb-4 p-3 bg-light rounded-3 border">
                        <div class="col-12 col-sm-6">
                            <label class="form-label fw-semibold text-dark">Purchase Date <span class="text-danger">*</span></label>
                            <input type="date" name="purchase_date" class="form-control rounded-3" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-12 col-sm-6">
                            <label class="form-label fw-semibold text-dark">Invoice / Bill # (Optional)</label>
                            <input type="text" name="invoice_no" class="form-control rounded-3" placeholder="Auto-generated if left blank">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold text-dark">Notes / Reference (Optional)</label>
                            <input type="text" name="notes" class="form-control rounded-3" placeholder="e.g. Received via Bilty #1234, 30 days credit">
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
     MODAL: ADD PAYMENT
     ============================================================ -->
<?php if ($current_due > 0.0001): ?>
<div class="modal fade" id="addPaymentModal" tabindex="-1" aria-labelledby="addPaymentModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <form action="supplier_action.php" method="POST">
                <input type="hidden" name="action" value="add_payment">
                <input type="hidden" name="supplier_id" value="<?= $supplier_id ?>">
                <input type="hidden" name="redirect_to" value="supplier_khata.php?id=<?= $supplier_id ?>">
                <div class="modal-header bg-success text-white border-bottom py-3 px-4 rounded-top-4">
                    <h5 class="modal-title fw-bold text-white d-flex align-items-center gap-2" id="addPaymentModalLabel">
                        <i class="bi bi-cash-stack"></i> Record Payment to <?= htmlspecialchars($supplier['name']) ?>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    
                    <div class="alert alert-warning py-2 px-3 small rounded-3 mb-3">
                        Current Outstanding Due: <strong>Rs. <?= number_format($current_due, 2) ?></strong>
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
                            <input type="number" step="0.01" min="0.01" name="amount" class="form-control form-control-lg rounded-end-3 fw-bold text-success" value="<?= $current_due > 0 ? number_format($current_due, 2, '.', '') : '' ?>" placeholder="0.00" required>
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
<?php endif; ?>

<!-- ============================================================
     MODAL: VIEW PURCHASE INVOICE MODAL
     ============================================================ -->
<div class="modal fade" id="invoiceDetailsModal" tabindex="-1" aria-labelledby="invoiceDetailsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow rounded-4">
            <div class="modal-header bg-light border-bottom py-3 px-4 rounded-top-4">
                <h5 class="modal-title fw-bold text-dark d-flex align-items-center gap-2" id="invoiceDetailsModalLabel">
                    <i class="bi bi-receipt text-primary"></i> Purchase Invoice Details
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4" id="invoiceModalBody">
                <div class="text-center py-4 text-muted">Loading invoice details...</div>
            </div>
            <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4">
                <button type="button" class="btn btn-secondary rounded-3 px-3" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- ============================================================
     MODAL: DELETE ALL KHATA DATA CONFIRMATION
     ============================================================ -->
<?php if ($current_due <= 0.0001): ?>
<div class="modal fade" id="deleteKhataDataModal" tabindex="-1" aria-labelledby="deleteKhataDataModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4 overflow-hidden">
            <form action="supplier_action.php" method="POST">
                <input type="hidden" name="action" value="delete_khata_data">
                <input type="hidden" name="supplier_id" value="<?= $supplier_id ?>">
                <input type="hidden" name="redirect_to" value="supplier_khata.php?id=<?= $supplier_id ?>">
                <div class="modal-header bg-danger text-white border-0 py-3 px-4">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
                        <h5 class="modal-title fw-bold text-white mb-0" id="deleteKhataDataModalLabel">
                            Delete All Khata Data?
                        </h5>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body p-4">
                    <p class="text-dark fs-6 mb-0">
                        This will permanently delete this supplier's purchase history, payment history and running ledger. This action cannot be undone.
                    </p>
                </div>
                <div class="modal-footer bg-light border-top py-3 px-4 rounded-bottom-4">
                    <button type="button" class="btn btn-secondary rounded-3 px-4" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger fw-bold rounded-3 px-4 d-inline-flex align-items-center gap-2">
                        <i class="bi bi-trash3-fill"></i> Delete Permanently
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Bootstrap 5 JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<script>
const AVAILABLE_PRODUCTS = <?= json_encode($products_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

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
                <label class="form-label small fw-semibold text-muted mb-1">Product</label>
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
                <label class="form-label small fw-semibold text-muted mb-1">Total</label>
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

// AJAX View Invoice Items
function viewPurchaseInvoice(purchaseId) {
    const modalEl = document.getElementById('invoiceDetailsModal');
    const modalBody = document.getElementById('invoiceModalBody');
    modalBody.innerHTML = '<div class="text-center py-4 text-muted"><div class="spinner-border text-primary spinner-border-sm me-2"></div> Loading invoice...</div>';

    const modal = new bootstrap.Modal(modalEl);
    modal.show();

    const formData = new FormData();
    formData.append('action', 'get_purchase_details');
    formData.append('purchase_id', purchaseId);

    fetch('supplier_action.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            modalBody.innerHTML = `<div class="alert alert-danger mb-0">${data.message}</div>`;
            return;
        }

        const p = data.purchase;
        const items = data.items || [];

        let itemsHtml = '';
        items.forEach((it, idx) => {
            itemsHtml += `
                <tr>
                    <td class="text-muted">${idx + 1}</td>
                    <td class="fw-bold">${it.product_name}</td>
                    <td class="text-center">${it.quantity}</td>
                    <td class="text-end">Rs. ${parseFloat(it.buying_price).toFixed(2)}</td>
                    <td class="text-end fw-bold">Rs. ${parseFloat(it.total_price).toFixed(2)}</td>
                </tr>
            `;
        });

        modalBody.innerHTML = `
            <div class="mb-3 p-3 bg-light rounded-3 d-flex justify-content-between align-items-center">
                <div>
                    <h6 class="fw-bold text-dark mb-1">Invoice: ${p.invoice_no}</h6>
                    <div class="small text-muted">Purchase Date: ${p.purchase_date}</div>
                </div>
                <div class="text-end">
                    <span class="small text-muted d-block">Total Value</span>
                    <span class="fs-5 fw-bold" style="color: #ea580c;">Rs. ${parseFloat(p.total_amount).toFixed(2)}</span>
                </div>
            </div>
            ${p.notes ? `<div class="mb-3 small text-muted"><strong>Notes:</strong> ${p.notes}</div>` : ''}
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0">
                    <thead class="table-light">
                        <tr>
                            <th style="width: 40px;">#</th>
                            <th>Product Name</th>
                            <th class="text-center" style="width: 90px;">Quantity</th>
                            <th class="text-end" style="width: 120px;">Price</th>
                            <th class="text-end" style="width: 130px;">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${itemsHtml}
                    </tbody>
                </table>
            </div>
        `;
    })
    .catch(err => {
        modalBody.innerHTML = `<div class="alert alert-danger mb-0">Failed to load invoice details: ${err.message}</div>`;
    });
}

// Auto init first purchase row on open
document.addEventListener('DOMContentLoaded', function() {
    const addPurchaseModalEl = document.getElementById('addPurchaseModal');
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

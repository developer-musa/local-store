<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

$customer_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($customer_id <= 0) {
    header("Location: customer_credits.php");
    exit;
}

$db_error = "";
$customer = null;
$credit_transactions = [];
$credit_payments = [];
$ledger_entries = [];

$total_credit = 0.00;
$total_paid = 0.00;
$due_amount = 0.00;

try {
    // 1. Fetch Customer Record
    $stmt_cust = $pdo->prepare("SELECT id, name, phone, address, created_at FROM customers WHERE id = :id");
    $stmt_cust->execute([':id' => $customer_id]);
    $customer = $stmt_cust->fetch();

    if (!$customer) {
        header("Location: customer_credits.php");
        exit;
    }

    // 2. Fetch Product Credit Transactions
    $stmt_cr = $pdo->prepare("SELECT 
        id, sale_id, product_id, product_name, quantity, returned_quantity, 
        (quantity - returned_quantity) AS active_qty,
        sale_price, total_amount, transaction_type, transaction_date, transaction_time, created_at
        FROM credit_transactions 
        WHERE customer_id = :cid 
        ORDER BY transaction_date ASC, transaction_time ASC, id ASC");
    $stmt_cr->execute([':cid' => $customer_id]);
    $credit_transactions = $stmt_cr->fetchAll();

    // 3. Fetch Payments
    $stmt_pm = $pdo->prepare("SELECT 
        id, amount, payment_date, payment_time, note, created_at
        FROM credit_payments 
        WHERE customer_id = :cid 
        ORDER BY payment_date ASC, payment_time ASC, id ASC");
    $stmt_pm->execute([':cid' => $customer_id]);
    $credit_payments = $stmt_pm->fetchAll();

    // 4. Calculate Khata Totals (Active Balance Summary with Zero-Reset on Full Settlement)
    $stats = getCustomerKhataStats($pdo, $customer_id);
    $total_credit = (float)$stats['total_credit'];
    $total_paid   = (float)$stats['total_paid'];
    $due_amount   = (float)$stats['due_amount'];

    // 5. Build Unified DigiKhata Chronological Ledger with Running Balance
    $raw_events = [];

    // Credit Transactions
    foreach ($credit_transactions as $tx) {
        $timestamp = strtotime($tx['transaction_date'] . ' ' . $tx['transaction_time']);
        $orig_qty = (int)$tx['quantity'];
        $ret_qty = (int)$tx['returned_quantity'];
        $active_qty = $orig_qty - $ret_qty;
        $price = (float)$tx['sale_price'];
        $orig_amt = $orig_qty * $price;

        $raw_events[] = [
            'type'        => 'credit',
            'timestamp'   => $timestamp,
            'date'        => $tx['transaction_date'],
            'time'        => $tx['transaction_time'],
            'title'       => $tx['product_name'],
            'subtitle'    => "Qty: $orig_qty @ Rs " . number_format($price, 2) . ($ret_qty > 0 ? " (Returned: $ret_qty)" : ""),
            'credit_amt'  => $orig_amt,
            'debit_amt'   => 0.00,
            'net_impact'  => $orig_amt,
            'status'      => $ret_qty >= $orig_qty ? 'full_return' : ($ret_qty > 0 ? 'partial_return' : 'active')
        ];

        // If returned units exist, show return adjustment as separate credit reduction entry
        if ($ret_qty > 0) {
            $ret_amt = $ret_qty * $price;
            $raw_events[] = [
                'type'        => 'return',
                'timestamp'   => $timestamp + 1, // slight offset to order after sale
                'date'        => $tx['transaction_date'],
                'time'        => $tx['transaction_time'],
                'title'       => "Product Return: " . $tx['product_name'],
                'subtitle'    => "Returned $ret_qty unit(s) @ Rs " . number_format($price, 2),
                'credit_amt'  => 0.00,
                'debit_amt'   => $ret_amt,
                'net_impact'  => -$ret_amt,
                'status'      => 'return'
            ];
        }
    }

    // Payments
    foreach ($credit_payments as $pm) {
        $timestamp = strtotime($pm['payment_date'] . ' ' . $pm['payment_time']);
        $amt = (float)$pm['amount'];
        $raw_events[] = [
            'type'        => 'payment',
            'timestamp'   => $timestamp,
            'date'        => $pm['payment_date'],
            'time'        => $pm['payment_time'],
            'title'       => "Payment Received (Jama)",
            'subtitle'    => !empty($pm['note']) ? htmlspecialchars($pm['note']) : "Cash / Bank Receipt",
            'credit_amt'  => 0.00,
            'debit_amt'   => $amt,
            'net_impact'  => -$amt,
            'status'      => 'paid'
        ];
    }

    // Sort all events chronologically (credits processed before returns and payments if same timestamp)
    usort($raw_events, function($a, $b) {
        if ($a['timestamp'] === $b['timestamp']) {
            $type_order = ['credit' => 1, 'return' => 2, 'payment' => 3];
            $order_a = $type_order[$a['type']] ?? 2;
            $order_b = $type_order[$b['type']] ?? 2;
            return $order_a <=> $order_b;
        }
        return $a['timestamp'] <=> $b['timestamp'];
    });

    // Compute Running Balance for each event
    $running_balance = 0.00;
    foreach ($raw_events as $event) {
        $running_balance += $event['net_impact'];
        $event['running_balance'] = max(0.00, $running_balance);
        $ledger_entries[] = $event;
    }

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
    <title><?= htmlspecialchars($customer['name'] ?? 'Customer') ?> - Khata Ledger</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .khata-header-card {
            background: linear-gradient(135deg, #1e1b4b 0%, #312e81 100%);
            color: #ffffff;
            border-radius: 16px;
            padding: 1.75rem;
            box-shadow: 0 10px 25px -5px rgba(49, 46, 129, 0.25);
        }
        .khata-stat-pill {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: 12px;
            padding: 12px 18px;
        }
        .nav-tabs-khata .nav-link {
            font-weight: 600;
            color: #64748b;
            border: none;
            border-bottom: 3px solid transparent;
            padding: 12px 18px;
            font-size: 0.925rem;
        }
        .nav-tabs-khata .nav-link.active {
            color: #4f46e5;
            background: transparent;
            border-bottom: 3px solid #4f46e5;
        }
        .table-ledger th {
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
        .table-ledger td {
            padding: 12px 14px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.885rem;
        }
        .running-balance-pill {
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 0.85rem;
        }
        .balance-due {
            background-color: #fef2f2;
            color: #dc2626;
            border: 1px solid #fee2e2;
        }
        .balance-cleared {
            background-color: #ecfdf5;
            color: #059669;
            border: 1px solid #d1fae5;
        }

        /* Printable Invoice / Ledger Styles */
        @media print {
            body {
                background: #ffffff !important;
                color: #000000 !important;
            }
            .navbar, .no-print, .btn, .nav-tabs-khata, .card-header-actions {
                display: none !important;
            }
            .container {
                max-width: 100% !important;
                width: 100% !important;
                padding: 0 !important;
                margin: 0 !important;
            }
            .print-only {
                display: block !important;
            }
            .khata-header-card {
                background: none !important;
                color: #000000 !important;
                border: 1px solid #000000 !important;
                box-shadow: none !important;
                padding: 15px !important;
            }
            .khata-stat-pill {
                background: none !important;
                border: 1px solid #ccc !important;
                color: #000000 !important;
            }
            .tab-content > .tab-pane {
                display: block !important;
                opacity: 1 !important;
                visibility: visible !important;
            }
        }
        .print-only {
            display: none;
        }
    </style>
</head>
<body>

    <!-- Top Navigation Bar -->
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
            <a href="customer_credits.php" class="nav-link <?= in_array($current_page, ['customer_credits.php', 'customer_khata.php']) ? 'active' : '' ?>">Customer Khata</a>
            <a href="wholesale_khata.php" class="nav-link <?= in_array($current_page, ['wholesale_khata.php', 'supplier_khata.php']) ? 'active' : '' ?>"><i class="bi bi-truck"></i> Wholesale Khata</a>
            
            <?php if ($is_admin): ?>
                <a href="settings.php" class="nav-link <?= $current_page === 'settings.php' ? 'active' : '' ?>"><i class="bi bi-gear"></i> Settings</a>
            <?php endif; ?>

          <!--  <a href="add_product.php" class="btn-primary <?= $current_page === 'add_product.php' ? 'active' : '' ?>">+ Add Product</a>  -->

            <?php if ($is_logged_in): ?>
                <!-- User Profile Badge -->
            <!--    <div class="d-none d-md-flex align-items-center gap-2 px-2 py-1 bg-light rounded-pill border" title="Logged in as <?= htmlspecialchars($user_name) ?> (<?= htmlspecialchars($user_uname) ?>)" style="margin-left: 6px;">
                    <i class="bi bi-person-circle text-primary" style="font-size: 1.15rem;"></i>
                    <div style="line-height: 1.15;">
                        <span class="fw-bold text-dark d-block" style="font-size: 0.8rem; max-width: 120px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                            <?= htmlspecialchars($user_name) ?>
                        </span>
                        <span class="badge bg-primary-subtle text-primary p-0 px-1 rounded" style="font-size: 0.65rem;">
                            <?= htmlspecialchars($user_role) ?>
                        </span>
                    </div>
                </div>
            -->

                <!-- Logout Button -->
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
        <div id="alertContainer" class="no-print"></div>

        <!-- Database Error Notification -->
        <?php if (!empty($db_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show no-print" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <?= htmlspecialchars($db_error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Print-Only Header -->
        <div class="print-only text-center mb-4 pb-3 border-bottom">
            <h2 class="fw-bold mb-0">IRSHAD SUPER STORE</h2>
            <p class="text-muted small mb-1">Official Customer Credit Statement / Khata Ledger</p>
            <div class="small">Generated Date: <?= date('d-M-Y, h:i A') ?></div>
        </div>

        <!-- Top Action Bar (Back, Print, Add Payment) -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2 no-print">
            <a href="customer_credits.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
                <i class="bi bi-arrow-left"></i> Back to Customers
            </a>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-outline-dark btn-sm d-inline-flex align-items-center gap-1" onclick="window.print()">
                    <i class="bi bi-printer"></i> Print Khata
                </button>
                <button type="button" class="btn btn-success btn-sm fw-semibold d-inline-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#addPaymentModal">
                    <i class="bi bi-plus-circle"></i> Add Payment (Jama)
                </button>
                <button type="button" class="btn btn-danger btn-sm fw-semibold d-inline-flex align-items-center gap-1 btn-delete-customer" data-id="<?= (int)$customer['id'] ?>" data-name="<?= htmlspecialchars($customer['name']) ?>" data-due="<?= (float)$due_amount ?>" title="Delete Customer">
                    <i class="bi bi-trash"></i> Delete
                </button>
            </div>
        </div>

        <!-- Customer Profile & Balance Overview Banner Card -->
        <div class="khata-header-card mb-4">
            <div class="row align-items-center g-3">
                <div class="col-12 col-lg-5">
                    <div class="d-flex align-items-center gap-3">
                        <div style="width: 54px; height: 54px; background: rgba(255,255,255,0.15); border-radius: 14px; display: flex; align-items: center; justify-content: center; font-size: 1.6rem;">
                            👤
                        </div>
                        <div>
                            <h3 class="mb-0 fw-bold"><?= htmlspecialchars($customer['name']) ?></h3>
                            <div class="d-flex flex-wrap gap-3 mt-1" style="font-size: 0.875rem; opacity: 0.9;">
                                <?php if (!empty($customer['phone'])): ?>
                                    <span><i class="bi bi-telephone me-1"></i> <?= htmlspecialchars($customer['phone']) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($customer['address'])): ?>
                                    <span><i class="bi bi-geo-alt me-1"></i> <?= htmlspecialchars($customer['address']) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 3 Summary Pills -->
                <div class="col-12 col-lg-7">
                    <div class="row g-2">
                        <div class="col-4">
                            <div class="khata-stat-pill text-center">
                                <div style="font-size: 0.775rem; opacity: 0.85; text-transform: uppercase;">Total Credit</div>
                                <div class="fw-bold fs-5 mt-1" id="khataTotalCredit">Rs <?= number_format($total_credit, 2) ?></div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="khata-stat-pill text-center">
                                <div style="font-size: 0.775rem; opacity: 0.85; text-transform: uppercase;">Total Paid</div>
                                <div class="fw-bold fs-5 mt-1 text-success" style="color: #6ee7b7 !important;" id="khataTotalPaid">Rs <?= number_format($total_paid, 2) ?></div>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="khata-stat-pill text-center" style="<?= $due_amount <= 0.0001 ? 'background: rgba(16, 185, 129, 0.2); border-color: rgba(16, 185, 129, 0.4);' : 'background: rgba(239, 68, 68, 0.2); border-color: rgba(239, 68, 68, 0.4);' ?>">
                                <div style="font-size: 0.775rem; color: <?= $due_amount <= 0.0001 ? '#6ee7b7' : '#fca5a5' ?>; text-transform: uppercase;">Current Due</div>
                                <div class="fw-bold fs-5 mt-1" style="color: <?= $due_amount <= 0.0001 ? '#6ee7b7' : '#fca5a5' ?> !important;" id="khataCurrentDue">Rs <?= number_format($due_amount, 2) ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Ledger Navigation Tabs -->
        <ul class="nav nav-tabs nav-tabs-khata mb-3 no-print" id="khataTab" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="timeline-tab" data-bs-toggle="tab" data-bs-target="#timeline-tab-pane" type="button" role="tab" aria-selected="true">
                    <i class="bi bi-clock-history me-1"></i> Running Balance Ledger (Timeline)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="products-tab" data-bs-toggle="tab" data-bs-target="#products-tab-pane" type="button" role="tab" aria-selected="false">
                    <i class="bi bi-box-seam me-1"></i> Credit Products (<?= count($credit_transactions) ?>)
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="payments-tab" data-bs-toggle="tab" data-bs-target="#payments-tab-pane" type="button" role="tab" aria-selected="false">
                    <i class="bi bi-cash-stack me-1"></i> Payment History (<?= count($credit_payments) ?>)
                </button>
            </li>
        </ul>

        <div class="tab-content" id="khataTabContent">

            <!-- TAB 1: RUNNING BALANCE STATEMENT (DigiKhata Style) -->
            <div class="tab-pane fade show active" id="timeline-tab-pane" role="tabpanel" tabindex="0">
                <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
                    <div class="card-header bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center">
                        <h6 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                            <i class="bi bi-journal-text text-primary"></i> Complete Account Statement & Running Balance
                        </h6>
                        <span class="badge bg-light text-dark border">
                            <?= count($ledger_entries) ?> Total Entries
                        </span>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-ledger table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Date & Time</th>
                                    <th scope="col">Particulars / Description</th>
                                    <th scope="col" class="text-end">Credit (Udhaar)</th>
                                    <th scope="col" class="text-end">Debit (Jama / Paid)</th>
                                    <th scope="col" class="text-end">Running Balance</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($ledger_entries)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-5 text-muted">
                                            <div style="font-size: 2rem;" class="mb-2">📖</div>
                                            <strong>No transactions or payments recorded for this customer yet.</strong>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($ledger_entries as $entry): 
                                        $f_date = date('d M, Y', strtotime($entry['date']));
                                        $f_time = date('h:i A', strtotime($entry['time']));
                                    ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold text-dark"><?= $f_date ?></div>
                                                <small class="text-muted"><?= $f_time ?></small>
                                            </td>
                                            <td>
                                                <div class="fw-bold <?= $entry['type'] === 'credit' ? 'text-primary' : ($entry['type'] === 'payment' ? 'text-success' : 'text-danger') ?>">
                                                    <?php if ($entry['type'] === 'credit'): ?>
                                                        <i class="bi bi-bag-plus me-1"></i>
                                                    <?php elseif ($entry['type'] === 'payment'): ?>
                                                        <i class="bi bi-cash-coin me-1"></i>
                                                    <?php else: ?>
                                                        <i class="bi bi-arrow-return-left me-1"></i>
                                                    <?php endif; ?>
                                                    <?= htmlspecialchars($entry['title']) ?>
                                                </div>
                                                <small class="text-muted"><?= $entry['subtitle'] ?></small>
                                            </td>
                                            <td class="text-end">
                                                <?php if ($entry['credit_amt'] > 0): ?>
                                                    <span class="fw-bold text-dark">Rs <?= number_format($entry['credit_amt'], 2) ?></span>
                                                <?php else: ?>
                                                    <span class="text-muted">--</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <?php if ($entry['debit_amt'] > 0): ?>
                                                    <span class="fw-bold text-success">- Rs <?= number_format($entry['debit_amt'], 2) ?></span>
                                                <?php else: ?>
                                                    <span class="text-muted">--</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <span class="running-balance-pill <?= $entry['running_balance'] > 0.0001 ? 'balance-due' : 'balance-cleared' ?>">
                                                    Rs <?= number_format($entry['running_balance'], 2) ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                            <tfoot class="bg-light fw-bold">
                                <tr>
                                    <td colspan="2" class="text-end text-dark">Net Account Totals:</td>
                                    <td class="text-end text-dark">Rs <?= number_format($total_credit, 2) ?></td>
                                    <td class="text-end text-success">Rs <?= number_format($total_paid, 2) ?></td>
                                    <td class="text-end text-danger fs-6">
                                        Rs <?= number_format($due_amount, 2) ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 2: CREDIT PRODUCTS BREAKDOWN -->
            <div class="tab-pane fade" id="products-tab-pane" role="tabpanel" tabindex="0">
                <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
                    <div class="card-header bg-white py-3 px-4 border-bottom">
                        <h6 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                            <i class="bi bi-box-seam text-primary"></i> Product Credit Purchase Breakdown
                        </h6>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-ledger table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Product Name</th>
                                    <th scope="col" class="text-center">Quantity</th>
                                    <th scope="col" class="text-end">Price</th>
                                    <th scope="col" class="text-end">Total Amount</th>
                                    <th scope="col" class="text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($credit_transactions)): ?>
                                    <tr>
                                        <td colspan="6" class="text-center py-5 text-muted">
                                            No credit products purchased yet.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($credit_transactions as $row): 
                                        $f_date = date('d M, Y', strtotime($row['transaction_date']));
                                        $f_time = date('h:i A', strtotime($row['transaction_time']));
                                        $orig_qty = (int)$row['quantity'];
                                        $ret_qty = (int)$row['returned_quantity'];
                                        $active_qty = $orig_qty - $ret_qty;
                                        $is_full_ret = ($ret_qty >= $orig_qty);
                                        $is_part_ret = ($ret_qty > 0 && $ret_qty < $orig_qty);
                                    ?>
                                        <tr>
                                            <td>
                                                <div class="fw-semibold text-dark"><?= $f_date ?></div>
                                                <small class="text-muted"><?= $f_time ?></small>
                                            </td>
                                            <td>
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($row['product_name']) ?></div>
                                                <small class="text-muted">Item ID: #<?= (int)$row['product_id'] ?></small>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-light text-dark border px-2 py-1 fs-6">
                                                    <?= $active_qty ?>
                                                </span>
                                                <?php if ($ret_qty > 0): ?>
                                                    <div class="small text-danger">(Ret: <?= $ret_qty ?> / Orig: <?= $orig_qty ?>)</div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                Rs <?= number_format((float)$row['sale_price'], 2) ?>
                                            </td>
                                            <td class="text-end fw-bold text-dark">
                                                Rs <?= number_format($active_qty * (float)$row['sale_price'], 2) ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if ($is_full_ret): ?>
                                                    <span class="badge bg-secondary">Fully Returned</span>
                                                <?php elseif ($is_part_ret): ?>
                                                    <span class="badge bg-warning text-dark">Partially Returned</span>
                                                <?php else: ?>
                                                    <span class="badge bg-primary">Credit</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 3: PAYMENT / JAMA HISTORY -->
            <div class="tab-pane fade" id="payments-tab-pane" role="tabpanel" tabindex="0">
                <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
                    <div class="card-header bg-white py-3 px-4 border-bottom d-flex justify-content-between align-items-center">
                        <h6 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                            <i class="bi bi-cash-stack text-success"></i> Payments Received (Jama) History
                        </h6>
                        <button type="button" class="btn btn-success btn-sm fw-semibold d-inline-flex align-items-center gap-1 no-print" data-bs-toggle="modal" data-bs-target="#addPaymentModal">
                            <i class="bi bi-plus-circle"></i> Add Payment
                        </button>
                    </div>

                    <div class="table-responsive">
                        <table class="table table-ledger table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">#</th>
                                    <th scope="col">Date</th>
                                    <th scope="col">Time</th>
                                    <th scope="col" class="text-end">Payment Amount</th>
                                    <th scope="col">Note / Remarks</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($credit_payments)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-5 text-muted">
                                            No payment records entered yet for this customer.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php 
                                    $p_index = 1;
                                    foreach ($credit_payments as $pm): 
                                        $f_date = date('d M, Y', strtotime($pm['payment_date']));
                                        $f_time = date('h:i A', strtotime($pm['payment_time']));
                                    ?>
                                        <tr>
                                            <td class="text-muted small"><?= $p_index++ ?></td>
                                            <td class="fw-semibold text-dark"><?= $f_date ?></td>
                                            <td class="text-muted small"><?= $f_time ?></td>
                                            <td class="text-end fw-bold text-success fs-6">
                                                Rs <?= number_format((float)$pm['amount'], 2) ?>
                                            </td>
                                            <td>
                                                <?= !empty($pm['note']) ? htmlspecialchars($pm['note']) : '<span class="text-muted fst-italic">Cash receipt</span>' ?>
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

    <!-- Add Payment Modal -->
    <div class="modal fade no-print" id="addPaymentModal" tabindex="-1" aria-labelledby="addPaymentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title fs-6 fw-bold d-flex align-items-center gap-2" id="addPaymentModalLabel">
                        <i class="bi bi-cash-coin"></i> Record Payment for <?= htmlspecialchars($customer['name']) ?>
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="khataPaymentForm">
                    <div class="modal-body p-4">
                        <input type="hidden" name="customer_id" value="<?= (int)$customer['id'] ?>">
                        
                        <!-- Customer Due Summary -->
                        <div class="p-3 bg-light rounded-3 mb-3 border">
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted small">Total Credit:</span>
                                <strong class="text-dark">Rs <?= number_format($total_credit, 2) ?></strong>
                            </div>
                            <div class="d-flex justify-content-between mb-1">
                                <span class="text-muted small">Total Paid So Far:</span>
                                <strong class="text-success">Rs <?= number_format($total_paid, 2) ?></strong>
                            </div>
                            <div class="d-flex justify-content-between pt-1 border-top mt-1">
                                <span class="fw-bold small text-dark">Current Due Balance:</span>
                                <strong class="text-danger fs-6" id="modalDueAmount">Rs <?= number_format($due_amount, 2) ?></strong>
                            </div>
                        </div>

                        <!-- Payment Amount -->
                        <div class="mb-3">
                            <label for="pay_amount" class="form-label fw-semibold text-dark">Payment Amount (Rs):</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-bold text-success">Rs</span>
                                <input 
                                    type="number" 
                                    step="0.01" 
                                    min="1" 
                                    class="form-control fw-bold fs-5 text-success" 
                                    id="pay_amount" 
                                    name="amount" 
                                    placeholder="0.00" 
                                    required
                                >
                                <button class="btn btn-outline-success" type="button" id="btnPayFullDueKhata">Pay Full Due</button>
                            </div>
                            <div class="form-text text-muted small mt-1">
                                Max allowable payment: Rs <?= number_format($due_amount, 2) ?>
                            </div>
                        </div>

                        <!-- Payment Date -->
                        <div class="mb-3">
                            <label for="pay_date" class="form-label fw-semibold text-dark">Payment Date:</label>
                            <input 
                                type="date" 
                                class="form-control" 
                                id="pay_date" 
                                name="payment_date" 
                                value="<?= date('Y-m-d') ?>" 
                                required
                            >
                        </div>

                        <!-- Note / Remarks -->
                        <div class="mb-0">
                            <label for="pay_note" class="form-label fw-semibold text-dark">Note / Remarks (Optional):</label>
                            <input 
                                type="text" 
                                class="form-control" 
                                id="pay_note" 
                                name="note" 
                                placeholder="e.g. Cash received, Easypaisa, Bank transfer"
                            >
                        </div>
                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-success btn-sm fw-semibold d-inline-flex align-items-center gap-1" id="btnSubmitKhataPayment">
                            <i class="bi bi-check-circle"></i> Save Payment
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
            const currentDue = <?= (float)$due_amount ?>;
            const payAmountInput = document.getElementById("pay_amount");
            const btnPayFull = document.getElementById("btnPayFullDueKhata");
            const khataPaymentForm = document.getElementById("khataPaymentForm");
            const btnSubmit = document.getElementById("btnSubmitKhataPayment");
            const paymentModalEl = document.getElementById("addPaymentModal");
            const paymentModal = paymentModalEl ? new bootstrap.Modal(paymentModalEl) : null;

            if (btnPayFull && payAmountInput) {
                btnPayFull.addEventListener("click", function () {
                    payAmountInput.value = currentDue.toFixed(2);
                });
            }

            if (khataPaymentForm) {
                khataPaymentForm.addEventListener("submit", function (e) {
                    e.preventDefault();

                    const amountVal = parseFloat(payAmountInput.value);
                    const dateVal = document.getElementById("pay_date").value;
                    const noteVal = document.getElementById("pay_note").value.trim();

                    if (isNaN(amountVal) || amountVal <= 0) {
                        alert("Please enter a valid payment amount greater than zero.");
                        return;
                    }

                    if (amountVal > currentDue + 0.0001) {
                        alert("Payment amount (Rs " + amountVal.toFixed(2) + ") cannot exceed current due amount of Rs " + currentDue.toFixed(2));
                        return;
                    }

                    btnSubmit.disabled = true;
                    btnSubmit.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

                    fetch("process_payment.php", {
                        method: "POST",
                        headers: { "Content-Type": "application/json" },
                        body: JSON.stringify({
                            customer_id: <?= (int)$customer['id'] ?>,
                            amount: amountVal,
                            payment_date: dateVal,
                            note: noteVal
                        })
                    })
                    .then(async res => {
                        const data = await res.json();
                        if (!res.ok && !data.success) {
                            throw new Error(data.message || "Failed to record payment.");
                        }
                        return data;
                    })
                    .then(data => {
                        if (data.success) {
                            if (paymentModal) paymentModal.hide();

                            // Update UI cards directly
                            const elCredit = document.getElementById("khataTotalCredit");
                            const elPaid = document.getElementById("khataTotalPaid");
                            const elDue = document.getElementById("khataCurrentDue");

                            if (elCredit && data.total_credit !== undefined) {
                                elCredit.textContent = "Rs " + parseFloat(data.total_credit).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                            }
                            if (elPaid && data.total_paid !== undefined) {
                                elPaid.textContent = "Rs " + parseFloat(data.total_paid).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                            }
                            if (elDue && data.due_amount !== undefined) {
                                elDue.textContent = "Rs " + parseFloat(data.due_amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                            }

                            // Fresh page reload
                            setTimeout(() => {
                                window.location.href = window.location.pathname + '?id=<?= (int)$customer['id'] ?>&t=' + Date.now();
                            }, 300);
                        } else {
                            throw new Error(data.message || "Error recording payment.");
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
                                <div class="alert alert-warning alert-dismissible fade show shadow-sm no-print" role="alert">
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

    <!-- Hidden Form for POST Customer Deletion -->
    <form id="deleteCustomerForm" method="POST" action="delete_customer.php" style="display: none;">
        <input type="hidden" name="customer_id" id="deleteCustomerId" value="">
    </form>
</body>
</html>

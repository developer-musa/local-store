<?php
/**
 * Print Wholesale Supplier Khata Report
 * Abbas Wholesale / Irshad Super Store
 * Printable format for Supplier Credit Ledger
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$supplier_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($supplier_id <= 0) {
    die("Invalid Supplier ID.");
}

$stmt_s = $pdo->prepare("SELECT * FROM supplier_accounts WHERE id = :id");
$stmt_s->execute([':id' => $supplier_id]);
$supplier = $stmt_s->fetch();

if (!$supplier) {
    die("Wholesale supplier record not found.");
}

// Khata metrics
$stats = getSupplierKhataStats($pdo, $supplier_id);
$total_purchases    = (float)$stats['total_purchases'];
$total_returns      = (float)$stats['total_returns'];
$adjusted_purchases = (float)$stats['adjusted_purchases'];
$total_paid         = (float)$stats['total_paid'];
$current_due        = (float)$stats['current_due'];

// Purchases with item details
$stmt_pi = $pdo->prepare("SELECT pi.*, p.purchase_date, p.invoice_no 
    FROM supplier_purchase_items pi
    JOIN supplier_purchases p ON pi.purchase_id = p.id
    WHERE p.supplier_id = :sid 
    ORDER BY p.purchase_date ASC, pi.id ASC");
$stmt_pi->execute([':sid' => $supplier_id]);
$purchase_items = $stmt_pi->fetchAll();

// Returns with item details
$stmt_ri = $pdo->prepare("SELECT sri.*, sr.return_no, sr.return_date, sr.return_time, sr.notes AS return_notes, sp.invoice_no AS orig_invoice_no
    FROM supplier_return_items sri
    JOIN supplier_returns sr ON sri.return_id = sr.id
    LEFT JOIN supplier_purchases sp ON sri.purchase_id = sp.id
    WHERE sri.supplier_id = :sid 
    ORDER BY sr.return_date ASC, sri.id ASC");
$stmt_ri->execute([':sid' => $supplier_id]);
$returned_items = $stmt_ri->fetchAll();

// Payments
$stmt_pm = $pdo->prepare("SELECT * FROM supplier_payments WHERE supplier_id = :sid ORDER BY payment_date ASC, payment_time ASC, id ASC");
$stmt_pm->execute([':sid' => $supplier_id]);
$payments = $stmt_pm->fetchAll();

// Unified Running Ledger (Requirement 10)
$stmt_all_p = $pdo->prepare("SELECT id, invoice_no, purchase_date, total_amount, notes FROM supplier_purchases WHERE supplier_id = :sid ORDER BY purchase_date ASC, id ASC");
$stmt_all_p->execute([':sid' => $supplier_id]);
$all_purchases = $stmt_all_p->fetchAll();

$stmt_all_r = $pdo->prepare("SELECT id, return_no, return_date, return_time, total_amount, notes FROM supplier_returns WHERE supplier_id = :sid ORDER BY return_date ASC, id ASC");
$stmt_all_r->execute([':sid' => $supplier_id]);
$all_returns = $stmt_all_r->fetchAll();

$raw_events = [];
foreach ($all_purchases as $p) {
    $raw_events[] = [
        'type'        => 'purchase',
        'timestamp'   => strtotime($p['purchase_date'] . ' 00:00:00'),
        'date'        => $p['purchase_date'],
        'description' => "Credit Purchase - " . $p['invoice_no'],
        'purchase'    => (float)$p['total_amount'],
        'return'      => 0.00,
        'payment'     => 0.00,
        'impact'      => (float)$p['total_amount']
    ];
}
foreach ($all_returns as $r) {
    $raw_events[] = [
        'type'        => 'return',
        'timestamp'   => strtotime($r['return_date'] . ' ' . $r['return_time']),
        'date'        => $r['return_date'],
        'description' => "Product Return - " . $r['return_no'],
        'purchase'    => 0.00,
        'return'      => (float)$r['total_amount'],
        'payment'     => 0.00,
        'impact'      => -(float)$r['total_amount']
    ];
}
foreach ($payments as $pm) {
    $raw_events[] = [
        'type'        => 'payment',
        'timestamp'   => strtotime($pm['payment_date'] . ' ' . $pm['payment_time']),
        'date'        => $pm['payment_date'],
        'description' => "Payment (" . $pm['payment_method'] . ")" . (!empty($pm['reference_note']) ? " - " . $pm['reference_note'] : ""),
        'purchase'    => 0.00,
        'return'      => 0.00,
        'payment'     => (float)$pm['amount'],
        'impact'      => -(float)$pm['amount']
    ];
}

usort($raw_events, function($a, $b) {
    if ($a['timestamp'] === $b['timestamp']) {
        $order = ['purchase' => 1, 'return' => 2, 'payment' => 3];
        return ($order[$a['type']] ?? 2) <=> ($order[$b['type']] ?? 2);
    }
    return $a['timestamp'] <=> $b['timestamp'];
});

$running_bal = 0.00;
$ledger_rows = [];
foreach ($raw_events as $ev) {
    $running_bal += $ev['impact'];
    $ev['balance'] = max(0.00, $running_bal);
    $ledger_rows[] = $ev;
}

$business_name  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
$business_phone = function_exists('getSetting') ? getSetting('business_phone', '0300-1234567') : '0300-1234567';
$business_addr  = function_exists('getSetting') ? getSetting('business_address', 'Main Wholesale Market') : 'Main Wholesale Market';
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
    <title>Supplier Khata - <?= htmlspecialchars($supplier['name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f8fafc;
            color: #1e293b;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 13px;
        }
        .print-container {
            max-width: 900px;
            margin: 20px auto;
            background: #ffffff;
            padding: 35px 40px;
            border-radius: 8px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.05);
        }
        .header-brand {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .summary-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            background: #f8fafc;
        }
        .table-print {
            width: 100%;
            margin-bottom: 1.5rem;
            border-collapse: collapse;
        }
        .table-print th {
            background-color: #f1f5f9;
            color: #334155;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 8px 10px;
            border: 1px solid #cbd5e1;
        }
        .table-print td {
            padding: 7px 10px;
            border: 1px solid #e2e8f0;
            font-size: 12px;
        }
        .signature-box {
            margin-top: 50px;
            padding-top: 10px;
            border-top: 1px dashed #94a3b8;
            text-align: center;
            font-size: 12px;
            color: #475569;
        }
        @media print {
            body {
                background: #ffffff !important;
                color: #000000 !important;
                margin: 0;
                padding: 0;
            }
            .print-container {
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border-radius: 0 !important;
            }
            .no-print {
                display: none !important;
            }
            .table-print th {
                background-color: #f1f5f9 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
            .summary-box {
                background: #f8fafc !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>

<div class="container py-3 no-print text-center">
    <button onclick="window.print()" class="btn btn-primary px-4 py-2 fw-bold shadow-sm">
        🖨 Print Khata Report
    </button>
    <a href="supplier_khata.php?id=<?= $supplier_id ?>" class="btn btn-outline-secondary px-3 py-2 ms-2">
        Back to Khata
    </a>
</div>

<div class="print-container">

    <!-- Header Section -->
    <div class="header-brand d-flex justify-content-between align-items-start">
        <div>
            <h3 class="fw-bold text-dark mb-1"><?= htmlspecialchars($business_name) ?></h3>
            <div class="text-muted small"><?= htmlspecialchars($business_addr) ?></div>
            <div class="text-muted small">Phone: <?= htmlspecialchars($business_phone) ?></div>
        </div>
        <div class="text-end">
            <h4 class="fw-bold text-uppercase mb-1" style="color: #ea580c; letter-spacing: -0.02em;">Supplier Khata</h4>
            <div class="text-muted small">Report Date: <?= date('d M Y, h:i A') ?></div>
            <div class="text-muted small">Account ID: #SUP-<?= str_pad($supplier['id'], 4, '0', STR_PAD_LEFT) ?></div>
        </div>
    </div>

    <!-- Supplier & Summary Section -->
    <div class="row g-3 mb-4">
        <div class="col-6">
            <div class="summary-box h-100">
                <div class="text-muted small text-uppercase fw-bold mb-1">Wholesale Supplier Details</div>
                <div class="fs-5 fw-bold text-dark"><?= htmlspecialchars($supplier['name']) ?></div>
                <div class="text-dark small mt-1"><strong>Phone:</strong> <?= !empty($supplier['phone']) ? htmlspecialchars($supplier['phone']) : 'N/A' ?></div>
                <div class="text-dark small"><strong>Address:</strong> <?= !empty($supplier['address']) ? htmlspecialchars($supplier['address']) : 'N/A' ?></div>
                <?php if (!empty($supplier['notes'])): ?>
                    <div class="text-muted small mt-1"><em>Notes: <?= htmlspecialchars($supplier['notes']) ?></em></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-6">
            <div class="summary-box h-100">
                <div class="text-muted small text-uppercase fw-bold mb-2">Account Balance Summary</div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Total Purchases:</span>
                    <strong class="text-dark">Rs. <?= number_format($total_purchases, 2) ?></strong>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Total Returns:</span>
                    <strong class="text-danger">- Rs. <?= number_format($total_returns, 2) ?></strong>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Adjusted Purchases:</span>
                    <strong class="text-dark">Rs. <?= number_format($adjusted_purchases, 2) ?></strong>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Total Paid to Supplier:</span>
                    <strong class="text-success">Rs. <?= number_format($total_paid, 2) ?></strong>
                </div>
                <div class="d-flex justify-content-between border-top pt-2 mt-1">
                    <span class="fw-bold">Current Due (Payable):</span>
                    <strong class="fs-6" style="color: <?= $current_due > 0.0001 ? '#ea580c' : '#059669' ?>;">
                        Rs. <?= number_format($current_due, 2) ?>
                    </strong>
                </div>
                <div class="text-end mt-1">
                    <?php if ($current_due <= 0.0001): ?>
                        <span class="badge bg-success">PAID / CLEARED</span>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark">DUE: Rs. <?= number_format($current_due, 2) ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Running Ledger Table (Requirement 10) -->
    <h6 class="fw-bold text-uppercase text-dark mb-2" style="font-size: 12px; letter-spacing: 0.05em;">
        Chronological Running Ledger
    </h6>
    <table class="table-print mb-4">
        <thead>
            <tr>
                <th style="width: 85px;">Date</th>
                <th>Description</th>
                <th class="text-end" style="width: 110px;">Purchase (+)</th>
                <th class="text-end" style="width: 110px;">Return (-)</th>
                <th class="text-end" style="width: 110px;">Payment (-)</th>
                <th class="text-end" style="width: 120px;">Balance (Payable)</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($ledger_rows)): ?>
                <tr>
                    <td colspan="6" class="text-center py-3 text-muted">No transactions on record.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($ledger_rows as $row): ?>
                    <tr>
                        <td><?= date('d-m-Y', strtotime($row['date'])) ?></td>
                        <td><?= htmlspecialchars($row['description']) ?></td>
                        <td class="text-end"><?= $row['purchase'] > 0 ? 'Rs. ' . number_format($row['purchase'], 2) : '—' ?></td>
                        <td class="text-end text-danger"><?= $row['return'] > 0 ? '- Rs. ' . number_format($row['return'], 2) : '—' ?></td>
                        <td class="text-end text-success"><?= $row['payment'] > 0 ? 'Rs. ' . number_format($row['payment'], 2) : '—' ?></td>
                        <td class="text-end fw-bold">Rs. <?= number_format($row['balance'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <!-- Products Bought Itemized Details -->
    <h6 class="fw-bold text-uppercase text-dark mb-2" style="font-size: 12px; letter-spacing: 0.05em;">
        Itemized Products Purchased
    </h6>
    <table class="table-print mb-4">
        <thead>
            <tr>
                <th style="width: 35px;">#</th>
                <th style="width: 80px;">Date</th>
                <th style="width: 100px;">Bill #</th>
                <th>Product Description</th>
                <th class="text-center" style="width: 60px;">Qty</th>
                <th class="text-end" style="width: 100px;">Rate</th>
                <th class="text-end" style="width: 110px;">Total</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($purchase_items)): ?>
                <tr>
                    <td colspan="7" class="text-center py-2 text-muted">No products purchased.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($purchase_items as $i => $item): ?>
                    <tr>
                        <td class="text-muted"><?= $i + 1 ?></td>
                        <td><?= date('d-m-Y', strtotime($item['purchase_date'])) ?></td>
                        <td><?= htmlspecialchars($item['invoice_no']) ?></td>
                        <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                        <td class="text-center"><?= (int)$item['quantity'] ?></td>
                        <td class="text-end">Rs. <?= number_format((float)$item['buying_price'], 2) ?></td>
                        <td class="text-end fw-bold">Rs. <?= number_format((float)$item['total_price'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <?php if (!empty($returned_items)): ?>
        <!-- Products Returned to Wholesale (Requirement 9) -->
        <h6 class="fw-bold text-uppercase text-danger mb-2" style="font-size: 12px; letter-spacing: 0.05em;">
            Itemized Products Returned to Wholesale
        </h6>
        <table class="table-print mb-4">
            <thead>
                <tr>
                    <th style="width: 35px;">#</th>
                    <th style="width: 80px;">Date</th>
                    <th style="width: 110px;">Return #</th>
                    <th>Product Description</th>
                    <th class="text-center" style="width: 60px;">Qty</th>
                    <th class="text-end" style="width: 100px;">Price</th>
                    <th class="text-end" style="width: 110px;">Return Amt</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($returned_items as $i => $item): ?>
                    <tr>
                        <td class="text-muted"><?= $i + 1 ?></td>
                        <td><?= date('d-m-Y', strtotime($item['return_date'])) ?></td>
                        <td><span class="text-danger fw-bold"><?= htmlspecialchars($item['return_no']) ?></span></td>
                        <td class="fw-semibold text-dark"><?= htmlspecialchars($item['product_name']) ?></td>
                        <td class="text-center text-danger fw-bold"><?= (int)$item['quantity'] ?></td>
                        <td class="text-end">Rs. <?= number_format((float)$item['buying_price'], 2) ?></td>
                        <td class="text-end fw-bold text-danger">Rs. <?= number_format((float)$item['total_price'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <!-- Payment Receipts -->
    <h6 class="fw-bold text-uppercase text-dark mb-2" style="font-size: 12px; letter-spacing: 0.05em;">
        Payment History (Paid to Supplier)
    </h6>
    <table class="table-print mb-4">
        <thead>
            <tr>
                <th style="width: 35px;">#</th>
                <th style="width: 100px;">Payment Date</th>
                <th style="width: 120px;">Method</th>
                <th class="text-end" style="width: 130px;">Amount Paid</th>
                <th>Note / Reference</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($payments)): ?>
                <tr>
                    <td colspan="5" class="text-center py-2 text-muted">No payments recorded.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($payments as $idx => $pm): ?>
                    <tr>
                        <td class="text-muted"><?= $idx + 1 ?></td>
                        <td><?= date('d-m-Y', strtotime($pm['payment_date'])) ?></td>
                        <td><?= htmlspecialchars($pm['payment_method']) ?></td>
                        <td class="text-end fw-bold text-success">Rs. <?= number_format((float)$pm['amount'], 2) ?></td>
                        <td><?= !empty($pm['reference_note']) ? htmlspecialchars($pm['reference_note']) : 'Payment confirmed' ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <!-- Signatures -->
    <div class="row mt-5 pt-3">
        <div class="col-4">
            <div class="signature-box">
                Authorized Signature (Store)
            </div>
        </div>
        <div class="col-4"></div>
        <div class="col-4">
            <div class="signature-box">
                Supplier Signature / Stamp
            </div>
        </div>
    </div>

</div>

</body>
</html>

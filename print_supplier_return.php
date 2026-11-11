<?php
/**
 * Print Wholesale Supplier Return Receipt / Debit Note
 * Abbas Wholesale / Irshad Super Store
 * Printable voucher for products returned back to a wholesale supplier.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$return_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($return_id <= 0) {
    die("Invalid Return ID.");
}

$stmt_r = $pdo->prepare("SELECT sr.*, s.name AS supplier_name, s.phone AS supplier_phone, s.address AS supplier_address, s.notes AS supplier_notes, sp.invoice_no AS orig_purchase_invoice 
    FROM supplier_returns sr
    JOIN supplier_accounts s ON sr.supplier_id = s.id
    LEFT JOIN supplier_purchases sp ON sr.purchase_id = sp.id
    WHERE sr.id = :id");
$stmt_r->execute([':id' => $return_id]);
$return = $stmt_r->fetch();

if (!$return) {
    die("Supplier return record was not found.");
}

// Fetch returned items
$stmt_items = $pdo->prepare("SELECT sri.*, sp.invoice_no AS orig_invoice_no, sp.purchase_date 
    FROM supplier_return_items sri
    LEFT JOIN supplier_purchases sp ON sri.purchase_id = sp.id
    WHERE sri.return_id = :rid
    ORDER BY sri.id ASC");
$stmt_items->execute([':rid' => $return_id]);
$items = $stmt_items->fetchAll();

$business_name  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
$business_phone = function_exists('getSetting') ? getSetting('business_phone', '0300-1234567') : '0300-1234567';
$business_addr  = function_exists('getSetting') ? getSetting('business_address', 'Main Wholesale Market') : 'Main Wholesale Market';

$total_units = 0;
foreach ($items as $it) {
    $total_units += (int)$it['quantity'];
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
    <title>Supplier Return Receipt - <?= htmlspecialchars($return['return_no']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-color: #f8fafc;
            color: #1e293b;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 13px;
        }
        .print-container {
            max-width: 850px;
            margin: 20px auto;
            background: #ffffff;
            padding: 35px 40px;
            border-radius: 8px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.05);
            border: 1px solid #e2e8f0;
        }
        .header-brand {
            border-bottom: 2px solid #dc2626;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .summary-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 14px 16px;
            background-color: #f8fafc;
        }
        .table-print {
            width: 100%;
            border-collapse: collapse;
        }
        .table-print th {
            background-color: #f1f5f9;
            color: #334155;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 9px 12px;
            border: 1px solid #cbd5e1;
        }
        .table-print td {
            padding: 8px 12px;
            border: 1px solid #e2e8f0;
            font-size: 12px;
        }
        .signature-box {
            margin-top: 40px;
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
                border: none !important;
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
    <button onclick="window.print()" class="btn btn-danger px-4 py-2 fw-bold shadow-sm">
        🖨 Print Return Receipt
    </button>
    <a href="supplier_khata.php?id=<?= (int)$return['supplier_id'] ?>" class="btn btn-outline-secondary px-3 py-2 ms-2">
        Back to Supplier Khata
    </a>
    <a href="supplier_return.php?supplier_id=<?= (int)$return['supplier_id'] ?>" class="btn btn-outline-primary px-3 py-2 ms-2">
        + New Return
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
            <h4 class="fw-bold text-uppercase mb-1" style="color: #dc2626; letter-spacing: -0.02em;">Supplier Return Note</h4>
            <div class="fw-bold text-dark font-monospace fs-6">Ref #: <?= htmlspecialchars($return['return_no']) ?></div>
            <div class="text-muted small">Date: <?= date('d M Y', strtotime($return['return_date'])) ?> <?= date('h:i A', strtotime($return['return_time'])) ?></div>
        </div>
    </div>

    <!-- Supplier & Return Summary Section -->
    <div class="row g-3 mb-4">
        <div class="col-6">
            <div class="summary-box h-100">
                <div class="text-muted small text-uppercase fw-bold mb-1">Returned To (Wholesaler / Supplier)</div>
                <div class="fs-5 fw-bold text-dark"><?= htmlspecialchars($return['supplier_name']) ?></div>
                <div class="text-dark small mt-1"><strong>Phone:</strong> <?= !empty($return['supplier_phone']) ? htmlspecialchars($return['supplier_phone']) : 'N/A' ?></div>
                <div class="text-dark small"><strong>Address:</strong> <?= !empty($return['supplier_address']) ? htmlspecialchars($return['supplier_address']) : 'N/A' ?></div>
                <?php if (!empty($return['supplier_notes'])): ?>
                    <div class="text-muted small mt-1"><em>Note: <?= htmlspecialchars($return['supplier_notes']) ?></em></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-6">
            <div class="summary-box h-100">
                <div class="text-muted small text-uppercase fw-bold mb-1">Return Summary</div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Return Reference:</span>
                    <strong class="font-monospace text-dark"><?= htmlspecialchars($return['return_no']) ?></strong>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Total Product Items:</span>
                    <strong><?= count($items) ?> line item(s)</strong>
                </div>
                <div class="d-flex justify-content-between mb-1">
                    <span>Total Units Returned:</span>
                    <strong class="text-danger"><?= $total_units ?> unit(s)</strong>
                </div>
                <div class="d-flex justify-content-between border-top pt-2 mt-1">
                    <span class="fw-bold">Total Return Amount:</span>
                    <strong class="fs-5 text-danger">
                        Rs. <?= number_format((float)$return['total_amount'], 2) ?>
                    </strong>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($return['notes'])): ?>
        <div class="alert alert-light border mb-4 py-2 px-3 small">
            <strong>Reason / Remarks:</strong> <?= htmlspecialchars($return['notes']) ?>
        </div>
    <?php endif; ?>

    <!-- Itemized Products Returned Table (Requirement 17) -->
    <h6 class="fw-bold text-uppercase text-dark mb-2" style="font-size: 12px; letter-spacing: 0.05em;">
        Returned Products List
    </h6>
    <table class="table-print mb-4">
        <thead>
            <tr>
                <th style="width: 40px;">#</th>
                <th>Product Name</th>
                <th style="width: 140px;">Original Bill #</th>
                <th class="text-center" style="width: 90px;">Quantity</th>
                <th class="text-end" style="width: 130px;">Buying Price</th>
                <th class="text-end" style="width: 140px;">Return Amount</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $idx => $it): ?>
                <tr>
                    <td class="text-muted"><?= $idx + 1 ?></td>
                    <td class="fw-bold text-dark"><?= htmlspecialchars($it['product_name']) ?></td>
                    <td>
                        <?= !empty($it['orig_invoice_no']) ? htmlspecialchars($it['orig_invoice_no']) : '<span class="text-muted fst-italic">Direct / N/A</span>' ?>
                    </td>
                    <td class="text-center fw-bold text-danger"><?= (int)$it['quantity'] ?></td>
                    <td class="text-end">Rs. <?= number_format((float)$it['buying_price'], 2) ?></td>
                    <td class="text-end fw-bold text-danger">Rs. <?= number_format((float)$it['total_price'], 2) ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr style="background-color: #f8fafc; font-weight: bold;">
                <td colspan="3" class="text-end">Total Summary:</td>
                <td class="text-center text-danger"><?= $total_units ?></td>
                <td class="text-end">Total Return:</td>
                <td class="text-end text-danger fs-6">Rs. <?= number_format((float)$return['total_amount'], 2) ?></td>
            </tr>
        </tfoot>
    </table>

    <div class="text-muted small mt-2">
        <i class="bi bi-info-circle me-1"></i>
        <strong>Note:</strong> Goods returned adjust the business liability to <?= htmlspecialchars($return['supplier_name']) ?> and reduce active stock in store inventory.
    </div>

    <!-- Signatures -->
    <div class="row mt-5 pt-4">
        <div class="col-6">
            <div class="signature-box">
                <strong>Dispatched By (Store Incharge)</strong><br>
                <?= htmlspecialchars($business_name) ?>
            </div>
        </div>
        <div class="col-6">
            <div class="signature-box">
                <strong>Received & Acknowledged By</strong><br>
                <?= htmlspecialchars($return['supplier_name']) ?> (Signature & Stamp)
            </div>
        </div>
    </div>

</div>

</body>
</html>

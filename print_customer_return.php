<?php
/**
 * Print Customer Sale Return Receipt
 * Abbas Wholesale / Irshad Super Store
 * Printable receipt for products returned by a retail/walk-in or khata customer.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$return_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($return_id <= 0) {
    die("Invalid Return Record ID.");
}

// Fetch return record with sales and customer details
$stmt_r = $pdo->prepare("SELECT 
    r.*,
    s.invoice_number AS orig_invoice,
    s.sale_date AS orig_sale_date,
    s.customer_phone,
    s.customer_address,
    s.payment_type,
    p.barcode AS product_barcode
FROM returns r
LEFT JOIN sales s ON r.sale_id = s.id
LEFT JOIN products p ON r.product_id = p.id
WHERE r.id = :id");
$stmt_r->execute([':id' => $return_id]);
$return = $stmt_r->fetch();

if (!$return) {
    die("Customer sale return record #{$return_id} was not found.");
}

$business_name  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
$business_phone = function_exists('getSetting') ? getSetting('business_phone', '0300-1234567') : '0300-1234567';
$business_addr  = function_exists('getSetting') ? getSetting('business_address', 'Main Bazar') : 'Main Bazar';

$orig_sale_timestamp = !empty($return['orig_sale_date']) ? strtotime($return['orig_sale_date']) : null;
$return_timestamp    = strtotime($return['return_date'] . ' ' . $return['return_time']);

$time_diff_text = "";
if ($orig_sale_timestamp) {
    $diff_seconds = max(0, $return_timestamp - $orig_sale_timestamp);
    $diff_days    = (int)floor($diff_seconds / 86400);
    $diff_months  = (int)floor($diff_days / 30);
    if ($diff_months >= 1) {
        $rem_days = $diff_days % 30;
        $time_diff_text = $diff_months . ' month' . ($diff_months > 1 ? 's' : '') . ($rem_days > 0 ? ", $rem_days day" . ($rem_days > 1 ? 's' : '') : '') . ' after sale';
    } elseif ($diff_days > 0) {
        $time_diff_text = "$diff_days day" . ($diff_days > 1 ? 's' : '') . ' after sale';
    } else {
        $time_diff_text = 'Same day return';
    }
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
    <title>Customer Return Receipt #<?= (int)$return['id'] ?> - <?= htmlspecialchars($business_name) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body {
            background-color: #f1f5f9;
            color: #1e293b;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 13px;
        }
        .print-container {
            max-width: 720px;
            margin: 25px auto;
            background: #ffffff;
            padding: 35px 40px;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.06);
            border: 1px solid #e2e8f0;
        }
        .header-brand {
            border-bottom: 2px solid #ef4444;
            padding-bottom: 14px;
            margin-bottom: 20px;
        }
        .voucher-badge {
            background-color: #fee2e2;
            color: #b91c1c;
            font-weight: 700;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .summary-box {
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 12px 16px;
            background-color: #f8fafc;
        }
        .table-print {
            width: 100%;
            border-collapse: collapse;
        }
        .table-print th {
            background-color: #f8fafc;
            color: #334155;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
        }
        .table-print td {
            padding: 10px 12px;
            border: 1px solid #e2e8f0;
            font-size: 13px;
        }
        .signature-box {
            margin-top: 45px;
            padding-top: 10px;
            border-top: 1px dashed #cbd5e1;
        }
        @media print {
            body {
                background: #ffffff !important;
                color: #000000 !important;
            }
            .no-print {
                display: none !important;
            }
            .print-container {
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
                margin: 0 auto !important;
                max-width: 100% !important;
            }
        }
    </style>
</head>
<body>

<div class="container py-3">
    <!-- Action Bar -->
    <div class="d-flex justify-content-between align-items-center mb-3 no-print" style="max-width: 720px; margin: 0 auto;">
        <a href="customer_sale_return.php" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
            <i class="bi bi-arrow-left"></i> Back to Customer Returns
        </a>
        <div class="d-flex gap-2">
            <button onclick="window.print()" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1 px-3">
                <i class="bi bi-printer-fill"></i> Print Return Receipt
            </button>
        </div>
    </div>

    <!-- Printable Voucher Container -->
    <div class="print-container">
        <!-- Brand Header -->
        <div class="header-brand d-flex justify-content-between align-items-start">
            <div>
                <h3 class="fw-bold mb-1" style="color: #0f172a;"><?= htmlspecialchars($business_name) ?></h3>
                <p class="text-muted mb-0 small"><?= htmlspecialchars($business_addr) ?></p>
                <p class="text-muted mb-0 small">Phone: <?= htmlspecialchars($business_phone) ?></p>
            </div>
            <div class="text-end">
                <span class="voucher-badge d-inline-block mb-1">
                    <i class="bi bi-arrow-return-left"></i> Customer Return Slip
                </span>
                <div class="fw-bold text-dark fs-6">Receipt #RET-<?= str_pad((int)$return['id'], 5, '0', STR_PAD_LEFT) ?></div>
                <div class="text-muted small">Date: <?= date('d M, Y', strtotime($return['return_date'])) ?> <?= date('h:i A', strtotime($return['return_time'])) ?></div>
            </div>
        </div>

        <!-- Return Details Row -->
        <div class="row g-3 mb-4">
            <div class="col-6">
                <div class="summary-box h-100">
                    <span class="text-muted text-uppercase fw-bold" style="font-size: 10px; letter-spacing: 0.05em;">Customer Details</span>
                    <div class="fw-bold text-dark fs-6 mt-1"><?= htmlspecialchars($return['customer_name'] ?: 'Walk-in Customer') ?></div>
                    <?php if (!empty($return['customer_phone'])): ?>
                        <div class="small text-muted"><i class="bi bi-telephone"></i> <?= htmlspecialchars($return['customer_phone']) ?></div>
                    <?php endif; ?>
                    <?php if (!empty($return['customer_address'])): ?>
                        <div class="small text-muted"><i class="bi bi-geo-alt"></i> <?= htmlspecialchars($return['customer_address']) ?></div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-6">
                <div class="summary-box h-100">
                    <span class="text-muted text-uppercase fw-bold" style="font-size: 10px; letter-spacing: 0.05em;">Original Sale Reference</span>
                    <div class="fw-bold text-primary fs-6 mt-1">Invoice: <?= htmlspecialchars($return['orig_invoice'] ?? ('INV-' . $return['sale_id'])) ?></div>
                    <?php if ($orig_sale_timestamp): ?>
                        <div class="small text-muted"><i class="bi bi-calendar-event"></i> Sold: <?= date('d M, Y', $orig_sale_timestamp) ?></div>
                        <div class="small text-danger fw-semibold"><i class="bi bi-clock-history"></i> Return Period: <?= htmlspecialchars($time_diff_text) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Returned Item Table -->
        <table class="table-print mb-4">
            <thead>
                <tr>
                    <th style="width: 5%;">#</th>
                    <th style="width: 45%;">Product Description</th>
                    <th class="text-center" style="width: 15%;">Unit Price</th>
                    <th class="text-center" style="width: 15%;">Returned Qty</th>
                    <th class="text-end" style="width: 20%;">Refund Total</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td class="text-muted">1</td>
                    <td>
                        <div class="fw-bold text-dark"><?= htmlspecialchars($return['product_name']) ?></div>
                        <?php if (!empty($return['product_barcode'])): ?>
                            <small class="text-muted">Barcode: <?= htmlspecialchars($return['product_barcode']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td class="text-center">Rs. <?= number_format($return['sale_price'], 2) ?></td>
                    <td class="text-center fw-bold text-danger"><?= (int)$return['returned_quantity'] ?></td>
                    <td class="text-end fw-bold text-dark">Rs. <?= number_format($return['return_amount'], 2) ?></td>
                </tr>
            </tbody>
            <tfoot>
                <tr style="background-color: #f8fafc;">
                    <td colspan="4" class="text-end fw-bold text-dark py-2">Total Refund / Credit:</td>
                    <td class="text-end fw-bold text-danger py-2 fs-6">Rs. <?= number_format($return['return_amount'], 2) ?></td>
                </tr>
            </tfoot>
        </table>

        <!-- Note & Policy Confirmation -->
        <div class="bg-light p-3 rounded-2 border mb-4">
            <div class="small text-muted">
                <strong>Policy Verification:</strong> Product return accepted in accordance with store policy. Return verified against current inventory stock and added back to store inventory.
            </div>
            <?php if (!empty($return['notes'])): ?>
                <div class="small text-dark mt-1">
                    <strong>Return Reason / Note:</strong> <?= htmlspecialchars($return['notes']) ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Signatures -->
        <div class="row signature-box">
            <div class="col-6 text-center">
                <div class="small text-muted">Customer Signature</div>
            </div>
            <div class="col-6 text-center">
                <div class="small text-muted">Authorized Storekeeper / Manager</div>
            </div>
        </div>

        <div class="text-center text-muted small mt-4" style="font-size: 11px;">
            Thank you for shopping at <?= htmlspecialchars($business_name) ?>. This is a computer generated return receipt.
        </div>
    </div>
</div>

<script>
    // Auto prompt print if ?autoprint=1
    if (new URLSearchParams(window.location.search).get('autoprint') === '1') {
        window.addEventListener('load', () => {
            window.print();
        });
    }
</script>
</body>
</html>

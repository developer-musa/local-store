<?php
/**
 * Print Temporary Customer Bill / Sales Receipt
 * Abbas Wholesale / Irshad Super Store
 * 
 * Supports both:
 * 1. Temporary quotation/estimate receipt (pending status).
 * 2. Converted official sales receipt (after S. Product action).
 * Shows ALL products belonging to that customer's temporary bill.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$bill_id        = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$customer_param = isset($_GET['customer']) ? trim($_GET['customer']) : '';
$autoprint      = isset($_GET['autoprint']) && $_GET['autoprint'] == '1';

if ($bill_id <= 0 && empty($customer_param)) {
    die("Invalid Temporary Bill or Customer Name.");
}

$bill_items = [];

if (!empty($customer_param)) {
    // Fetch active pending items for this customer first
    $stmt = $pdo->prepare("SELECT 
        tb.*,
        s.invoice_number AS sale_invoice_no,
        s.sale_date AS converted_sale_date,
        s.payment_type AS sale_payment_type,
        s.discount AS sale_discount,
        p.barcode AS product_barcode
        FROM temporary_bills tb
        LEFT JOIN sales s ON tb.sale_id = s.id
        LEFT JOIN products p ON tb.product_id = p.id
        WHERE tb.customer_name = :cname AND tb.status = 'pending'
        ORDER BY tb.id ASC");
    $stmt->execute([':cname' => $customer_param]);
    $bill_items = $stmt->fetchAll();

    // If no pending items exist, fetch the latest converted items
    if (empty($bill_items)) {
        $stmt_conv = $pdo->prepare("SELECT 
            tb.*,
            s.invoice_number AS sale_invoice_no,
            s.sale_date AS converted_sale_date,
            s.payment_type AS sale_payment_type,
            s.discount AS sale_discount,
            p.barcode AS product_barcode
            FROM temporary_bills tb
            LEFT JOIN sales s ON tb.sale_id = s.id
            LEFT JOIN products p ON tb.product_id = p.id
            WHERE tb.customer_name = :cname AND tb.status = 'converted'
            ORDER BY tb.id DESC");
        $stmt_conv->execute([':cname' => $customer_param]);
        $all_conv = $stmt_conv->fetchAll();
        if (!empty($all_conv)) {
            $latest_inv_no = $all_conv[0]['sale_invoice_no'] ?? null;
            if ($latest_inv_no) {
                $bill_items = array_values(array_filter($all_conv, function($it) use ($latest_inv_no) {
                    return $it['sale_invoice_no'] == $latest_inv_no;
                }));
            } else {
                $bill_items = $all_conv;
            }
        }
    }
} elseif ($bill_id > 0) {
    // Fetch target bill
    $stmt = $pdo->prepare("SELECT 
        tb.*,
        s.invoice_number AS sale_invoice_no,
        s.sale_date AS converted_sale_date,
        s.payment_type AS sale_payment_type,
        s.discount AS sale_discount,
        p.barcode AS product_barcode
        FROM temporary_bills tb
        LEFT JOIN sales s ON tb.sale_id = s.id
        LEFT JOIN products p ON tb.product_id = p.id
        WHERE tb.id = :id");
    $stmt->execute([':id' => $bill_id]);
    $main_bill = $stmt->fetch();

    if ($main_bill) {
        if ($main_bill['status'] === 'converted' && !empty($main_bill['sale_invoice_no'])) {
            $stmt_all = $pdo->prepare("SELECT 
                tb.*,
                s.invoice_number AS sale_invoice_no,
                s.sale_date AS converted_sale_date,
                s.payment_type AS sale_payment_type,
                s.discount AS sale_discount,
                p.barcode AS product_barcode
                FROM temporary_bills tb
                LEFT JOIN sales s ON tb.sale_id = s.id
                LEFT JOIN products p ON tb.product_id = p.id
                WHERE tb.customer_name = :cname AND s.invoice_number = :inv
                ORDER BY tb.id ASC");
            $stmt_all->execute([':cname' => $main_bill['customer_name'], ':inv' => $main_bill['sale_invoice_no']]);
            $bill_items = $stmt_all->fetchAll();
        } else {
            // Fetch all items for this customer with the same status
            $stmt_all = $pdo->prepare("SELECT 
                tb.*,
                s.invoice_number AS sale_invoice_no,
                s.sale_date AS converted_sale_date,
                s.payment_type AS sale_payment_type,
                s.discount AS sale_discount,
                p.barcode AS product_barcode
                FROM temporary_bills tb
                LEFT JOIN sales s ON tb.sale_id = s.id
                LEFT JOIN products p ON tb.product_id = p.id
                WHERE tb.customer_name = :cname AND tb.status = :st
                ORDER BY tb.id ASC");
            $stmt_all->execute([':cname' => $main_bill['customer_name'], ':st' => $main_bill['status']]);
            $bill_items = $stmt_all->fetchAll();
        }
        if (empty($bill_items)) {
            $bill_items = [$main_bill];
        }
    }
}

if (empty($bill_items)) {
    die("No temporary bill records found for this customer.");
}

$first_bill     = $bill_items[0];
$customer_name  = $first_bill['customer_name'];
$customer_phone = $first_bill['customer_phone'];
$bill_number    = $first_bill['bill_number'];
$created_at     = $first_bill['created_at'];
$expires_at     = $first_bill['expires_at'];
$status         = $first_bill['status'];
$sale_inv_no    = $first_bill['sale_invoice_no'];
$sale_date      = $first_bill['converted_sale_date'];

$grand_total = 0.00;
$total_qty   = 0;
foreach ($bill_items as $item) {
    $grand_total += (float)$item['total_amount'];
    $total_qty   += (int)$item['quantity'];
}

$business_name  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';
$business_phone = function_exists('getSetting') ? getSetting('business_phone', '0300-1234567') : '0300-1234567';
$business_addr  = function_exists('getSetting') ? getSetting('business_address', 'Main Bazar') : 'Main Bazar';

$is_converted = ($status === 'converted');
$is_expired   = ($status === 'expired');
$is_cancelled = ($status === 'cancelled');

$days_left = max(0, (int)floor((strtotime($expires_at) - time()) / 86400));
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
    <title><?= $is_converted ? 'Official Sales Receipt' : 'Temporary Customer Bill' ?> - <?= htmlspecialchars($customer_name) ?></title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body {
            background-color: #f1f5f9;
            color: #1e293b;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            font-size: 13px;
        }

        .receipt-container {
            max-width: 620px;
            margin: 30px auto;
            background: #ffffff;
            padding: 32px 38px;
            border-radius: 14px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
            border: 1px solid #e2e8f0;
            position: relative;
        }

        .receipt-header {
            text-align: center;
            border-bottom: 2px dashed #cbd5e1;
            padding-bottom: 16px;
            margin-bottom: 18px;
        }

        .brand-title {
            font-size: 1.5rem;
            font-weight: 800;
            color: #0f172a;
            letter-spacing: -0.02em;
            margin: 0;
            text-transform: uppercase;
        }

        .brand-sub {
            font-size: 0.85rem;
            color: #64748b;
            margin: 3px 0 0 0;
        }

        .receipt-type-badge {
            display: inline-block;
            margin-top: 8px;
            padding: 4px 14px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .badge-estimate {
            background-color: #e0f2fe;
            color: #0369a1;
            border: 1px solid #bae6fd;
        }

        .badge-purchased {
            background-color: #dcfce7;
            color: #15803d;
            border: 1px solid #86efac;
        }

        .meta-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
            margin-bottom: 18px;
            font-size: 0.85rem;
            background: #f8fafc;
            padding: 12px 14px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
        }

        .meta-label {
            color: #64748b;
            font-size: 0.775rem;
            text-transform: uppercase;
            font-weight: 600;
        }

        .meta-value {
            color: #0f172a;
            font-weight: 700;
        }

        .table-receipt {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }

        .table-receipt th {
            border-bottom: 2px solid #cbd5e1;
            padding: 8px 10px;
            font-size: 0.775rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #475569;
            background: #f8fafc;
        }

        .table-receipt td {
            padding: 10px 10px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.9rem;
        }

        .totals-box {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            margin-bottom: 20px;
            gap: 4px;
        }

        .totals-row {
            display: flex;
            justify-content: space-between;
            width: 280px;
            font-size: 0.9rem;
            padding: 3px 0;
        }

        .grand-total-row {
            border-top: 2px solid #0f172a;
            border-bottom: 2px solid #0f172a;
            padding: 6px 0;
            font-size: 1.15rem;
            font-weight: 800;
            color: #0f172a;
            margin-top: 4px;
        }

        .policy-notice {
            background-color: #f8fafc;
            border: 1px dashed #cbd5e1;
            border-radius: 8px;
            padding: 10px 12px;
            font-size: 0.775rem;
            color: #64748b;
            line-height: 1.45;
            text-align: center;
            margin-bottom: 18px;
        }

        .receipt-footer {
            text-align: center;
            font-size: 0.8rem;
            color: #94a3b8;
            border-top: 1px dashed #cbd5e1;
            padding-top: 14px;
        }

        .no-print-bar {
            max-width: 620px;
            margin: 20px auto 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        @media print {
            body {
                background: #ffffff !important;
                color: #000000 !important;
            }
            .no-print, .no-print-bar {
                display: none !important;
            }
            .receipt-container {
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
                margin: 0 auto !important;
                max-width: 100% !important;
            }
            .meta-grid {
                background: #ffffff !important;
                border: 1px solid #000000 !important;
            }
        }
    </style>
</head>
<body>

    <!-- Action Toolbar (Hidden during print) -->
    <div class="no-print-bar">
        <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1 fw-bold" onclick="closePrintAndReturn()" title="Return to Temporary Bills">
            <i class="bi bi-arrow-left"></i> Back to Temporary Bills
        </button>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1 fw-bold" onclick="window.print()">
                <i class="bi bi-printer-fill"></i> Print Bill / PDF
            </button>
        </div>
    </div>

    <!-- Printable Receipt Container -->
    <div class="receipt-container">

        <!-- Store Header -->
        <div class="receipt-header">
            <h1 class="brand-title"><?= htmlspecialchars($business_name) ?></h1>
            <p class="brand-sub"><?= htmlspecialchars($business_addr) ?> | Ph: <?= htmlspecialchars($business_phone) ?></p>
            
            <?php if ($is_converted): ?>
                <div class="receipt-type-badge badge-purchased">
                    <i class="bi bi-check-circle-fill"></i> Official Sales Receipt / Tax Invoice
                </div>
            <?php else: ?>
                <div class="receipt-type-badge badge-estimate">
                    <i class="bi bi-file-earmark-text"></i> Temporary Estimate / عارضی بل
                </div>
            <?php endif; ?>
        </div>

        <!-- Meta Details -->
        <div class="meta-grid">
            <div>
                <div class="meta-label">Customer Name</div>
                <div class="meta-value"><?= htmlspecialchars($customer_name) ?></div>
                <?php if (!empty($customer_phone)): ?>
                    <div style="font-size: 0.8rem; color: #475569;"><?= htmlspecialchars($customer_phone) ?></div>
                <?php endif; ?>
            </div>
            <div style="text-align: right;">
                <div class="meta-label"><?= $is_converted ? 'Invoice #' : 'Bill Number' ?></div>
                <div class="meta-value" style="color: #0284c7;">
                    <?= $is_converted ? htmlspecialchars($sale_inv_no ?: $bill_number) : htmlspecialchars($bill_number) ?>
                </div>
            </div>
            <div>
                <div class="meta-label">Date & Time</div>
                <div class="meta-value">
                    <?= date('d M Y, h:i A', strtotime($is_converted && $sale_date ? $sale_date : $created_at)) ?>
                </div>
            </div>
            <div style="text-align: right;">
                <div class="meta-label">Status</div>
                <div class="meta-value" style="text-transform: uppercase;">
                    <?php if ($is_converted): ?>
                        <span style="color: <?= ($first_bill['sale_payment_type'] ?? '') === 'credit' ? '#dc2626' : '#15803d' ?>;">
                            <?= ($first_bill['sale_payment_type'] ?? '') === 'credit' ? 'CREDIT / QARZ (KHATA)' : 'PAID (CASH)' ?>
                        </span>
                    <?php elseif ($is_expired): ?>
                        <span style="color: #dc2626;">EXPIRED</span>
                    <?php elseif ($is_cancelled): ?>
                        <span style="color: #64748b;">CANCELLED</span>
                    <?php else: ?>
                        <span style="color: #0284c7;">ESTIMATE (<?= $days_left ?>d left)</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- All Products Table -->
        <table class="table-receipt">
            <thead>
                <tr>
                    <th style="width: 30px; text-align: center;">#</th>
                    <th>Product Name</th>
                    <th style="text-align: right;">Price (PKR)</th>
                    <th style="text-align: center;">Qty</th>
                    <th style="text-align: right;">Total Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bill_items as $index => $item): ?>
                    <tr>
                        <td style="text-align: center; color: #64748b;"><?= $index + 1 ?></td>
                        <td>
                            <div style="font-weight: 700; color: #0f172a;"><?= htmlspecialchars($item['product_name']) ?></div>
                            <?php if (!empty($item['product_barcode'])): ?>
                                <div style="font-size: 0.75rem; color: #64748b;">Code: <?= htmlspecialchars($item['product_barcode']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($item['notes'])): ?>
                                <div style="font-size: 0.75rem; color: #475569; font-style: italic;">Note: <?= htmlspecialchars($item['notes']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td style="text-align: right; font-weight: 600;">
                            Rs <?= number_format($item['product_price'], 2) ?>
                        </td>
                        <td style="text-align: center; font-weight: 700;">
                            <?= (int)$item['quantity'] ?>
                        </td>
                        <td style="text-align: right; font-weight: 800; color: #0f172a;">
                            Rs <?= number_format($item['total_amount'], 2) ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <!-- Totals Section -->
        <div class="totals-box">
            <div class="totals-row">
                <span style="color: #64748b;">Total Products / Units:</span>
                <span style="font-weight: 600;"><?= count($bill_items) ?> items (<?= $total_qty ?> units)</span>
            </div>
            <div class="totals-row">
                <span style="color: #64748b;">Sub Total:</span>
                <span style="font-weight: 600;">Rs <?= number_format($grand_total, 2) ?></span>
            </div>
            <div class="totals-row grand-total-row">
                <span>Grand Total:</span>
                <span style="color: #059669;">Rs <?= number_format($grand_total, 2) ?></span>
            </div>
        </div>

        <!-- Policy / Terms Notice -->
        <?php if (!$is_converted): ?>
            <div class="policy-notice">
                <strong>Notice:</strong> This is an estimate/quotation slip prepared for the customer. 
                It does not constitute a confirmed fiscal sale until confirmed and purchased. 
                Valid for <strong>10 days</strong> from issue date (Expires: <strong><?= date('d M Y', strtotime($expires_at)) ?></strong>).
            </div>
        <?php else: ?>
            <div class="policy-notice" style="background-color: #f0fdf4; border-color: #86efac; color: #166534;">
                <i class="bi bi-shield-check"></i> <strong>Purchase Confirmed:</strong> 
                Items paid and issued from inventory stock. Thank you for your business!
            </div>
        <?php endif; ?>

        <!-- Footer -->
        <div class="receipt-footer">
            <p style="margin: 0;">Thank you for visiting <?= htmlspecialchars($business_name) ?>!</p>
            <p style="font-size: 0.725rem; margin: 3px 0 0 0;">System Generated Slip | Abbas Retail Management</p>
        </div>

    </div>

    <script>
        function closePrintAndReturn() {
            // Return to the original temporary_bills.php page without opening a new window/tab
            if (window.opener && !window.opener.closed) {
                try {
                    window.opener.focus();
                } catch (e) {}
                window.close();
                return;
            }
            if (window.history.length > 1) {
                window.history.back();
                return;
            }
            window.close();
            // Fallback in case window.close() is prevented by browser
            setTimeout(function() {
                window.location.href = 'temporary_bills.php';
            }, 150);
        }

        // Close print window and return to original Temporary Bills page after printing
        window.addEventListener('afterprint', function() {
            if (window.opener && !window.opener.closed) {
                try {
                    window.opener.focus();
                } catch (e) {}
                setTimeout(function() {
                    window.close();
                }, 300);
            }
        });
    </script>

    <!-- Autoprint Script -->
    <?php if ($autoprint): ?>
    <script>
        window.addEventListener('load', function() {
            setTimeout(function() {
                window.print();
            }, 400);
        });
    </script>
    <?php endif; ?>

</body>
</html>

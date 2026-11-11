<?php
require_once __DIR__ . '/auth.php';
ob_start();
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

$invoice_number = trim($_GET['invoice_number'] ?? $_GET['bill_number'] ?? $_POST['invoice_number'] ?? $_POST['bill_number'] ?? '');

if ($invoice_number === '') {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Bill Number is required.'
    ]);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT 
        s.*, 
        p.name AS catalog_name, 
        p.barcode AS catalog_barcode, 
        p.quantity AS current_stock, 
        p.sale_price AS catalog_price 
    FROM sales s
    LEFT JOIN products p ON s.product_id = p.id
    WHERE s.invoice_number = :inv
    ORDER BY s.id ASC");
    $stmt->execute([':inv' => $invoice_number]);
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        if (ob_get_length()) ob_clean();
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => "Sale Bill #{$invoice_number} was not found in the system."
        ]);
        exit;
    }

    $original_sale_date = $rows[0]['sale_date'];
    $orig_ts = strtotime($original_sale_date);
    $diff_sec = time() - $orig_ts;

    // STRICT 5-DAY EDITING WINDOW RULE
    if ($diff_sec > (5 * 86400)) {
        $formatted_orig = date('d-M-Y, h:i A', $orig_ts);
        if (ob_get_length()) ob_clean();
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => "This bill (#{$invoice_number}) was created on {$formatted_orig} and is older than 5 days. It can no longer be edited or modified."
        ]);
        exit;
    }

    $items = [];
    $sub_total = 0.00;
    $total_discount = 0.00;
    $grand_total = 0.00;

    foreach ($rows as $row) {
        $qty = (int)$row['quantity'];
        $sale_price = (float)$row['sale_price'];
        $line_total = $sale_price * $qty;
        $disc = (float)($row['discount'] ?? 0.00);
        $net_total = (float)($row['total'] ?? ($line_total - $disc));
        $current_stock = (int)($row['current_stock'] ?? 0);

        // Available quantity for cart editing:
        // Current inventory stock + quantity already reserved in this bill
        $available_for_cart = $current_stock + $qty;

        $sub_total += $line_total;
        $total_discount += $disc;
        $grand_total += $net_total;

        $items[] = [
            'sale_id'           => (int)$row['id'],
            'product_id'        => (int)$row['product_id'],
            'name'              => $row['product_name'] ?: ($row['catalog_name'] ?? 'Product #' . $row['product_id']),
            'barcode'           => $row['catalog_barcode'] ?? '',
            'sale_price'        => $sale_price,
            'quantity'          => $qty,
            'current_stock'     => $current_stock,
            'availableQty'      => $available_for_cart,
            'line_total'        => $line_total,
            'discount'          => $disc,
            'net_total'         => $net_total,
            'returned_quantity' => (int)($row['returned_quantity'] ?? 0)
        ];
    }

    $payment_type = strtolower($rows[0]['payment_type'] ?? 'cash');
    $customer_id = !empty($rows[0]['customer_id']) ? (int)$rows[0]['customer_id'] : null;
    $paid_amount = 0.00;

    if ($payment_type === 'credit') {
        if ($customer_id) {
            $stmt_pm = $pdo->prepare("SELECT amount FROM credit_payments WHERE customer_id = :cid AND note LIKE :note ORDER BY id DESC LIMIT 1");
            $stmt_pm->execute([':cid' => $customer_id, ':note' => '%' . $invoice_number . '%']);
            $paid_val = $stmt_pm->fetchColumn();
            if ($paid_val !== false) {
                $paid_amount = (float)$paid_val;
            }
        }
        $due_amount = max(0.00, $grand_total - $paid_amount);
    } else {
        $paid_amount = $grand_total;
        $due_amount = 0.00;
    }

    $sec_remaining = (5 * 86400) - $diff_sec;
    $days_rem = (int)floor($sec_remaining / 86400);
    $hours_rem = (int)floor(($sec_remaining % 86400) / 3600);

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success' => true,
        'bill'    => [
            'invoice_number'     => $invoice_number,
            'original_sale_date' => $original_sale_date,
            'formatted_date'     => date('d-M-Y, h:i A', $orig_ts),
            'customer_id'        => $customer_id,
            'customer_name'      => $rows[0]['customer_name'] ?? '',
            'customer_phone'     => $rows[0]['customer_phone'] ?? '',
            'customer_address'   => $rows[0]['customer_address'] ?? '',
            'payment_type'       => $payment_type,
            'sub_total'          => $sub_total,
            'discount'           => $total_discount,
            'grand_total'        => $grand_total,
            'paid_amount'        => $paid_amount,
            'due_amount'         => $due_amount,
            'seconds_remaining'  => $sec_remaining,
            'remaining_text'     => "{$days_rem}d {$hours_rem}h left to edit",
            'items'              => $items
        ]
    ]);
    exit;

} catch (PDOException $e) {
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage()
    ]);
    exit;
}

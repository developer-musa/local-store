<?php
/**
 * Daily Sales Invoices Details Endpoint
 * Irshad Super Store
 */

require_once __DIR__ . '/auth.php';
ob_start();
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');

$date = isset($_GET['date']) ? trim($_GET['date']) : '';

// Validate YYYY-MM-DD
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => 'Valid date (YYYY-MM-DD) is required.'
    ]);
    exit;
}

try {
    // Query line items and invoice details for the specified date
    $sql = "SELECT 
        s.id AS sale_id,
        COALESCE(NULLIF(s.invoice_number, ''), CONCAT('INV-', LPAD(s.id, 6, '0'))) AS invoice_number,
        COALESCE(NULLIF(TRIM(s.customer_name), ''), NULLIF(TRIM(c.name), ''), 'Walk-in Customer') AS customer_name,
        COALESCE(NULLIF(TRIM(s.customer_phone), ''), c.phone, '') AS customer_phone,
        s.product_name,
        s.quantity AS quantity,
        s.sale_price,
        s.discount,
        s.total AS total_amount,
        s.profit,
        s.payment_type,
        s.sale_date
    FROM sales s
    LEFT JOIN customers c ON s.customer_id = c.id
    WHERE DATE(s.sale_date) = :sdate
      AND s.return_status != 'full'
    ORDER BY s.id DESC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':sdate' => $date]);
    $rows = $stmt->fetchAll();

    $items = [];
    $total_day_sales = 0.00;
    $total_day_profit = 0.00;
    $distinct_invoices = [];

    foreach ($rows as $row) {
        $tot = (float)$row['total_amount'];
        $profit = (float)$row['profit'];
        $qty = (float)$row['quantity'];
        $sp = (float)$row['sale_price'];
        $ptype = strtolower($row['payment_type'] ?? 'cash');

        // Cash sales are fully paid on the spot; credit sales have outstanding due unless paid
        if ($ptype === 'credit') {
            $inv_paid = 0.00;
            $inv_due = $tot;
        } else {
            $inv_paid = $tot;
            $inv_due = 0.00;
        }

        $total_day_sales += $tot;
        $total_day_profit += $profit;
        $distinct_invoices[$row['invoice_number']] = true;

        $items[] = [
            'invoice_number' => $row['invoice_number'],
            'customer_name'  => $row['customer_name'],
            'customer_phone' => $row['customer_phone'],
            'product_name'   => $row['product_name'] ?: 'Item #' . $row['sale_id'],
            'quantity'       => $qty,
            'sale_price'     => $sp,
            'sale_price_fmt' => 'Rs ' . number_format($sp, 2),
            'total_amount'   => $tot,
            'total_fmt'      => 'Rs ' . number_format($tot, 2),
            'paid_amount'    => $inv_paid,
            'paid_fmt'       => 'Rs ' . number_format($inv_paid, 2),
            'due_amount'     => $inv_due,
            'due_fmt'        => 'Rs ' . number_format($inv_due, 2),
            'profit'         => $profit,
            'profit_fmt'     => 'Rs ' . number_format($profit, 2),
            'payment_type'   => $row['payment_type'],
            'sale_date_raw'  => $row['sale_date'],
            'date_formatted' => date('d M Y, h:i A', strtotime($row['sale_date'])),
            'print_url'      => 'javascript:window.print();'
        ];
    }

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success'             => true,
        'date'                => $date,
        'date_title'          => date('d F Y', strtotime($date)),
        'total_invoices'      => count($distinct_invoices),
        'total_items'         => count($items),
        'total_day_sales'     => $total_day_sales,
        'total_day_sales_fmt' => 'Rs ' . number_format($total_day_sales, 2),
        'total_day_profit'    => $total_day_profit,
        'total_day_profit_fmt'=> 'Rs ' . number_format($total_day_profit, 2),
        'items'               => $items,
        'invoices'            => $items
    ]);
    exit;

} catch (Exception $e) {
    error_log("Daily Sales Details Error: " . $e->getMessage());
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to load daily sales details.'
    ]);
    exit;
}

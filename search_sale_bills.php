<?php
require_once __DIR__ . '/auth.php';
ob_start();
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

$query = isset($_GET['q']) ? trim($_GET['q']) : '';

try {
    // 5-day editing window limit strictly enforced: sale_date >= NOW() - INTERVAL 5 DAY
    $sql = "SELECT 
        COALESCE(NULLIF(invoice_number, ''), CONCAT('INV-', LPAD(id, 6, '0'))) AS invoice_number,
        customer_id,
        COALESCE(NULLIF(TRIM(customer_name), ''), 'Walk-in Customer') AS customer_name,
        COALESCE(TRIM(customer_phone), '') AS customer_phone,
        COALESCE(TRIM(customer_address), '') AS customer_address,
        payment_type,
        MIN(sale_date) AS original_sale_date,
        COUNT(id) AS item_count,
        SUM(sale_price * quantity) AS sub_total,
        SUM(discount) AS discount,
        SUM(total) AS grand_total
    FROM sales
    WHERE sale_date >= DATE_SUB(NOW(), INTERVAL 5 DAY)";

    $params = [];

    if ($query !== '') {
        $sql .= " AND (invoice_number LIKE :q OR customer_name LIKE :q OR customer_phone LIKE :q)";
        $params[':q'] = '%' . $query . '%';
    }

    $sql .= " GROUP BY invoice_number ORDER BY original_sale_date DESC LIMIT 25";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $bills = [];
    $now_ts = time();

    foreach ($rows as $row) {
        $orig_ts = strtotime($row['original_sale_date']);
        $diff_sec = $now_ts - $orig_ts;

        // Double-check: skip any bill older than 5 days (5 * 86400 seconds)
        if ($diff_sec > (5 * 86400)) {
            continue;
        }

        $sec_remaining = (5 * 86400) - $diff_sec;
        $days_rem = (int)floor($sec_remaining / 86400);
        $hours_rem = (int)floor(($sec_remaining % 86400) / 3600);

        if ($days_rem > 0) {
            $remaining_text = "{$days_rem}d {$hours_rem}h left to edit";
        } else {
            $remaining_text = "{$hours_rem}h left to edit";
        }

        $bills[] = [
            'invoice_number'     => $row['invoice_number'],
            'customer_name'      => $row['customer_name'],
            'customer_phone'     => $row['customer_phone'],
            'customer_address'   => $row['customer_address'],
            'payment_type'       => $row['payment_type'] ?? 'cash',
            'original_sale_date' => $row['original_sale_date'],
            'formatted_date'     => date('d-M-Y, h:i A', $orig_ts),
            'item_count'         => (int)$row['item_count'],
            'sub_total'          => (float)$row['sub_total'],
            'discount'           => (float)$row['discount'],
            'grand_total'        => (float)$row['grand_total'],
            'seconds_remaining'  => $sec_remaining,
            'remaining_text'     => $remaining_text
        ];
    }

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success' => true,
        'bills'   => $bills
    ]);
    exit;

} catch (PDOException $e) {
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database search error: ' . $e->getMessage()
    ]);
    exit;
}

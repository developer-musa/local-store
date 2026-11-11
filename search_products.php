<?php
require_once __DIR__ . '/auth.php';
ob_start();
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

$query = isset($_GET['q']) ? trim($_GET['q']) : '';

if ($query === '') {
    if (ob_get_length()) ob_clean();
    echo json_encode([]);
    exit;
}

try {
    // Search by partial product name or barcode (prepared statement)
    $stmt = $pdo->prepare("SELECT 
        id, 
        name, 
        barcode, 
        buying_price, 
        sale_price, 
        quantity, 
        image 
        FROM products 
        WHERE name LIKE :term OR barcode LIKE :term 
        ORDER BY 
            CASE 
                WHEN barcode = :exact THEN 1
                WHEN name LIKE :starts_with THEN 2
                ELSE 3
            END,
            name ASC 
        LIMIT 30");

    $term = '%' . $query . '%';
    $starts_with = $query . '%';

    $stmt->execute([
        ':term'        => $term,
        ':exact'       => $query,
        ':starts_with' => $starts_with
    ]);

    $results = $stmt->fetchAll();

    $products = [];
    foreach ($results as $row) {
        $qty = (int)$row['quantity'];
        $products[] = [
            'id'           => (int)$row['id'],
            'name'         => $row['name'],
            'barcode'      => $row['barcode'] ?? '',
            'buying_price' => (float)$row['buying_price'],
            'sale_price'   => (float)$row['sale_price'],
            'quantity'     => $qty,
            'is_out_of_stock' => ($qty <= 0),
            'image'        => (!empty($row['image']) && file_exists(__DIR__ . '/uploads/' . $row['image'])) ? 'uploads/' . $row['image'] : null
        ];
    }

    if (ob_get_length()) ob_clean();
    echo json_encode($products);
    exit;

} catch (PDOException $e) {
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode(['error' => 'Database search error: ' . $e->getMessage()]);
    exit;
}

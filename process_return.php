<?php
require_once __DIR__ . '/auth.php';
ob_start();
require_once 'config.php';

// Set response header to JSON
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (ob_get_length()) ob_clean();
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Invalid request method. POST required.']);
    exit;
}

// Retrieve raw JSON or form POST data
$input_json = file_get_contents('php://input');
$data = json_decode($input_json, true);

$sale_id = isset($data['sale_id']) ? (int)$data['sale_id'] : (isset($_POST['sale_id']) ? (int)$_POST['sale_id'] : 0);
$return_quantity = isset($data['return_quantity']) ? (int)$data['return_quantity'] : (isset($_POST['return_quantity']) ? (int)$_POST['return_quantity'] : 0);

if ($sale_id <= 0) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing Sale ID.']);
    exit;
}

if ($return_quantity <= 0) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Return quantity must be at least 1 unit.']);
    exit;
}

try {
    // Begin Database Transaction
    $pdo->beginTransaction();

    // 1. Fetch the sale row with row-level lock
    $stmt_sale = $pdo->prepare("SELECT id, product_id, product_name, quantity, buying_price, sale_price, total, profit, customer_name, customer_phone, returned_quantity, return_status, sale_date FROM sales WHERE id = :id FOR UPDATE");
    $stmt_sale->execute([':id' => $sale_id]);
    $sale = $stmt_sale->fetch();

    if (!$sale) {
        throw new Exception("Sale record #$sale_id was not found.");
    }

    $current_qty = (int)$sale['quantity'];
    $current_returned_qty = (int)($sale['returned_quantity'] ?? 0);
    $product_id = (int)$sale['product_id'];
    $product_name = $sale['product_name'];
    $customer_name = $sale['customer_name'];
    $sale_price = (float)$sale['sale_price'];
    $buying_price = (float)$sale['buying_price'];

    // 2. Validate return quantity against current active sold quantity
    if ($current_qty <= 0) {
        throw new Exception("This item has already been fully returned. No further units can be returned.");
    }

    if ($return_quantity > $current_qty) {
        throw new Exception("Return quantity ($return_quantity) exceeds the available sold quantity ($current_qty).");
    }

    // 3. Compute updated values
    $new_sale_qty = $current_qty - $return_quantity;
    $new_returned_qty = $current_returned_qty + $return_quantity;
    $new_total = $new_sale_qty * $sale_price;
    $new_profit = $new_sale_qty * ($sale_price - $buying_price);
    $new_status = ($new_sale_qty === 0) ? 'full' : 'partial';

    $return_amount = $return_quantity * $sale_price;
    $return_date = date('Y-m-d');
    $return_time = date('H:i:s');

    // 4. Update sales record
    $stmt_update_sale = $pdo->prepare("UPDATE sales SET 
        quantity = :qty, 
        total = :total, 
        profit = :profit, 
        returned_quantity = :ret_qty, 
        return_status = :ret_status 
        WHERE id = :id");
    $stmt_update_sale->execute([
        ':qty'        => $new_sale_qty,
        ':total'      => $new_total,
        ':profit'     => $new_profit,
        ':ret_qty'    => $new_returned_qty,
        ':ret_status' => $new_status,
        ':id'         => $sale_id
    ]);

    // 5. Increase inventory stock in products table
    $stmt_update_stock = $pdo->prepare("UPDATE products SET quantity = quantity + :ret_qty WHERE id = :prod_id");
    $stmt_update_stock->execute([
        ':ret_qty' => $return_quantity,
        ':prod_id' => $product_id
    ]);

    // 6. Insert record into returns table
    $stmt_insert_return = $pdo->prepare("INSERT INTO returns (
        sale_id, product_id, customer_name, product_name, returned_quantity, sale_price, return_amount, return_date, return_time
    ) VALUES (
        :sale_id, :product_id, :customer_name, :product_name, :returned_qty, :sale_price, :return_amount, :return_date, :return_time
    )");
    $stmt_insert_return->execute([
        ':sale_id'       => $sale_id,
        ':product_id'    => $product_id,
        ':customer_name' => $customer_name,
        ':product_name'  => $product_name,
        ':returned_qty'  => $return_quantity,
        ':sale_price'    => $sale_price,
        ':return_amount' => $return_amount,
        ':return_date'   => $return_date,
        ':return_time'   => $return_time
    ]);

    // 7. If this sale is connected to Customer Khata (credit_transactions), update credit transaction
    $stmt_update_credit_tx = $pdo->prepare("UPDATE credit_transactions SET 
        returned_quantity = returned_quantity + :ret_qty,
        total_amount = (quantity - (returned_quantity + :ret_qty)) * sale_price
        WHERE sale_id = :sale_id");
    $stmt_update_credit_tx->execute([
        ':ret_qty' => $return_quantity,
        ':sale_id' => $sale_id
    ]);

    // 8. Commit database transaction
    $pdo->commit();

    // Query refreshed metrics
    $metrics = getStoreDashboardMetrics($pdo);

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success'           => true,
        'message'           => "Successfully returned $return_quantity unit(s) of '$product_name'. Stock and sales updated.",
        'sale_id'           => $sale_id,
        'product_id'        => $product_id,
        'product_name'      => $product_name,
        'returned_quantity' => $return_quantity,
        'total_returned'    => $new_returned_qty,
        'remaining_qty'     => $new_sale_qty,
        'new_total'         => $new_total,
        'new_profit'        => $new_profit,
        'return_status'     => $new_status,
        'return_amount'     => $return_amount,
        'metrics'           => $metrics
    ]);
    exit;

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (ob_get_length()) ob_clean();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
    exit;
}

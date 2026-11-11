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

// Retrieve raw JSON or POST data
$input_json = file_get_contents('php://input');
$data = json_decode($input_json, true);

$items = $data['items'] ?? $_POST['items'] ?? [];

$customer_name = isset($data['customer_name']) ? trim($data['customer_name']) : (isset($_POST['customer_name']) ? trim($_POST['customer_name']) : null);
$customer_phone = isset($data['customer_phone']) ? trim($data['customer_phone']) : (isset($_POST['customer_phone']) ? trim($_POST['customer_phone']) : null);
$customer_address = isset($data['customer_address']) ? trim($data['customer_address']) : (isset($_POST['customer_address']) ? trim($_POST['customer_address']) : null);

$discount = isset($data['discount']) ? max(0.00, (float)$data['discount']) : (isset($_POST['discount']) ? max(0.00, (float)$_POST['discount']) : 0.00);
$paid_amount = isset($data['paid_amount']) ? max(0.00, (float)$data['paid_amount']) : (isset($_POST['paid_amount']) ? max(0.00, (float)$_POST['paid_amount']) : null);
$editing_invoice = isset($data['editing_invoice']) ? trim($data['editing_invoice']) : (isset($_POST['editing_invoice']) ? trim($_POST['editing_invoice']) : null);
if ($editing_invoice === '') $editing_invoice = null;

// Normalize empty strings to null for clean DB storage
$customer_name = ($customer_name === '' || $customer_name === false) ? null : $customer_name;
$customer_phone = ($customer_phone === '' || $customer_phone === false) ? null : $customer_phone;
$customer_address = ($customer_address === '' || $customer_address === false) ? null : $customer_address;

if (empty($items) || !is_array($items)) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'No products selected in the Current Sale table.']);
    exit;
}

$payment_type = isset($data['payment_type']) ? strtolower(trim($data['payment_type'])) : (isset($_POST['payment_type']) ? strtolower(trim($_POST['payment_type'])) : 'cash');
if (!in_array($payment_type, ['cash', 'credit'])) {
    $payment_type = 'cash';
}

if ($payment_type === 'credit' && empty($customer_name)) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Customer Name is required for Credit / Udhaar (Khata) sales.']);
    exit;
}

try {
    // Begin MySQL Transaction
    $pdo->beginTransaction();

    $customer_id = null;
    if ($payment_type === 'credit' || !empty($customer_name)) {
        // Match existing customer by phone (if provided) or by name
        if (!empty($customer_phone)) {
            $stmt_find = $pdo->prepare("SELECT id FROM customers WHERE phone = :phone LIMIT 1");
            $stmt_find->execute([':phone' => $customer_phone]);
            $found_id = $stmt_find->fetchColumn();
            if ($found_id) $customer_id = (int)$found_id;
        }

        if (!$customer_id && !empty($customer_name)) {
            $stmt_find = $pdo->prepare("SELECT id FROM customers WHERE name = :name LIMIT 1");
            $stmt_find->execute([':name' => $customer_name]);
            $found_id = $stmt_find->fetchColumn();
            if ($found_id) $customer_id = (int)$found_id;
        }

        // If not found and customer_name exists, create new customer record
        if (!$customer_id && !empty($customer_name)) {
            $stmt_new_cust = $pdo->prepare("INSERT INTO customers (name, phone, address) VALUES (:name, :phone, :address)");
            $stmt_new_cust->execute([
                ':name'    => $customer_name,
                ':phone'   => $customer_phone,
                ':address' => $customer_address
            ]);
            $customer_id = (int)$pdo->lastInsertId();
        } elseif ($customer_id && (!empty($customer_phone) || !empty($customer_address))) {
            // Update customer details if new info was provided
            $stmt_upd_cust = $pdo->prepare("UPDATE customers SET 
                phone = COALESCE(NULLIF(:phone, ''), phone), 
                address = COALESCE(NULLIF(:address, ''), address) 
                WHERE id = :id");
            $stmt_upd_cust->execute([
                ':phone'   => $customer_phone,
                ':address' => $customer_address,
                ':id'      => $customer_id
            ]);
        }
    }

    $processed_items = [];
    $sub_total = 0.00;
    $total_buying_cost = 0.00;
    $existing_returns_by_product = [];

    if ($editing_invoice !== null) {
        // Fetch and lock existing sale records for this bill
        $stmt_get_existing = $pdo->prepare("SELECT * FROM sales WHERE invoice_number = :inv FOR UPDATE");
        $stmt_get_existing->execute([':inv' => $editing_invoice]);
        $existing_rows = $stmt_get_existing->fetchAll();

        if (empty($existing_rows)) {
            throw new Exception("Original Sale Bill #{$editing_invoice} was not found.");
        }

        $original_sale_date = $existing_rows[0]['sale_date'];
        $orig_ts = strtotime($original_sale_date);

        // STRICT 5-DAY EDITING WINDOW ENFORCEMENT
        if ((time() - $orig_ts) > (5 * 86400)) {
            throw new Exception("This bill (#{$editing_invoice}) was created on " . date('d-M-Y, h:i A', $orig_ts) . ". Bills can ONLY be edited within 5 days of original sale. This bill is no longer editable.");
        }

        // Preserve original invoice ID and original sale date/time
        $invoice_id = $editing_invoice;
        $sale_date  = $original_sale_date;
        $tx_date    = date('Y-m-d', $orig_ts);
        $tx_time    = date('H:i:s', $orig_ts);

        // 1. Restore stock of previously sold items for this invoice back to products table
        $stmt_restore = $pdo->prepare("UPDATE products SET quantity = quantity + :qty WHERE id = :id");
        foreach ($existing_rows as $er) {
            $stmt_restore->execute([
                ':qty' => (int)$er['quantity'],
                ':id'  => (int)$er['product_id']
            ]);
        }

        // 2. Delete old credit transactions associated with old sale records of this invoice
        $old_sale_ids = array_column($existing_rows, 'id');
        if (!empty($old_sale_ids)) {
            $in_clause = implode(',', array_fill(0, count($old_sale_ids), '?'));
            $stmt_del_cr = $pdo->prepare("DELETE FROM credit_transactions WHERE sale_id IN ($in_clause)");
            $stmt_del_cr->execute($old_sale_ids);
        }

        // 3. Delete previous credit payment recorded at time of sale for this invoice
        $stmt_del_pm = $pdo->prepare("DELETE FROM credit_payments WHERE note LIKE :note");
        $stmt_del_pm->execute([':note' => '%' . $editing_invoice . '%']);

        // 4. Map existing returns to preserve return tracking
        foreach ($existing_rows as $er) {
            $pid = (int)$er['product_id'];
            $ret_q = (int)($er['returned_quantity'] ?? 0);
            if ($ret_q > 0) {
                $existing_returns_by_product[$pid] = ($existing_returns_by_product[$pid] ?? 0) + $ret_q;
            }
        }

        // 5. Delete old sales records for this invoice
        $stmt_del_sales = $pdo->prepare("DELETE FROM sales WHERE invoice_number = :inv");
        $stmt_del_sales->execute([':inv' => $editing_invoice]);

    } else {
        $sale_date = date('Y-m-d H:i:s');
        $tx_date = date('Y-m-d', strtotime($sale_date));
        $tx_time = date('H:i:s', strtotime($sale_date));
        $invoice_id = 'INV-' . date('Ymd-His') . '-' . strtoupper(substr(uniqid(), -4));
    }

    // First pass: validate all items and stock
    $stmt_check = $pdo->prepare("SELECT id, name, barcode, buying_price, sale_price, quantity FROM products WHERE id = :id FOR UPDATE");
    
    $item_records = [];
    foreach ($items as $item) {
        $product_id = isset($item['product_id']) ? (int)$item['product_id'] : 0;
        $sell_quantity = isset($item['quantity']) ? (int)$item['quantity'] : 0;

        if ($product_id <= 0 || $sell_quantity <= 0) {
            throw new Exception("Invalid product ID or quantity specified.");
        }

        $stmt_check->execute([':id' => $product_id]);
        $product = $stmt_check->fetch();

        if (!$product) {
            throw new Exception("Product ID #$product_id not found in inventory.");
        }

        $available_stock = (int)$product['quantity'];
        $product_name = $product['name'];
        $product_barcode = $product['barcode'] ?? '';
        $buying_price = (float)$product['buying_price'];
        $sale_price = (float)$product['sale_price'];

        if ($available_stock <= 0) {
            throw new Exception("Out of Stock: '$product_name' has 0 available units.");
        }

        if ($available_stock < $sell_quantity) {
            throw new Exception("Insufficient Stock for '$product_name'. Available: $available_stock, Requested: $sell_quantity.");
        }

        $line_total = $sale_price * $sell_quantity;
        $line_cost = $buying_price * $sell_quantity;
        $sub_total += $line_total;
        $total_buying_cost += $line_cost;

        $item_records[] = [
            'product_id'      => $product_id,
            'name'            => $product_name,
            'barcode'         => $product_barcode,
            'quantity'        => $sell_quantity,
            'available_stock' => $available_stock,
            'buying_price'    => $buying_price,
            'sale_price'      => $sale_price,
            'line_total'      => $line_total,
            'line_cost'       => $line_cost
        ];
    }

    // Validate discount
    if ($discount > $sub_total) {
        $discount = $sub_total;
    }
    $grand_total = max(0.00, $sub_total - $discount);

    // Prepare insert & update statements
    $stmt_insert_sale = $pdo->prepare("INSERT INTO sales (
        invoice_number, product_id, customer_id, product_name, quantity, returned_quantity, return_status, buying_price, sale_price, total, discount, profit, customer_name, customer_phone, customer_address, payment_type, sale_date
    ) VALUES (
        :invoice_number, :product_id, :customer_id, :product_name, :quantity, :returned_quantity, :return_status, :buying_price, :sale_price, :total, :discount, :profit, :customer_name, :customer_phone, :customer_address, :payment_type, :sale_date
    )");
    $stmt_update_stock = $pdo->prepare("UPDATE products SET quantity = quantity - :qty WHERE id = :id");
    
    $stmt_insert_credit = $pdo->prepare("INSERT INTO credit_transactions (
        customer_id, sale_id, product_id, product_name, quantity, returned_quantity, sale_price, total_amount, transaction_type, transaction_date, transaction_time
    ) VALUES (
        :customer_id, :sale_id, :product_id, :product_name, :quantity, :returned_quantity, :sale_price, :total_amount, 'credit', :tx_date, :tx_time
    )");

    $stmt_insert_payment = $pdo->prepare("INSERT INTO credit_payments (
        customer_id, amount, payment_date, payment_time, note
    ) VALUES (
        :customer_id, :amount, :payment_date, :payment_time, :note
    )");

    foreach ($item_records as $rec) {
        // Proportionate discount per line item
        $item_ratio = $sub_total > 0 ? ($rec['line_total'] / $sub_total) : 0;
        $item_discount = round($discount * $item_ratio, 2);
        $item_net_total = max(0.00, $rec['line_total'] - $item_discount);
        $item_profit = $item_net_total - $rec['line_cost'];

        $item_ret_qty = (int)($existing_returns_by_product[$rec['product_id']] ?? 0);
        $item_ret_status = 'none';
        if ($item_ret_qty > 0) {
            $item_ret_status = ($item_ret_qty >= $rec['quantity']) ? 'full' : 'partial';
        }

        // Save sale record
        $stmt_insert_sale->execute([
            ':invoice_number'    => $invoice_id,
            ':product_id'        => $rec['product_id'],
            ':customer_id'       => $customer_id,
            ':product_name'      => $rec['name'],
            ':quantity'          => $rec['quantity'],
            ':returned_quantity' => $item_ret_qty,
            ':return_status'     => $item_ret_status,
            ':buying_price'      => $rec['buying_price'],
            ':sale_price'        => $rec['sale_price'],
            ':total'             => $item_net_total,
            ':discount'          => $item_discount,
            ':profit'            => $item_profit,
            ':customer_name'     => $customer_name,
            ':customer_phone'    => $customer_phone,
            ':customer_address'  => $customer_address,
            ':payment_type'      => $payment_type,
            ':sale_date'         => $sale_date
        ]);
        $sale_id = (int)$pdo->lastInsertId();

        // If Credit sale, record credit transaction in Customer Khata
        if ($payment_type === 'credit' && $customer_id) {
            $stmt_insert_credit->execute([
                ':customer_id'         => $customer_id,
                ':sale_id'             => $sale_id,
                ':product_id'          => $rec['product_id'],
                ':product_name'        => $rec['name'],
                ':quantity'            => $rec['quantity'],
                ':returned_quantity'   => $item_ret_qty,
                ':sale_price'          => $rec['sale_price'],
                ':total_amount'        => $item_net_total,
                ':tx_date'             => $tx_date,
                ':tx_time'             => $tx_time
            ]);
        }

        // Reduce product stock
        $stmt_update_stock->execute([
            ':qty' => $rec['quantity'],
            ':id'  => $rec['product_id']
        ]);

        $processed_items[] = [
            'product_id'   => $rec['product_id'],
            'name'         => $rec['name'],
            'barcode'      => $rec['barcode'],
            'quantity'     => $rec['quantity'],
            'sale_price'   => $rec['sale_price'],
            'total'        => $rec['line_total'],
            'net_total'    => $item_net_total,
            'remaining_qty'=> $rec['available_stock'] - $rec['quantity']
        ];
    }

    // If Credit sale with immediate partial cash received, record the payment in credit_payments
    if ($payment_type === 'credit' && $customer_id && $paid_amount !== null && $paid_amount > 0) {
        $stmt_insert_payment->execute([
            ':customer_id'   => $customer_id,
            ':amount'        => min($paid_amount, $grand_total),
            ':payment_date'  => $tx_date,
            ':payment_time'  => $tx_time,
            ':note'          => 'Paid at time of sale (' . $invoice_id . ')'
        ]);
    }

    // If this sale was converted from a temporary bill, mark it converted
    $temp_bill_customer = isset($data['temp_bill_customer']) ? trim($data['temp_bill_customer']) : (isset($_POST['temp_bill_customer']) ? trim($_POST['temp_bill_customer']) : null);
    if (!empty($temp_bill_customer)) {
        $stmt_conv_tb = $pdo->prepare("UPDATE temporary_bills SET status = 'converted', sale_id = :sid WHERE customer_name = :cname AND status = 'pending'");
        $stmt_conv_tb->execute([':sid' => $sale_id, ':cname' => $temp_bill_customer]);
    }

    // Commit Transaction
    $pdo->commit();

    // Query refreshed dashboard metrics immediately
    $metrics = getStoreDashboardMetrics($pdo);

    $effective_paid = ($payment_type === 'cash') ? ($paid_amount ?? $grand_total) : ($paid_amount ?? 0.00);
    $effective_due = max(0.00, $grand_total - $effective_paid);

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success'           => true,
        'message'           => $editing_invoice ? ("Sale Bill #{$invoice_id} updated and reprinted successfully") : ($payment_type === 'credit' ? 'Credit sale recorded to Customer Khata successfully' : 'Sale completed successfully'),
        'is_edited'         => !empty($editing_invoice),
        'invoice_id'        => $invoice_id,
        'sale_date'         => date('d-M-Y, h:i A', strtotime($sale_date)),
        'customer_id'       => $customer_id,
        'customer_name'     => $customer_name,
        'customer_phone'    => $customer_phone,
        'customer_address'  => $customer_address,
        'payment_type'      => $payment_type,
        'items'             => $processed_items,
        'sub_total'         => $sub_total,
        'discount'          => $discount,
        'grand_total'       => $grand_total,
        'paid_amount'       => $effective_paid,
        'due_amount'        => $effective_due,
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

<?php
/**
 * Supplier & Wholesale Khata Action Controller
 * Abbas Wholesale / Irshad Super Store
 * Handles CRUD for Wholesale Suppliers, Credit Purchases, Product Inventory Stock-In, and Payments.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

// Accept only POST requests
global $pdo;
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: wholesale_khata.php");
    exit;
}

$action = trim($_POST['action'] ?? '');
$is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

function sendResponse($success, $message, $redirect_url = 'wholesale_khata.php', $extra = []) {
    global $is_ajax;
    if ($is_ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge([
            'success' => $success,
            'message' => $message
        ], $extra));
        exit;
    }

    $separator = (strpos($redirect_url, '?') !== false) ? '&' : '?';
    $param = $success ? 'msg=' . urlencode($message) : 'error=' . urlencode($message);
    header("Location: " . $redirect_url . $separator . $param);
    exit;
}

// -------------------------------------------------------------
// 1. ADD SUPPLIER
// -------------------------------------------------------------
if ($action === 'add_supplier') {
    $name    = trim($_POST['name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $notes   = trim($_POST['notes'] ?? '');

    if (empty($name)) {
        sendResponse(false, 'Supplier Name is required.', 'wholesale_khata.php');
    }

    try {
        $stmt = $pdo->prepare("INSERT INTO supplier_accounts (name, phone, address, notes, status) VALUES (:name, :phone, :address, :notes, 'active')");
        $stmt->execute([
            ':name'    => $name,
            ':phone'   => $phone ?: null,
            ':address' => $address ?: null,
            ':notes'   => $notes ?: null
        ]);
        $new_id = (int)$pdo->lastInsertId();

        sendResponse(true, "Supplier '{$name}' created successfully.", "supplier_khata.php?id={$new_id}", ['supplier_id' => $new_id]);
    } catch (PDOException $e) {
        sendResponse(false, 'Database error while creating supplier: ' . $e->getMessage(), 'wholesale_khata.php');
    }
}

// -------------------------------------------------------------
// 2. EDIT SUPPLIER
// -------------------------------------------------------------
elseif ($action === 'edit_supplier') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $name        = trim($_POST['name'] ?? '');
    $phone       = trim($_POST['phone'] ?? '');
    $address     = trim($_POST['address'] ?? '');
    $notes       = trim($_POST['notes'] ?? '');
    $redirect_to = trim($_POST['redirect_to'] ?? "wholesale_khata.php");

    if ($supplier_id <= 0 || empty($name)) {
        sendResponse(false, 'Invalid supplier data provided.', $redirect_to);
    }

    try {
        $stmt = $pdo->prepare("UPDATE supplier_accounts SET name = :name, phone = :phone, address = :address, notes = :notes WHERE id = :id");
        $stmt->execute([
            ':name'    => $name,
            ':phone'   => $phone ?: null,
            ':address' => $address ?: null,
            ':notes'   => $notes ?: null,
            ':id'      => $supplier_id
        ]);

        sendResponse(true, "Supplier details updated successfully.", $redirect_to);
    } catch (PDOException $e) {
        sendResponse(false, 'Database error while updating supplier: ' . $e->getMessage(), $redirect_to);
    }
}

// -------------------------------------------------------------
// 3. DELETE SUPPLIER (WITH DELETE PROTECTION)
// -------------------------------------------------------------
elseif ($action === 'delete_supplier') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);

    if ($supplier_id <= 0) {
        sendResponse(false, 'Invalid supplier ID.', 'wholesale_khata.php');
    }

    try {
        // Verify supplier exists
        $stmt_check = $pdo->prepare("SELECT id, name FROM supplier_accounts WHERE id = :id");
        $stmt_check->execute([':id' => $supplier_id]);
        $supplier = $stmt_check->fetch();

        if (!$supplier) {
            sendResponse(false, 'Supplier record not found.', 'wholesale_khata.php');
        }

        // Delete Protection checks
        $stats = getSupplierKhataStats($pdo, $supplier_id);
        $purchase_count = $stats['purchase_count'];
        $return_count   = $stats['return_count'] ?? 0;
        $payment_count  = $stats['payment_count'];
        $current_due    = $stats['current_due'];

        if ($purchase_count > 0 || $return_count > 0 || $payment_count > 0 || $current_due > 0.0001) {
            $due_formatted = number_format($current_due, 2);
            $msg = "Cannot delete supplier '{$supplier['name']}'! This supplier has {$purchase_count} purchase record(s), {$return_count} return record(s), {$payment_count} payment record(s), and an outstanding balance of Rs. {$due_formatted}. To safeguard financial ledger records and product inventory audit trails, deletion of suppliers with financial history is prohibited.";
            sendResponse(false, $msg, 'wholesale_khata.php');
        }

        // Safe deletion only if zero financial history
        $stmt_del = $pdo->prepare("DELETE FROM supplier_accounts WHERE id = :id");
        $stmt_del->execute([':id' => $supplier_id]);

        sendResponse(true, "Supplier '{$supplier['name']}' deleted successfully.", 'wholesale_khata.php');
    } catch (PDOException $e) {
        sendResponse(false, 'Database error: ' . $e->getMessage(), 'wholesale_khata.php');
    }
}

// -------------------------------------------------------------
// 4. ADD CREDIT PURCHASE (MULTI-PRODUCT + INVENTORY STOCK-IN)
// -------------------------------------------------------------
elseif ($action === 'add_purchase') {
    $supplier_id   = (int)($_POST['supplier_id'] ?? 0);
    $purchase_date = trim($_POST['purchase_date'] ?? date('Y-m-d'));
    $invoice_no    = trim($_POST['invoice_no'] ?? '');
    $notes         = trim($_POST['notes'] ?? '');
    $redirect_to   = trim($_POST['redirect_to'] ?? "supplier_khata.php?id={$supplier_id}");

    if ($supplier_id <= 0) {
        sendResponse(false, 'Invalid supplier selected.', 'wholesale_khata.php');
    }

    if (empty($purchase_date)) {
        $purchase_date = date('Y-m-d');
    }

    // Verify supplier exists
    $stmt_supp = $pdo->prepare("SELECT id, name FROM supplier_accounts WHERE id = :id");
    $stmt_supp->execute([':id' => $supplier_id]);
    $supplier = $stmt_supp->fetch();
    if (!$supplier) {
        sendResponse(false, 'Supplier record not found.', 'wholesale_khata.php');
    }

    // Process submitted product items
    $product_ids    = $_POST['product_id'] ?? [];
    $product_names  = $_POST['product_name'] ?? [];
    $quantities     = $_POST['quantity'] ?? [];
    $buying_prices  = $_POST['buying_price'] ?? [];

    if (!is_array($product_names) || count($product_names) === 0) {
        sendResponse(false, 'Please add at least one product to the purchase order.', $redirect_to);
    }

    $valid_items = [];
    $server_total_amount = 0.00;

    for ($i = 0; $i < count($product_names); $i++) {
        $p_name  = trim($product_names[$i] ?? '');
        $p_id    = isset($product_ids[$i]) && is_numeric($product_ids[$i]) ? (int)$product_ids[$i] : null;
        $qty     = isset($quantities[$i]) ? (int)$quantities[$i] : 0;
        $price   = isset($buying_prices[$i]) ? (float)$buying_prices[$i] : 0.00;

        if (empty($p_name) && empty($p_id)) {
            continue; // Skip completely empty rows
        }

        if ($qty <= 0) {
            sendResponse(false, "Invalid quantity for item '{$p_name}'. Quantity must be at least 1.", $redirect_to);
        }

        if ($price < 0) {
            sendResponse(false, "Invalid buying price for item '{$p_name}'. Price cannot be negative.", $redirect_to);
        }

        // If product ID was provided, confirm the product name and current stock
        if ($p_id > 0) {
            $stmt_p = $pdo->prepare("SELECT id, name FROM products WHERE id = :pid");
            $stmt_p->execute([':pid' => $p_id]);
            $existing_prod = $stmt_p->fetch();
            if ($existing_prod) {
                if (empty($p_name)) {
                    $p_name = $existing_prod['name'];
                }
            } else {
                $p_id = null; // Detach if ID not found
            }
        }

        $row_total = round($qty * $price, 2);
        $server_total_amount += $row_total;

        $valid_items[] = [
            'product_id'   => $p_id,
            'product_name' => $p_name,
            'quantity'     => $qty,
            'buying_price' => $price,
            'total_price'  => $row_total
        ];
    }

    if (count($valid_items) === 0) {
        sendResponse(false, 'No valid product items entered in the purchase.', $redirect_to);
    }

    // Auto-generate invoice number if left blank
    if (empty($invoice_no)) {
        $invoice_no = 'BILL-' . date('ymd') . '-' . strtoupper(substr(uniqid(), -4));
    }

    try {
        $pdo->beginTransaction();

        // 1. Insert into supplier_purchases
        $stmt_purch = $pdo->prepare("INSERT INTO supplier_purchases 
            (supplier_id, invoice_no, purchase_date, total_amount, notes) 
            VALUES (:sid, :inv, :pdate, :tot, :notes)");
        $stmt_purch->execute([
            ':sid'   => $supplier_id,
            ':inv'   => $invoice_no,
            ':pdate' => $purchase_date,
            ':tot'   => $server_total_amount,
            ':notes' => $notes ?: null
        ]);
        $purchase_id = (int)$pdo->lastInsertId();

        // 2. Insert items and update product inventory quantity
        $stmt_item = $pdo->prepare("INSERT INTO supplier_purchase_items 
            (purchase_id, supplier_id, product_id, product_name, quantity, buying_price, total_price) 
            VALUES (:purch_id, :sid, :pid, :pname, :qty, :bprice, :tprice)");

        $stmt_stock = $pdo->prepare("UPDATE products SET quantity = quantity + :qty, buying_price = :bprice WHERE id = :pid");

        foreach ($valid_items as $item) {
            $stmt_item->execute([
                ':purch_id' => $purchase_id,
                ':sid'      => $supplier_id,
                ':pid'      => $item['product_id'],
                ':pname'    => $item['product_name'],
                ':qty'      => $item['quantity'],
                ':bprice'   => $item['buying_price'],
                ':tprice'   => $item['total_price']
            ]);

            // Update product stock inventory if product exists in products table
            if (!empty($item['product_id']) && $item['product_id'] > 0) {
                $stmt_stock->execute([
                    ':qty'    => $item['quantity'],
                    ':bprice' => $item['buying_price'],
                    ':pid'    => $item['product_id']
                ]);
            }
        }

        $pdo->commit();

        $fmt_total = number_format($server_total_amount, 2);
        sendResponse(true, "Credit purchase of Rs. {$fmt_total} (Invoice: {$invoice_no}) recorded and product inventory updated successfully!", $redirect_to);

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        sendResponse(false, 'Transaction error while saving credit purchase: ' . $e->getMessage(), $redirect_to);
    }
}

// -------------------------------------------------------------
// 5. ADD PAYMENT TO WHOLESALE SUPPLIER
// -------------------------------------------------------------
elseif ($action === 'add_payment') {
    $supplier_id    = (int)($_POST['supplier_id'] ?? 0);
    $amount         = (float)($_POST['amount'] ?? 0.00);
    $payment_date   = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $payment_time   = trim($_POST['payment_time'] ?? date('H:i:s'));
    $payment_method = trim($_POST['payment_method'] ?? 'Cash');
    $reference_note = trim($_POST['reference_note'] ?? '');
    $redirect_to    = trim($_POST['redirect_to'] ?? "supplier_khata.php?id={$supplier_id}");

    if ($supplier_id <= 0) {
        sendResponse(false, 'Invalid supplier selected.', 'wholesale_khata.php');
    }

    if ($amount <= 0.0001) {
        sendResponse(false, 'Payment amount must be greater than Rs. 0.00.', $redirect_to);
    }

    if (empty($payment_date)) {
        $payment_date = date('Y-m-d');
    }
    if (empty($payment_time)) {
        $payment_time = date('H:i:s');
    }

    // Verify supplier exists
    $stmt_supp = $pdo->prepare("SELECT id, name FROM supplier_accounts WHERE id = :id");
    $stmt_supp->execute([':id' => $supplier_id]);
    $supplier = $stmt_supp->fetch();
    if (!$supplier) {
        sendResponse(false, 'Supplier record not found.', 'wholesale_khata.php');
    }

    // Server-side check: Recalculate Current Due from database before adding payment
    $stats = getSupplierKhataStats($pdo, $supplier_id);
    $current_due = (float)$stats['current_due'];
    if ($current_due <= 0.0001) {
        sendResponse(false, "Cannot add payment: This supplier has no outstanding balance (Current Due is Rs. 0.00).", $redirect_to);
    }

    try {
        $stmt_pm = $pdo->prepare("INSERT INTO supplier_payments 
            (supplier_id, amount, payment_date, payment_time, payment_method, reference_note) 
            VALUES (:sid, :amt, :pdate, :ptime, :pmethod, :pnote)");
        $stmt_pm->execute([
            ':sid'     => $supplier_id,
            ':amt'     => $amount,
            ':pdate'   => $payment_date,
            ':ptime'   => $payment_time,
            ':pmethod' => $payment_method ?: 'Cash',
            ':pnote'   => $reference_note ?: null
        ]);

        $fmt_amount = number_format($amount, 2);
        sendResponse(true, "Payment of Rs. {$fmt_amount} to '{$supplier['name']}' recorded successfully.", $redirect_to);
    } catch (PDOException $e) {
        sendResponse(false, 'Database error while recording payment: ' . $e->getMessage(), $redirect_to);
    }
}

// -------------------------------------------------------------
// 6. GET PURCHASE DETAILS (FOR MODAL AJAX)
// -------------------------------------------------------------
elseif ($action === 'get_purchase_details') {
    $purchase_id = (int)($_POST['purchase_id'] ?? 0);

    if ($purchase_id <= 0) {
        sendResponse(false, 'Invalid purchase ID.');
    }

    try {
        $stmt_p = $pdo->prepare("SELECT p.*, s.name AS supplier_name, s.phone AS supplier_phone 
            FROM supplier_purchases p 
            JOIN supplier_accounts s ON p.supplier_id = s.id 
            WHERE p.id = :id");
        $stmt_p->execute([':id' => $purchase_id]);
        $purchase = $stmt_p->fetch();

        if (!$purchase) {
            sendResponse(false, 'Purchase invoice not found.');
        }

        $stmt_items = $pdo->prepare("SELECT * FROM supplier_purchase_items WHERE purchase_id = :pid ORDER BY id ASC");
        $stmt_items->execute([':pid' => $purchase_id]);
        $items = $stmt_items->fetchAll();

        sendResponse(true, 'Purchase details fetched successfully.', '', [
            'purchase' => $purchase,
            'items'    => $items
        ]);
    } catch (PDOException $e) {
        sendResponse(false, 'Database error: ' . $e->getMessage());
    }
}

// -------------------------------------------------------------
// 7. DELETE KHATA DATA (TRANSACTION DATA ONLY FOR CURRENT SUPPLIER)
// -------------------------------------------------------------
elseif ($action === 'delete_khata_data') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $redirect_to = trim($_POST['redirect_to'] ?? "supplier_khata.php?id={$supplier_id}");

    if ($supplier_id <= 0) {
        sendResponse(false, 'Invalid supplier selected.', 'wholesale_khata.php');
    }

    // Verify supplier exists
    $stmt_supp = $pdo->prepare("SELECT id, name FROM supplier_accounts WHERE id = :id");
    $stmt_supp->execute([':id' => $supplier_id]);
    $supplier = $stmt_supp->fetch();
    if (!$supplier) {
        sendResponse(false, 'Supplier record not found.', 'wholesale_khata.php');
    }

    // Server-side check: Recalculate Current Due from database before deleting Khata
    $stats = getSupplierKhataStats($pdo, $supplier_id);
    $current_due = (float)$stats['current_due'];
    if ($current_due > 0.0001) {
        $due_formatted = number_format($current_due, 2);
        sendResponse(false, "Cannot Delete Khata Data: This supplier still has an outstanding due amount of Rs. {$due_formatted}. Please clear the full balance before deleting the Khata records.", $redirect_to);
    }

    try {
        $pdo->beginTransaction();

        // 1. Delete supplier return records for this supplier
        $stmt_del_ret_items = $pdo->prepare("DELETE FROM supplier_return_items WHERE supplier_id = :sid");
        $stmt_del_ret_items->execute([':sid' => $supplier_id]);

        $stmt_del_returns = $pdo->prepare("DELETE FROM supplier_returns WHERE supplier_id = :sid");
        $stmt_del_returns->execute([':sid' => $supplier_id]);

        // 2. Delete supplier purchase item records for this supplier
        $stmt_del_items = $pdo->prepare("DELETE FROM supplier_purchase_items WHERE supplier_id = :sid OR purchase_id IN (SELECT id FROM (SELECT id FROM supplier_purchases WHERE supplier_id = :sid2) AS tmp_purch)");
        $stmt_del_items->execute([':sid' => $supplier_id, ':sid2' => $supplier_id]);

        // 3. Delete supplier purchase records for this supplier
        $stmt_del_purch = $pdo->prepare("DELETE FROM supplier_purchases WHERE supplier_id = :sid");
        $stmt_del_purch->execute([':sid' => $supplier_id]);

        // 4. Delete supplier payment records for this supplier
        $stmt_del_pay = $pdo->prepare("DELETE FROM supplier_payments WHERE supplier_id = :sid");
        $stmt_del_pay->execute([':sid' => $supplier_id]);

        $pdo->commit();

        sendResponse(true, "All Khata transaction data for '{$supplier['name']}' has been permanently deleted.", $redirect_to);

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        sendResponse(false, 'Transaction error while deleting Khata data: ' . $e->getMessage(), $redirect_to);
    }
}

else {
    sendResponse(false, 'Unrecognized action request.', 'wholesale_khata.php');
}

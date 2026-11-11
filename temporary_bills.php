<?php
/**
 * Temporary Customer Bill Management
 * Abbas Wholesale / Irshad Super Store
 * 
 * Features:
 * - Temporary quotation / estimate bill creation without stock deduction or sales recording.
 * - Form with Customer Name, Product Name, Product Price, Quantity, Total Amount (= Price * Qty).
 * - Real-time client-side calculation and searchable autocomplete for Customer and Product.
 * - Saved Temporary Bills list under Customer Name showing ONLY Customer Name and a single "View Bill" button.
 * - View Bill displays a professional bill/print-style modal showing ALL products in that temporary bill,
 *   prices, quantities, individual totals, Grand Total, plus Cancel, Print, and S. Product buttons.
 * - S. Product confirms customer purchase: deducts inventory, records sale in sales table, removes from active bills, auto-prints bill, prevents duplicates.
 * - 10-day automatic expiration: bills older than 10 days expire automatically with zero impact on stock or sales.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

$error_msg   = "";
$success_msg = "";
$autoprint_customer = "";

// 1. Automatic 10-day expiration cleanup
try {
    $pdo->exec("UPDATE temporary_bills 
                SET status = 'expired' 
                WHERE status = 'pending' 
                  AND (expires_at < NOW() OR created_at < DATE_SUB(NOW(), INTERVAL 10 DAY))");
} catch (PDOException $e) {
    // Ignore silent expiry error
}

// -------------------------------------------------------------
// 2. HANDLE ACTIONS: CREATE, CANCEL, EDIT, S. PRODUCT
// -------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // ---------------------------------------------------------
    // ACTION A: CREATE NEW TEMPORARY BILL (MULTIPLE PRODUCTS)
    // ---------------------------------------------------------
    if ($action === 'create_temp_bill') {
        $customer_name  = trim($_POST['customer_name'] ?? '');
        $customer_phone = trim($_POST['customer_phone'] ?? '');
        $notes          = trim($_POST['notes'] ?? '');
        $items_json     = trim($_POST['items_json'] ?? '');
        $items          = !empty($items_json) ? json_decode($items_json, true) : [];

        if (empty($customer_name)) {
            $error_msg = "Please enter or select a Customer Name.";
        } elseif (empty($items) || !is_array($items)) {
            // Check legacy single product fallback
            $legacy_pid = (int)($_POST['product_id'] ?? 0);
            $legacy_price = (float)($_POST['product_price'] ?? 0);
            $legacy_qty = (int)($_POST['quantity'] ?? 0);
            if ($legacy_pid > 0 && $legacy_qty > 0) {
                $items = [[
                    'id'    => $legacy_pid,
                    'price' => $legacy_price,
                    'qty'   => $legacy_qty,
                    'notes' => $notes
                ]];
            } else {
                $error_msg = "Please add at least one product to the Current Sale Items list.";
            }
        }

        if (empty($error_msg) && !empty($items)) {
            try {
                $pdo->beginTransaction();

                $stmt_chk_p = $pdo->prepare("SELECT id, name, sale_price FROM products WHERE id = :id");
                $stmt_ins = $pdo->prepare("INSERT INTO temporary_bills (
                    bill_number, customer_name, customer_phone, product_id, product_name,
                    product_price, quantity, total_amount, notes, status, created_at, expires_at
                ) VALUES (
                    :bno, :cname, :cphone, :pid, :pname,
                    :pprice, :qty, :total, :notes, 'pending', NOW(), DATE_ADD(NOW(), INTERVAL 10 DAY)
                )");

                $added_count = 0;
                $total_amount_sum = 0.00;
                $total_units_sum  = 0;

                foreach ($items as $idx => $it) {
                    $pid = (int)($it['id'] ?? $it['product_id'] ?? 0);
                    $qty = (int)($it['qty'] ?? $it['quantity'] ?? 0);
                    $pprice = (float)($it['price'] ?? $it['product_price'] ?? 0);
                    $it_notes = trim($it['notes'] ?? $notes);

                    if ($pid <= 0 || $qty <= 0) continue;

                    $stmt_chk_p->execute([':id' => $pid]);
                    $prod = $stmt_chk_p->fetch();
                    if (!$prod) continue;

                    $product_name = $prod['name'];
                    $line_total   = round($pprice * $qty, 2);
                    $bill_number  = 'TBILL-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5)) . '-' . ($idx + 1);

                    $stmt_ins->execute([
                        ':bno'    => $bill_number,
                        ':cname'  => $customer_name,
                        ':cphone' => !empty($customer_phone) ? $customer_phone : null,
                        ':pid'    => $pid,
                        ':pname'  => $product_name,
                        ':pprice' => $pprice,
                        ':qty'    => $qty,
                        ':total'  => $line_total,
                        ':notes'  => !empty($it_notes) ? $it_notes : null
                    ]);

                    $added_count++;
                    $total_units_sum  += $qty;
                    $total_amount_sum += $line_total;
                }

                if ($added_count === 0) {
                    throw new Exception("No valid products were added.");
                }

                $pdo->commit();
                $success_msg = "Temporary Bill created for <strong>" . htmlspecialchars($customer_name) . "</strong> with <strong>$added_count product" . ($added_count > 1 ? 's' : '') . "</strong> ($total_units_sum units, Rs " . number_format($total_amount_sum, 2) . ")! (Inventory stock was NOT reduced and no sale was recorded).";

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = "Failed to create temporary bill: " . $e->getMessage();
            }
        }
    }

    // ---------------------------------------------------------
    // ACTION A2: UPDATE EXISTING CUSTOMER TEMPORARY BILL
    // ---------------------------------------------------------
    elseif ($action === 'update_temp_bill') {
        $customer_name          = trim($_POST['customer_name'] ?? '');
        $original_customer_name = trim($_POST['original_customer_name'] ?? $customer_name);
        $customer_phone         = trim($_POST['customer_phone'] ?? '');
        $notes                  = trim($_POST['notes'] ?? '');
        $items_json             = trim($_POST['items_json'] ?? '');
        $items                  = !empty($items_json) ? json_decode($items_json, true) : [];

        if (empty($customer_name)) {
            $error_msg = "Please enter or select a Customer Name.";
        } elseif (empty($items) || !is_array($items)) {
            $error_msg = "Please add at least one product to the Current Sale Items list.";
        } else {
            try {
                $pdo->beginTransaction();

                // 1. Delete previous pending items for this customer
                $stmt_del = $pdo->prepare("DELETE FROM temporary_bills WHERE customer_name = :orig_cname AND status = 'pending'");
                $stmt_del->execute([':orig_cname' => $original_customer_name]);

                // 2. Insert updated items
                $stmt_chk_p = $pdo->prepare("SELECT id, name, sale_price FROM products WHERE id = :id");
                $stmt_ins = $pdo->prepare("INSERT INTO temporary_bills (
                    bill_number, customer_name, customer_phone, product_id, product_name,
                    product_price, quantity, total_amount, notes, status, created_at, expires_at
                ) VALUES (
                    :bno, :cname, :cphone, :pid, :pname,
                    :pprice, :qty, :total, :notes, 'pending', NOW(), DATE_ADD(NOW(), INTERVAL 10 DAY)
                )");

                $updated_count = 0;
                $total_units_sum = 0;
                $total_amount_sum = 0.00;

                foreach ($items as $idx => $it) {
                    $pid = (int)($it['id'] ?? $it['product_id'] ?? 0);
                    $qty = (int)($it['qty'] ?? $it['quantity'] ?? 0);
                    $pprice = (float)($it['price'] ?? $it['product_price'] ?? 0);
                    $it_notes = trim($it['notes'] ?? $notes);

                    if ($pid <= 0 || $qty <= 0) continue;

                    $stmt_chk_p->execute([':id' => $pid]);
                    $prod = $stmt_chk_p->fetch();
                    if (!$prod) continue;

                    $product_name = $prod['name'];
                    $line_total   = round($pprice * $qty, 2);
                    $bill_number  = 'TBILL-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5)) . '-' . ($idx + 1);

                    $stmt_ins->execute([
                        ':bno'    => $bill_number,
                        ':cname'  => $customer_name,
                        ':cphone' => !empty($customer_phone) ? $customer_phone : null,
                        ':pid'    => $pid,
                        ':pname'  => $product_name,
                        ':pprice' => $pprice,
                        ':qty'    => $qty,
                        ':total'  => $line_total,
                        ':notes'  => !empty($it_notes) ? $it_notes : null
                    ]);

                    $updated_count++;
                    $total_units_sum  += $qty;
                    $total_amount_sum += $line_total;
                }

                if ($updated_count === 0) {
                    throw new Exception("No valid products were submitted in the updated bill.");
                }

                $pdo->commit();
                $success_msg = "Temporary Bill for <strong>" . htmlspecialchars($customer_name) . "</strong> updated successfully with <strong>$updated_count product" . ($updated_count > 1 ? 's' : '') . "</strong> ($total_units_sum units, Rs " . number_format($total_amount_sum, 2) . ")! (Zero impact on stock or sales).";

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = "Failed to update temporary bill: " . $e->getMessage();
            }
        }
    }

    // ---------------------------------------------------------
    // ACTION B: CANCEL ENTIRE CUSTOMER TEMPORARY BILL
    // ---------------------------------------------------------
    elseif ($action === 'cancel_customer_temp_bill') {
        $customer_name = trim($_POST['customer_name'] ?? '');

        if (empty($customer_name)) {
            $error_msg = "Invalid customer name.";
        } else {
            try {
                $stmt_cancel = $pdo->prepare("UPDATE temporary_bills SET status = 'cancelled' WHERE customer_name = :cname AND status = 'pending'");
                $stmt_cancel->execute([':cname' => $customer_name]);
                $affected = $stmt_cancel->rowCount();

                if ($affected > 0) {
                    $success_msg = "Temporary Bill for <strong>" . htmlspecialchars($customer_name) . "</strong> ($affected item" . ($affected > 1 ? 's' : '') . ") has been cancelled. Zero impact on stock or sales.";
                } else {
                    $error_msg = "No pending temporary bill found for '$customer_name'.";
                }
            } catch (Exception $e) {
                $error_msg = "Cancel Error: " . $e->getMessage();
            }
        }
    }

    // ---------------------------------------------------------
    // ACTION C: S. PRODUCT FOR ENTIRE CUSTOMER TEMPORARY BILL
    // ---------------------------------------------------------
    elseif ($action === 'sell_customer_temp_bill') {
        $customer_name          = trim($_POST['customer_name'] ?? '');
        $original_customer_name = trim($_POST['original_customer_name'] ?? $customer_name);
        $customer_phone         = trim($_POST['customer_phone'] ?? '');
        $customer_address       = trim($_POST['customer_address'] ?? '');
        $payment_type           = strtolower(trim($_POST['payment_type'] ?? 'cash'));
        if (!in_array($payment_type, ['cash', 'credit'])) {
            $payment_type = 'cash';
        }
        $discount               = max(0.00, (float)($_POST['discount'] ?? 0));
        $paid_amount            = isset($_POST['paid_amount']) && $_POST['paid_amount'] !== '' ? max(0.00, (float)$_POST['paid_amount']) : null;

        // Clean customer strings
        $customer_name    = ($customer_name === '' || $customer_name === false) ? null : $customer_name;
        $customer_phone   = ($customer_phone === '' || $customer_phone === false) ? null : $customer_phone;
        $customer_address = ($customer_address === '' || $customer_address === false) ? null : $customer_address;

        if ($payment_type === 'credit' && empty($customer_name)) {
            $error_msg = "Customer Name is required for Credit / Qarz (Khata) sales.";
        } else {
            try {
                // Begin atomic transaction to prevent race conditions & duplicate sales
                $pdo->beginTransaction();

                // 1. Lock all pending items for this customer
                $stmt_items = $pdo->prepare("SELECT * FROM temporary_bills WHERE customer_name = :cname AND status = 'pending' FOR UPDATE");
                $stmt_items->execute([':cname' => $original_customer_name]);
                $items_to_sell = $stmt_items->fetchAll();

                if (empty($items_to_sell)) {
                    throw new Exception("No active temporary bill found for '$original_customer_name'. It may have already been converted or cancelled.");
                }

                // 2. Validate expiration for each item
                foreach ($items_to_sell as $it) {
                    $created_ts = strtotime($it['created_at']);
                    if (time() - $created_ts > 10 * 86400) {
                        $pdo->exec("UPDATE temporary_bills SET status = 'expired' WHERE id = " . (int)$it['id']);
                        throw new Exception("This temporary bill contains expired items (validity is 10 days). It can no longer be converted to a sale.");
                    }
                }

                // 3. Lock and validate inventory stock for ALL products
                $stmt_chk_prod = $pdo->prepare("SELECT id, name, buying_price, sale_price, quantity FROM products WHERE id = :pid FOR UPDATE");
                $products_map = [];

                foreach ($items_to_sell as $it) {
                    $pid = (int)$it['product_id'];
                    $req_qty = (int)$it['quantity'];

                    $stmt_chk_prod->execute([':pid' => $pid]);
                    $p = $stmt_chk_prod->fetch();

                    if (!$p) {
                        throw new Exception("Product #$pid ('{$it['product_name']}') was not found in catalog.");
                    }

                    $avail_stock = (int)$p['quantity'];
                    if ($avail_stock < $req_qty) {
                        throw new Exception("Insufficient stock for '{$p['name']}'! Available: {$avail_stock} units, Required: {$req_qty} units. Please restock first.");
                    }

                    $products_map[$pid] = $p;
                }

                // 4. Customer record in customers table (matching process_sale.php logic)
                $customer_id = null;
                if ($payment_type === 'credit' || !empty($customer_name)) {
                    if (!empty($customer_phone)) {
                        $stmt_cid = $pdo->prepare("SELECT id FROM customers WHERE phone = :ph LIMIT 1");
                        $stmt_cid->execute([':ph' => $customer_phone]);
                        $customer_id = $stmt_cid->fetchColumn() ?: null;
                    }
                    if (!$customer_id && !empty($customer_name) && strtolower($customer_name) !== 'walk-in customer') {
                        $stmt_cid = $pdo->prepare("SELECT id FROM customers WHERE name = :nm LIMIT 1");
                        $stmt_cid->execute([':nm' => $customer_name]);
                        $customer_id = $stmt_cid->fetchColumn() ?: null;
                    }
                    if (!$customer_id && !empty($customer_name) && strtolower($customer_name) !== 'walk-in customer') {
                        $stmt_new_c = $pdo->prepare("INSERT INTO customers (name, phone, address) VALUES (:nm, :ph, :addr)");
                        $stmt_new_c->execute([
                            ':nm'   => $customer_name,
                            ':ph'   => !empty($customer_phone) ? $customer_phone : null,
                            ':addr' => !empty($customer_address) ? $customer_address : null
                        ]);
                        $customer_id = (int)$pdo->lastInsertId();
                    } elseif ($customer_id && (!empty($customer_phone) || !empty($customer_address))) {
                        $stmt_upd_cust = $pdo->prepare("UPDATE customers SET 
                            phone = COALESCE(NULLIF(:phone, ''), phone), 
                            address = COALESCE(NULLIF(:address, ''), address) 
                            WHERE id = :id");
                        $stmt_upd_cust->execute([
                            ':phone'   => !empty($customer_phone) ? $customer_phone : null,
                            ':address' => !empty($customer_address) ? $customer_address : null,
                            ':id'      => $customer_id
                        ]);
                    }
                }

                // 5. Calculate Sub Total and validate Discount
                $sub_total = 0.00;
                foreach ($items_to_sell as $it) {
                    $sub_total += (float)$it['total_amount'];
                }
                if ($discount > $sub_total) {
                    $discount = $sub_total;
                }
                $grand_total = max(0.00, $sub_total - $discount);

                // 6. Generate invoice number and transaction timestamp
                $invoice_no = 'INV-' . date('Ymd-His') . '-' . strtoupper(substr(uniqid(), -4));
                $sale_date  = date('Y-m-d H:i:s');
                $tx_date    = date('Y-m-d', strtotime($sale_date));
                $tx_time    = date('H:i:s', strtotime($sale_date));

                $stmt_ins_sale = $pdo->prepare("INSERT INTO sales (
                    invoice_number, customer_id, product_id, product_name, quantity,
                    buying_price, sale_price, total, discount, profit,
                    customer_name, customer_phone, customer_address, payment_type, sale_date
                ) VALUES (
                    :inv, :cid, :pid, :pname, :qty,
                    :bprice, :sprice, :total, :discount, :profit,
                    :cname, :cphone, :caddr, :ptype, :sdate
                )");

                $stmt_dec_stock = $pdo->prepare("UPDATE products SET quantity = quantity - :qty WHERE id = :pid");
                $stmt_mark_conv = $pdo->prepare("UPDATE temporary_bills SET status = 'converted', sale_id = :sid WHERE id = :id");

                $stmt_insert_credit = $pdo->prepare("INSERT INTO credit_transactions (
                    customer_id, sale_id, product_id, product_name, quantity, returned_quantity, sale_price, total_amount, transaction_type, transaction_date, transaction_time
                ) VALUES (
                    :customer_id, :sale_id, :product_id, :product_name, :quantity, 0, :sale_price, :total_amount, 'credit', :tx_date, :tx_time
                )");

                $stmt_insert_payment = $pdo->prepare("INSERT INTO credit_payments (
                    customer_id, amount, payment_date, payment_time, note
                ) VALUES (
                    :customer_id, :amount, :payment_date, :payment_time, :note
                )");

                $total_bill_amount = 0.00;
                $total_bill_qty = 0;

                foreach ($items_to_sell as $it) {
                    $pid          = (int)$it['product_id'];
                    $qty          = (int)$it['quantity'];
                    $sprice       = (float)$it['product_price'];
                    $line_gross   = round($sprice * $qty, 2);
                    $bprice       = (float)$products_map[$pid]['buying_price'];

                    // Proportionate discount per line item
                    $item_ratio    = $sub_total > 0 ? ($line_gross / $sub_total) : 0;
                    $item_discount = round($discount * $item_ratio, 2);
                    $item_net_tot  = max(0.00, $line_gross - $item_discount);
                    $profit        = round($item_net_tot - ($bprice * $qty), 2);

                    $stmt_ins_sale->execute([
                        ':inv'      => $invoice_no,
                        ':cid'      => $customer_id,
                        ':pid'      => $pid,
                        ':pname'    => $it['product_name'],
                        ':qty'      => $qty,
                        ':bprice'   => $bprice,
                        ':sprice'   => $sprice,
                        ':total'    => $item_net_tot,
                        ':discount' => $item_discount,
                        ':profit'   => $profit,
                        ':cname'    => $customer_name ?: $original_customer_name,
                        ':cphone'   => $customer_phone,
                        ':caddr'    => $customer_address,
                        ':ptype'    => $payment_type,
                        ':sdate'    => $sale_date
                    ]);
                    $sale_id = (int)$pdo->lastInsertId();

                    // If Credit sale, record credit transaction in Customer Khata
                    if ($payment_type === 'credit' && $customer_id) {
                        $stmt_insert_credit->execute([
                            ':customer_id'  => $customer_id,
                            ':sale_id'      => $sale_id,
                            ':product_id'   => $pid,
                            ':product_name' => $it['product_name'],
                            ':quantity'     => $qty,
                            ':sale_price'   => $sprice,
                            ':total_amount' => $item_net_tot,
                            ':tx_date'      => $tx_date,
                            ':tx_time'      => $tx_time
                        ]);
                    }

                    // Deduct stock
                    $stmt_dec_stock->execute([':qty' => $qty, ':pid' => $pid]);

                    // Remove from active temporary bills (mark converted with sale_id)
                    $stmt_mark_conv->execute([':sid' => $sale_id, ':id' => $it['id']]);

                    $total_bill_amount += $item_net_tot;
                    $total_bill_qty += $qty;
                }

                // If customer name was updated, synchronize converted temporary bills
                if (!empty($customer_name) && $customer_name !== $original_customer_name) {
                    $stmt_sync_tb = $pdo->prepare("UPDATE temporary_bills SET customer_name = :new_cname WHERE customer_name = :orig_cname AND status = 'converted'");
                    $stmt_sync_tb->execute([':new_cname' => $customer_name, ':orig_cname' => $original_customer_name]);
                }

                // If Credit sale with immediate partial cash received, record payment in credit_payments
                $effective_paid = ($payment_type === 'cash') ? ($paid_amount ?? $grand_total) : ($paid_amount ?? 0.00);
                $effective_due  = max(0.00, $grand_total - $effective_paid);

                if ($payment_type === 'credit' && $customer_id && $effective_paid > 0) {
                    $stmt_insert_payment->execute([
                        ':customer_id'   => $customer_id,
                        ':amount'        => min($effective_paid, $grand_total),
                        ':payment_date'  => $tx_date,
                        ':payment_time'  => $tx_time,
                        ':note'          => 'Paid at time of sale (' . $invoice_no . ')'
                    ]);
                }

                $pdo->commit();

                $final_cust_name = $customer_name ?: $original_customer_name;
                $autoprint_customer = $final_cust_name;
                $pay_desc = ($payment_type === 'credit') ? "Credit / Qarz (Khata)" : "Cash Sale";

                $due_text = "";
                if ($payment_type === 'credit') {
                    $due_text = " (Paid: Rs " . number_format($effective_paid, 2) . ", Due / Khata: Rs " . number_format($effective_due, 2) . " recorded in Customer Khata ledger)";
                }

                $success_msg = "Purchase Confirmed! All <strong>" . count($items_to_sell) . " products</strong> ($total_bill_qty units, Rs " . number_format($grand_total, 2) . ") for <strong>" . htmlspecialchars($final_cust_name) . "</strong> have been converted to Sale Invoice <strong>$invoice_no</strong> via <strong>$pay_desc</strong>. Stock has been deducted from inventory$due_text.";

            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error_msg = "S. Product Error: " . $e->getMessage();
            }
        }
    }

    // ---------------------------------------------------------
    // ACTION D: LEGACY/INDIVIDUAL ACTIONS (BACKWARD COMPATIBILITY)
    // ---------------------------------------------------------
    elseif ($action === 'cancel_temp_bill') {
        $bill_id = (int)($_POST['bill_id'] ?? 0);
        if ($bill_id > 0) {
            $pdo->exec("UPDATE temporary_bills SET status = 'cancelled' WHERE id = " . $bill_id);
            $success_msg = "Temporary bill item has been cancelled.";
        }
    }
}

// -------------------------------------------------------------
// 3. FETCH DATA & GROUP PENDING BILLS BY CUSTOMER NAME
// -------------------------------------------------------------
try {
    // Products catalog for dropdown & autocomplete
    $stmt_prods = $pdo->query("SELECT id, name, barcode, sale_price, quantity FROM products ORDER BY name ASC");
    $products = $stmt_prods->fetchAll();

    // Existing customers for autocomplete
    $stmt_custs = $pdo->query("SELECT id, name, phone, address FROM customers ORDER BY name ASC");
    $customers = $stmt_custs->fetchAll();

    // Active pending temporary bills
    $stmt_bills = $pdo->query("SELECT 
        tb.*,
        p.quantity AS current_stock,
        p.barcode AS product_barcode,
        DATEDIFF(tb.expires_at, NOW()) AS days_left
        FROM temporary_bills tb
        LEFT JOIN products p ON tb.product_id = p.id
        WHERE tb.status = 'pending'
        ORDER BY tb.id ASC");
    $raw_bills = $stmt_bills->fetchAll();

    // Group pending bills by Customer Name
    $customer_bills = [];
    foreach ($raw_bills as $b) {
        $cname = trim($b['customer_name']);
        if (!isset($customer_bills[$cname])) {
            $customer_bills[$cname] = [
                'customer_name'  => $cname,
                'customer_phone' => $b['customer_phone'] ?? '',
                'bill_date'      => $b['created_at'],
                'expires_at'     => $b['expires_at'],
                'days_left'      => (int)$b['days_left'],
                'grand_total'    => 0.00,
                'total_qty'      => 0,
                'items'          => []
            ];
        }
        if (strtotime($b['created_at']) > strtotime($customer_bills[$cname]['bill_date'])) {
            $customer_bills[$cname]['bill_date'] = $b['created_at'];
        }
        if (empty($customer_bills[$cname]['customer_phone']) && !empty($b['customer_phone'])) {
            $customer_bills[$cname]['customer_phone'] = $b['customer_phone'];
        }
        if ((int)$b['days_left'] < $customer_bills[$cname]['days_left']) {
            $customer_bills[$cname]['days_left'] = (int)$b['days_left'];
            $customer_bills[$cname]['expires_at'] = $b['expires_at'];
        }
        $customer_bills[$cname]['grand_total'] += (float)$b['total_amount'];
        $customer_bills[$cname]['total_qty']   += (int)$b['quantity'];
        $customer_bills[$cname]['items'][] = [
            'id'              => (int)$b['id'],
            'bill_number'     => $b['bill_number'],
            'product_id'      => (int)$b['product_id'],
            'product_name'    => $b['product_name'],
            'product_barcode' => $b['product_barcode'] ?? '',
            'product_price'   => (float)$b['product_price'],
            'quantity'        => (int)$b['quantity'],
            'total_amount'    => (float)$b['total_amount'],
            'current_stock'   => (int)$b['current_stock'],
            'notes'           => $b['notes'] ?? '',
            'created_at'      => $b['created_at']
        ];
    }

    // Stats
    $stmt_hist_cnt = $pdo->query("SELECT 
        COUNT(CASE WHEN status = 'converted' THEN 1 END) AS total_converted,
        COUNT(CASE WHEN status = 'cancelled' THEN 1 END) AS total_cancelled,
        COUNT(CASE WHEN status = 'expired' THEN 1 END) AS total_expired
        FROM temporary_bills");
    $bill_stats = $stmt_hist_cnt->fetch();

} catch (PDOException $e) {
    $error_msg = "Database Error: " . $e->getMessage();
    $products = [];
    $customers = [];
    $customer_bills = [];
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
        <title>MUSA KHAN/ 3465340082</title>
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .temp-bill-wrapper {
            max-width: 1400px;
            margin: 0 auto;
            padding: 1.5rem 1rem 3rem 1rem;
        }

        /* Notice Banner */
        .policy-banner {
            background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);
            border: 1px solid #bfdbfe;
            border-left: 5px solid #2563eb;
            border-radius: 14px;
            padding: 1.15rem 1.4rem;
            margin-bottom: 1.75rem;
            display: flex;
            align-items: flex-start;
            gap: 14px;
            box-shadow: 0 2px 10px rgba(37, 99, 235, 0.06);
        }

        .policy-icon {
            font-size: 1.5rem;
            color: #1d4ed8;
            flex-shrink: 0;
            line-height: 1;
            margin-top: 2px;
        }

        .policy-text h4 {
            margin: 0 0 4px 0;
            font-size: 1rem;
            font-weight: 700;
            color: #1e40af;
        }

        .policy-text p {
            margin: 0;
            font-size: 0.85rem;
            color: #1e3a8a;
            line-height: 1.45;
        }

        /* Main Stack */
        .temp-bill-grid {
            display: flex;
            flex-direction: column;
            gap: 2rem;
        }

        /* Card Container */
        .content-card {
            background: #ffffff;
            border-radius: 18px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.04);
            overflow: hidden;
        }

        .content-card-header {
            padding: 1.25rem 1.5rem;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f8fafc;
            flex-wrap: wrap;
            gap: 10px;
        }

        .content-card-title {
            margin: 0;
            font-size: 1.15rem;
            font-weight: 800;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .content-card-body {
            padding: 1.5rem;
        }

        /* Step 1 Customer Card */
        .cust-step-card {
            background: #f8fafc;
            border: 1.5px solid #e2e8f0;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            margin-bottom: 1.5rem;
        }

        .cust-req-notice {
            padding: 10px 14px;
            border-radius: 8px;
            font-size: 0.875rem;
            font-weight: 600;
            margin-top: 12px;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s ease;
        }

        .cust-req-notice.locked {
            background: #fffbeb;
            border: 1px solid #fde68a;
            color: #b45309;
        }

        .cust-req-notice.unlocked {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #166534;
        }

        /* Form Styles */
        .form-group-custom {
            margin-bottom: 1.25rem;
            position: relative;
        }

        .form-label-custom {
            display: block;
            font-size: 0.85rem;
            font-weight: 700;
            color: #334155;
            margin-bottom: 6px;
            letter-spacing: 0.01em;
        }

        .form-control-custom {
            width: 100%;
            height: 46px;
            padding: 10px 14px;
            border-radius: 10px;
            border: 1.5px solid #cbd5e1;
            background: #ffffff;
            font-size: 0.95rem;
            color: #FFFFFF;
            transition: all 0.2s ease;
            box-sizing: border-box;
        }

        .form-control-custom:focus {
            outline: none;
            border-color: #0284c7;
            box-shadow: 0 0 0 3px rgba(2, 132, 199, 0.15);
            background: #ffffff;
        }

        /* POS Large Search Bar Styling (like current_sale.php) */
        .pos-search-wrapper {
            background: #ffffff;
            border-radius: 14px;
            padding: 1.25rem 1.5rem;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.04);
            border: 1.5px solid #e2e8f0;
            margin-bottom: 1.5rem;
            position: relative;
        }

        .pos-search-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 0.75rem;
            flex-wrap: wrap;
            gap: 10px;
        }

        .pos-search-title {
            font-size: 1.05rem;
            font-weight: 700;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .search-input-box {
            position: relative;
            display: flex;
            align-items: center;
        }

        .search-icon-left {
            position: absolute;
            left: 18px;
            font-size: 1.35rem;
            color: #64748b;
            pointer-events: none;
        }

        .pos-search-input {
            width: 100%;
            height: 56px;
            font-size: 1.15rem;
            font-weight: 600;
            padding: 12px 50px 12px 56px;
            border-radius: 12px;
            border: 2px solid #3b82f6;
            background: #f8fafc;
            color: #FFFFFF;
            transition: all 0.2s ease;
            outline: none;
            box-shadow: 0 2px 8px rgba(59, 130, 246, 0.1);
        }

        .pos-search-input:focus {
            background: #ffffff;
            border-color: #2563eb;
            box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.15);
        }

        .pos-search-input:disabled {
            background: #f8fafc;
            border-color: #cbd5e1;
            color: #94a3b8;
            cursor: not-allowed;
            box-shadow: none;
        }

        .pos-clear-search {
            position: absolute;
            right: 18px;
            background: none;
            border: none;
            font-size: 1.5rem;
            color: #94a3b8;
            cursor: pointer;
            display: none;
            padding: 4px;
            line-height: 1;
        }

        .pos-clear-search:hover {
            color: #ef4444;
        }

        /* Search Results Container */
        .pos-results-container {
            margin-top: 1rem;
            display: none;
            max-height: 380px;
            overflow-y: auto;
            border-radius: 10px;
            border: 1px solid #e2e8f0;
            background: #ffffff;
            box-shadow: 0 10px 25px rgba(0,0,0,0.08);
            z-index: 100;
        }

        .pos-results-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 10px;
            padding: 12px;
        }

        .search-item-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 14px;
            border-radius: 8px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .search-item-card:hover {
            background: #eff6ff;
            border-color: #93c5fd;
            transform: translateY(-1px);
        }

        .search-item-card.is-out-of-stock {
            opacity: 0.65;
            background: #fef2f2;
            border-color: #fecaca;
        }

        .search-item-info {
            display: flex;
            align-items: center;
            gap: 12px;
            flex: 1;
            min-width: 0;
        }

        .search-item-thumb {
            width: 44px;
            height: 44px;
            border-radius: 6px;
            background: #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            flex-shrink: 0;
            overflow: hidden;
        }

        .search-item-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .search-item-details {
            min-width: 0;
            flex: 1;
        }

        .search-item-name {
            font-weight: 700;
            color: #FFFFFF;
            font-size: 0.95rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .search-item-meta {
            font-size: 0.8rem;
            color: #64748b;
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 2px;
        }

        .search-item-barcode {
            font-family: monospace;
            background: #e2e8f0;
            padding: 1px 5px;
            border-radius: 4px;
            font-weight: 600;
        }

        .search-item-right {
            text-align: right;
            margin-left: 12px;
            flex-shrink: 0;
        }

        .search-item-price {
            font-weight: 700;
            color: #047857;
            font-size: 1rem;
        }

        .search-item-stock {
            font-size: 0.775rem;
            font-weight: 600;
        }

        .stock-in { color: #16a34a; }
        .stock-low { color: #d97706; }
        .stock-out { color: #dc2626; }

        /* POS Table Area (like current_sale.php) */
        .pos-table-card {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05);
            border: 1px solid #e2e8f0;
            overflow: hidden;
            margin-bottom: 1.5rem;
        }

        .pos-table-header {
            padding: 1rem 1.5rem;
            background: #0f172a;
            color: #ffffff;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .pos-table {
            width: 100%;
            border-collapse: collapse;
        }

        .pos-table th {
            background: #f8fafc;
            color: #64748b;
            font-weight: 700;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 12px 16px;
            border-bottom: 2px solid #e2e8f0;
        }

        .pos-table td {
            padding: 14px 16px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
        }

        .pos-table tbody tr:hover {
            background: #f8fafc;
        }

        /* Editable Qty Input */
        .qty-control-group {
            display: inline-flex;
            align-items: center;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            overflow: hidden;
            background: #ffffff;
        }

        .qty-step-btn {
            background: #f8fafc;
            border: none;
            width: 32px;
            height: 36px;
            font-weight: 700;
            font-size: 1rem;
            color: #334155;
            cursor: pointer;
            transition: background 0.15s ease;
        }

        .qty-step-btn:hover {
            background: #e2e8f0;
            color: #FFFFFF;
        }

        .pos-qty-input {
            width: 55px;
            height: 36px;
            text-align: center;
            border: none;
            font-weight: 700;
            font-size: 0.95rem;
            color: #FFFFFF;
            outline: none;
        }

        .pos-qty-input::-webkit-inner-spin-button,
        .pos-qty-input::-webkit-outer-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }

        .btn-pos-remove {
            background: #fee2e2;
            color: #dc2626;
            border: 1px solid #fca5a5;
            border-radius: 6px;
            padding: 6px 12px;
            font-size: 0.825rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.15s ease;
        }

        .btn-pos-remove:hover {
            background: #dc2626;
            color: #ffffff;
        }

        .btn-create-temp-bill {
            width: 100%;
            height: 50px;
            background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
            color: #ffffff;
            font-size: 1rem;
            font-weight: 700;
            border: none;
            border-radius: 12px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 4px 14px rgba(2, 132, 199, 0.3);
            transition: all 0.2s ease;
        }

        .btn-create-temp-bill:hover:not(:disabled) {
            background: linear-gradient(135deg, #0369a1 0%, #075985 100%);
            transform: translateY(-2px);
            box-shadow: 0 6px 18px rgba(2, 132, 199, 0.4);
        }

        .btn-create-temp-bill:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        /* Autocomplete dropdown suggestion lists */
        .dropdown-suggestions {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
            max-height: 240px;
            overflow-y: auto;
            z-index: 1050;
            display: none;
            margin-top: 4px;
        }

        .suggestion-item {
            padding: 10px 14px;
            cursor: pointer;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 0.9rem;
            transition: background 0.15s ease;
        }

        .suggestion-item:last-child {
            border-bottom: none;
        }

        .suggestion-item:hover, .suggestion-item.active {
            background: #f0f9ff;
            color: #0284c7;
        }

        .suggestion-meta {
            font-size: 0.775rem;
            color: #64748b;
        }

        /* Saved Bills Table */
        .saved-table-wrap {
            overflow-x: auto;
        }

        .table-custom {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.95rem;
        }

        .table-custom th {
            background: #f8fafc;
            color: #64748b;
            font-weight: 700;
            font-size: 0.825rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 14px 18px;
            border-bottom: 1.5px solid #e2e8f0;
            white-space: nowrap;
        }

        .table-custom td {
            padding: 16px 18px;
            border-bottom: 1px solid #f1f5f9;
            vertical-align: middle;
            color: #FFFFFF;
        }

        .table-custom tr:hover td {
            background: #f8fafc;
        }

        /* Action Buttons in Saved Temporary Bills Table */
        .btn-action-view-bill {
            background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
            border: none;
            color: #ffffff;
            padding: 8px 14px;
            border-radius: 9px;
            font-size: 0.85rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 2px 6px rgba(2, 132, 199, 0.25);
            transition: all 0.2s ease;
        }

        .btn-action-view-bill:hover {
            background: linear-gradient(135deg, #0369a1 0%, #075985 100%);
            transform: translateY(-1px);
            box-shadow: 0 4px 12px rgba(2, 132, 199, 0.35);
        }

        .btn-action-update {
            background: #fef3c7;
            border: 1px solid #fde68a;
            color: #b45309;
            padding: 8px 14px;
            border-radius: 9px;
            font-size: 0.85rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }

        .btn-action-update:hover {
            background: #fde68a;
            border-color: #f59e0b;
            color: #92400e;
            transform: translateY(-1px);
        }

        .btn-action-cancel-row {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #dc2626;
            padding: 8px 14px;
            border-radius: 9px;
            font-size: 0.85rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }

        .btn-action-cancel-row:hover {
            background: #fee2e2;
            border-color: #f87171;
            color: #b91c1c;
            transform: translateY(-1px);
        }

        /* Action Buttons inside View Bill Modal */
        .btn-action-cancel {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #dc2626;
            padding: 8px 16px;
            border-radius: 9px;
            font-size: 0.875rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }

        .btn-action-cancel:hover {
            background: #fee2e2;
            border-color: #f87171;
            color: #b91c1c;
        }

        .btn-action-print {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #15803d;
            padding: 8px 16px;
            border-radius: 9px;
            font-size: 0.875rem;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s ease;
        }

        .btn-action-print:hover {
            background: #dcfce7;
            border-color: #86efac;
            color: #166534;
        }

        .btn-action-sell {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            border: none;
            color: #ffffff;
            padding: 8px 20px;
            border-radius: 9px;
            font-size: 0.9rem;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            box-shadow: 0 3px 10px rgba(16, 185, 129, 0.3);
            transition: all 0.2s ease;
        }

        .btn-action-sell:hover {
            background: linear-gradient(135deg, #059669 0%, #047857 100%);
            transform: translateY(-1px);
            box-shadow: 0 6px 14px rgba(16, 185, 129, 0.4);
        }

        /* Search input for table */
        .table-search-input {
            width: 260px;
            height: 38px;
            padding: 6px 12px;
            border-radius: 8px;
            border: 1px solid #e2e8f0;
            font-size: 0.875rem;
        }

        /* Modal Overlay */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(15, 23, 42, 0.65);
            backdrop-filter: blur(4px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            padding: 1rem;
        }

        .modal-card {
            background: #ffffff;
            border-radius: 18px;
            width: 100%;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
            overflow: hidden;
            border: 1px solid #e2e8f0;
            animation: modalFadeIn 0.2s ease-out;
        }

        @keyframes modalFadeIn {
            from { opacity: 0; transform: scale(0.96); }
            to { opacity: 1; transform: scale(1); }
        }

        .modal-header-custom {
            padding: 1.25rem 1.75rem;
            border-bottom: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #f8fafc;
        }

        .modal-title-custom {
            margin: 0;
            font-size: 1.15rem;
            font-weight: 800;
            color: #FFFFFF;
        }

        .modal-body-custom {
            padding: 1.5rem;
        }

        .modal-footer-custom {
            padding: 1rem 1.75rem;
            border-top: 1px solid #f1f5f9;
            background: #f8fafc;
            display: flex;
            align-items: center;
        }

        .btn-close-modal {
            background: none;
            border: none;
            font-size: 1.5rem;
            cursor: pointer;
            color: #64748b;
            line-height: 1;
            padding: 0;
        }

        .btn-close-modal:hover {
            color: #FFFFFF;
        }

        /* Print Bill Slip Box */
        .bill-slip-box {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 20px 24px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.02);
        }

        /* Payment Method & Sale Summary Styles (from current_sale.php) */
        .summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 0;
            border-bottom: 1px dashed #e2e8f0;
            font-size: 0.95rem;
        }

        .summary-row:last-child {
            border-bottom: none;
        }

        .summary-row-grand {
            padding: 12px 0;
            font-size: 1.25rem;
            font-weight: 800;
            color: #047857;
            border-top: 2px solid #e2e8f0;
            border-bottom: 2px solid #e2e8f0;
            margin: 6px 0;
        }

        .summary-input {
            width: 140px;
            text-align: right;
            padding: 6px 10px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
            font-weight: 700;
            font-size: 1rem;
            color: #FFFFFF;
        }

        .summary-input:focus {
            outline: none;
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.15);
        }

        .btn-complete-big {
            background: linear-gradient(135deg, #059669 0%, #047857 100%);
            color: #ffffff;
            border: none;
            padding: 12px 24px;
            border-radius: 10px;
            font-size: 1.05rem;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 4px 15px rgba(5, 150, 105, 0.3);
            transition: all 0.2s ease;
        }

        .btn-complete-big:hover:not(:disabled) {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(5, 150, 105, 0.4);
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        }

        .btn-complete-big:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        .btn-action-sell-row {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            border: none;
            color: #ffffff;
            padding: 5px 12px;
            border-radius: 7px;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            box-shadow: 0 2px 6px rgba(16, 185, 129, 0.25);
            transition: all 0.15s ease;
        }

        .btn-action-sell-row:hover {
            background: linear-gradient(135deg, #059669 0%, #047857 100%);
            transform: translateY(-1px);
            box-shadow: 0 4px 10px rgba(16, 185, 129, 0.35);
        }
    </style>

</head>
<body>

    <!-- Include Navbar -->
    <?php if (file_exists(__DIR__ . '/navbar.php')) { include __DIR__ . '/navbar.php'; } ?>

    <main class="temp-bill-wrapper">

        <!-- Flash Messages -->
        <?php if (!empty($success_msg)): ?>
            <div class="alert alert-success" style="border-radius: 12px; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between;">
                <div><i class="bi bi-check-circle-fill" style="margin-right: 6px;"></i> <?= $success_msg ?></div>
                <button type="button" class="alert-close" onclick="this.parentElement.remove();">&times;</button>
            </div>
        <?php endif; ?>

        <?php if (!empty($error_msg)): ?>
            <div class="alert alert-danger" style="border-radius: 12px; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between;">
                <div><i class="bi bi-exclamation-triangle-fill" style="margin-right: 6px;"></i> <?= htmlspecialchars($error_msg) ?></div>
                <button type="button" class="alert-close" onclick="this.parentElement.remove();">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Policy / Invariant Banner -->
        <div class="policy-banner">
            <div class="policy-icon">
                <i class="bi bi-shield-check"></i>
            </div>
            <div class="policy-text">
                <h4>Quotation & Estimate Guarantee (Zero Stock Deduction)</h4>
                <p>
                    A <strong>Temporary Customer Bill</strong> is strictly an estimate/quotation for the customer. 
                    Creating a temporary bill does <strong>NOT</strong> reduce inventory and is <strong>NOT</strong> counted as a sale. 
                    Inventory is deducted and recorded as a sale <em>only</em> when you click <strong>S. Product</strong>. 
                    Unpurchased bills automatically expire after <strong>10 days</strong> without affecting your inventory or sales ledger.
                </p>
            </div>
        </div>

        <div class="temp-bill-grid">

            <!-- ==============================================
                 1. CREATE / UPDATE TEMPORARY BILL SECTION
                 (Works like current_sale.php: Customer Name First, Searchable Products, Current Sale Items)
                 ============================================== -->
            <div class="content-card" id="createTempBillCard">
                <div class="content-card-header">
                    <h3 class="content-card-title">
                        <i class="bi bi-pencil-square" style="color: #0284c7;"></i>
                        <span id="formCardTitle">Create Temporary Bill</span>
                    </h3>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span class="badge" id="formCardBadge" style="background: #e0f2fe; color: #0369a1; font-weight: 700; padding: 6px 14px; border-radius: 8px;">Estimate</span>
                        <button type="button" id="btnCancelEdit" class="btn btn-sm btn-outline-secondary" style="display: none; font-weight: 700; border-radius: 8px; padding: 5px 12px;" onclick="cancelEditMode()">
                            <i class="bi bi-x-lg"></i> Cancel Edit
                        </button>
                    </div>
                </div>
                <div class="content-card-body">

                    <!-- STEP 1: CUSTOMER NAME (REQUIRED FIRST) -->
                    <div class="cust-step-card">
                        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
                            <label class="form-label-custom" style="margin: 0; font-size: 0.95rem;">
                                <span style="background: #0284c7; color: #ffffff; padding: 2px 8px; border-radius: 6px; font-size: 0.8rem; margin-right: 6px;">Step 1</span>
                                Customer Name <span style="color: #dc2626;">* (Required First)</span>
                            </label>
                            <span style="font-size: 0.8rem; color: #64748b;">Must be entered before searching products</span>
                        </div>

                        <div style="position: relative;">
                            <input 
                                type="text" 
                                id="tempCustomerName" 
                                class="form-control-custom" 
                                placeholder="Search or type customer name..." 
                                autocomplete="off"
                                required
                            >
                            <!-- Autocomplete dropdown -->
                            <div class="dropdown-suggestions" id="customerSuggestions"></div>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-top: 10px;">
                            <div>
                                <label class="form-label-custom" for="tempCustomerPhone">
                                    Customer Phone <span style="font-size: 0.775rem; color: #64748b; font-weight: 400;">(Optional)</span>
                                </label>
                                <input type="text" id="tempCustomerPhone" class="form-control-custom" placeholder="e.g. 0300-1234567">
                            </div>
                            <div>
                                <label class="form-label-custom" for="tempNotes">
                                    Notes / Quotation Remarks <span style="font-size: 0.775rem; color: #64748b; font-weight: 400;">(Optional)</span>
                                </label>
                                <input type="text" id="tempNotes" class="form-control-custom" placeholder="Quotation details, terms, etc...">
                            </div>
                        </div>

                        <!-- Customer Lock / Status Banner -->
                        <div id="custReqNotice" class="cust-req-notice locked">
                            <i class="bi bi-shield-lock-fill" id="custNoticeIcon" style="font-size: 1.1rem;"></i>
                            <span id="custNoticeText">
                                <strong>Customer Name is required first:</strong> Please enter or select a customer name above to unlock product search and start adding items.
                            </span>
                        </div>
                    </div>

                    <!-- STEP 2: SEARCH PRODUCT NAME & BARCODE (LIKE current_sale.php) -->
                    <div class="pos-search-wrapper">
                        <div class="pos-search-header">
                            <div class="pos-search-title">
                                <span style="background: #0284c7; color: #ffffff; padding: 2px 8px; border-radius: 6px; font-size: 0.8rem;">Step 2</span>
                                <span>🔍</span> Search Product Name & Barcode
                            </div>
                            <div style="font-size: 0.825rem; color: #64748b;">
                                Type product name (e.g. <em>"Pan"</em>) or scan barcode with USB scanner
                            </div>
                        </div>

                        <div class="search-input-box">
                            <span class="search-icon-left"><i class="bi bi-search"></i></span>
                            <input 
                                type="text" 
                                id="posProductSearchInput" 
                                class="pos-search-input" 
                                placeholder="🔒 Enter Customer Name above first to search products..." 
                                autocomplete="off"
                                disabled
                            >
                            <button type="button" id="posClearSearchBtn" class="pos-clear-search" title="Clear Search">&times;</button>
                        </div>

                        <!-- Live Search Results Dropdown/Grid -->
                        <div id="posSearchResultsContainer" class="pos-results-container">
                            <div id="posSearchResultsGrid" class="pos-results-grid"></div>
                        </div>

                        <!-- Search Notification Banner -->
                        <div id="posSearchAlert" style="display: none; margin-top: 10px; padding: 10px 14px; border-radius: 8px; font-size: 0.875rem; font-weight: 600;"></div>
                    </div>

                    <!-- STEP 3: CURRENT SALE ITEMS TABLE (LIKE current_sale.php) -->
                    <div class="pos-table-card">
                        <div class="pos-table-header">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <span style="font-size: 1.25rem;">📋</span>
                                <h3 style="margin: 0; font-size: 1.1rem; font-weight: 700; color: #ffffff;">Current Sale Items</h3>
                            </div>
                            <div style="display: flex; align-items: center; gap: 12px;">
                                <span id="posItemCountBadge" style="font-size: 0.85rem; background: rgba(255,255,255,0.15); padding: 4px 10px; border-radius: 20px;">0 items</span>
                                <button type="button" id="btnClearCurrentSale" class="btn-secondary" style="display: none; padding: 4px 10px; font-size: 0.8rem; background: rgba(239, 68, 68, 0.2); color: #fca5a5; border-color: rgba(239, 68, 68, 0.3);">
                                    Clear Table
                                </button>
                            </div>
                        </div>

                        <div style="overflow-x: auto;">
                            <table class="pos-table">
                                <thead>
                                    <tr>
                                        <th>Product Name</th>
                                        <th style="width: 150px;">Barcode</th>
                                        <th style="width: 140px; text-align: right;">Sale Price</th>
                                        <th style="width: 160px; text-align: center;">Quantity</th>
                                        <th style="width: 160px; text-align: right;">Total</th>
                                        <th style="width: 100px; text-align: center;">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="posTableBody">
                                    <tr id="emptyPosRow">
                                        <td colspan="6" style="text-align: center; padding: 3rem 1rem; color: #64748b;">
                                            <div style="font-size: 2.5rem; margin-bottom: 8px;">🛒</div>
                                            <h4 style="color: #FFFFFF; font-weight: 700; margin-bottom: 4px;">No products added to temporary bill</h4>
                                            <p style="font-size: 0.875rem; margin: 0;">Enter Customer Name above and search products to add them to this temporary bill.</p>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- STEP 4: SUMMARY & SUBMIT ACTION -->
                    <div style="display: flex; justify-content: flex-end; margin-top: 1.25rem;">
                        <div style="width: 340px; background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 16px 20px;">
                            <div style="display: flex; justify-content: space-between; font-size: 0.9rem; color: #64748b; margin-bottom: 6px;">
                                <span>Total Products:</span>
                                <strong id="summaryProductsCount" style="color: #FFFFFF;">0 items</strong>
                            </div>
                            <div style="display: flex; justify-content: space-between; font-size: 0.9rem; color: #64748b; margin-bottom: 8px;">
                                <span>Total Quantity:</span>
                                <strong id="summaryTotalUnits" style="color: #FFFFFF;">0 units</strong>
                            </div>
                            <div style="display: flex; justify-content: space-between; font-size: 1.3rem; font-weight: 800; color: #FFFFFF; padding-top: 8px; border-top: 1.5px dashed #cbd5e1; margin-bottom: 14px;">
                                <span>Grand Total:</span>
                                <span id="summaryGrandTotal" style="color: #059669;">Rs 0.00</span>
                            </div>

                            <form method="POST" action="temporary_bills.php" id="tempBillForm">
                                <input type="hidden" name="action" id="tempBillAction" value="create_temp_bill">
                                <input type="hidden" name="original_customer_name" id="originalCustomerNameInput" value="">
                                <input type="hidden" name="customer_name" id="formCustomerName">
                                <input type="hidden" name="customer_phone" id="formCustomerPhone">
                                <input type="hidden" name="notes" id="formNotes">
                                <input type="hidden" name="items_json" id="formItemsJson">

                                <button type="submit" class="btn-create-temp-bill" id="btnSubmitTempBill" disabled>
                                    <i class="bi bi-plus-circle" id="btnSubmitIcon"></i>
                                    <span id="btnSubmitText">Save Temporary Bill</span>
                                </button>
                            </form>
                        </div>
                    </div>

                </div>
            </div>

            <!-- ==============================================
                 2. SAVED TEMPORARY BILLS LIST
                 (Features: Customer Name, View Bill, Update, Cancel buttons)
                 ============================================== -->
            <div class="content-card">
                <div class="content-card-header">
                    <div>
                        <h3 class="content-card-title">
                            <i class="bi bi-folder-check" style="color: #0284c7;"></i>
                            Saved Temporary Bills
                        </h3>
                        <div style="font-size: 0.8rem; color: #64748b; margin-top: 2px;">
                            Active estimates pending customer confirmation (Zero stock deduction until purchased)
                        </div>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <input type="text" id="billFilterInput" class="table-search-input" placeholder="Search customer...">
                    </div>
                </div>

                <div class="content-card-body" style="padding: 0;">
                    <div class="saved-table-wrap">
                        <table class="table-custom" id="savedBillsTable">
                            <thead>
                                <tr>
                                    <th>Customer Name</th>
                                    <th style="text-align: center; width: 150px;">Items / Units</th>
                                    <th style="text-align: right; width: 150px;">Grand Total</th>
                                    <th style="text-align: right; width: 340px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($customer_bills)): ?>
                                    <tr>
                                        <td colspan="4" style="text-align: center; padding: 3rem 1.5rem; color: #64748b;">
                                            <i class="bi bi-file-earmark-x" style="font-size: 2.5rem; color: #94a3b8; display: block; margin-bottom: 8px;"></i>
                                            <div style="font-weight: 700; font-size: 1.05rem; color: #334155;">No Active Temporary Bills Found</div>
                                            <div style="font-size: 0.85rem; margin-top: 4px;">Fill out the form above to create a quotation or temporary estimate.</div>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($customer_bills as $cb): ?>
                                        <tr class="bill-row-item" data-customer="<?= htmlspecialchars(strtolower($cb['customer_name'])) ?>">
                                            <!-- Customer Name -->
                                            <td>
                                                <div style="font-weight: 700; color: #FFFFFF; font-size: 1rem; display: flex; align-items: center; gap: 10px;">
                                                    <i class="bi bi-person-circle" style="color: #0284c7; font-size: 1.25rem;"></i>
                                                    <span><?= htmlspecialchars($cb['customer_name']) ?></span>
                                                </div>
                                                <?php if (!empty($cb['customer_phone'])): ?>
                                                    <div style="font-size: 0.8rem; color: #64748b; margin-left: 30px; margin-top: 2px;">
                                                        <i class="bi bi-telephone" style="font-size: 0.725rem;"></i> <?= htmlspecialchars($cb['customer_phone']) ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>

                                            <!-- Items / Units -->
                                            <td style="text-align: center;">
                                                <span class="badge" style="background: #f8fafc; color: #FFFFFF; font-weight: 700; padding: 5px 10px; border-radius: 8px; font-size: 0.825rem;">
                                                    <?= count($cb['items']) ?> items (<?= $cb['total_qty'] ?> units)
                                                </span>
                                            </td>

                                            <!-- Grand Total -->
                                            <td style="text-align: right;">
                                                <strong style="color: #059669; font-size: 1.05rem;">
                                                    Rs <?= number_format($cb['grand_total'], 2) ?>
                                                </strong>
                                                <div style="font-size: 0.75rem; color: #64748b; margin-top: 1px;">
                                                    <?= max(0, $cb['days_left']) ?> days left
                                                </div>
                                            </td>

                                            <!-- Buttons: S. Product, View Bill, Print, Update, Cancel -->
                                            <td style="text-align: right; white-space: nowrap;">
                                                <div style="display: inline-flex; align-items: center; gap: 6px;">
                                                    <!-- 0. S. Product Button -->
                                                    <button type="button" class="btn-action-sell-row"
                                                        onclick="openSellCustomerModal(<?= htmlspecialchars(json_encode($cb), ENT_QUOTES, 'UTF-8') ?>)"
                                                        title="Sell Product (Cash / Credit)">
                                                        <i class="bi bi-cart-check-fill"></i> S. Product
                                                    </button>

                                                    <!-- 1. View Bill Button -->
                                                    <button type="button" class="btn-action-view-bill"
                                                        onclick="openViewBillModal(<?= htmlspecialchars(json_encode($cb), ENT_QUOTES, 'UTF-8') ?>)"
                                                        title="View printable bill slip">
                                                        <i class="bi bi-receipt"></i> View Bill
                                                    </button>

                                                    <!-- 2. Print Button -->
                                                    <button type="button" class="btn-action-print"
                                                        onclick="printTemporaryBill('<?= htmlspecialchars($cb['customer_name'], ENT_QUOTES) ?>', event)"
                                                        title="Print this temporary bill">
                                                        <i class="bi bi-printer"></i> Print
                                                    </button>

                                                    <!-- 3. Update Button -->
                                                    <button type="button" class="btn-action-update"
                                                        onclick="loadBillForUpdate(<?= htmlspecialchars(json_encode($cb), ENT_QUOTES, 'UTF-8') ?>)"
                                                        title="Edit and update this temporary bill">
                                                        <i class="bi bi-pencil-square"></i> Update
                                                    </button>

                                                    <!-- 4. Cancel Button -->
                                                    <button type="button" class="btn-action-cancel-row"
                                                        onclick="triggerCancelDirect('<?= htmlspecialchars($cb['customer_name'], ENT_QUOTES) ?>')"
                                                        title="Cancel this temporary bill">
                                                        <i class="bi bi-x-circle"></i> Cancel
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Footer Summary Counter -->
                <div style="padding: 1rem 1.5rem; background: #f8fafc; border-top: 1px solid #f1f5f9; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; font-size: 0.825rem; color: #64748b;">
                    <div>
                        Active Customer Bill(s): <strong><?= count($customer_bills) ?></strong>
                    </div>
                    <div style="display: flex; gap: 14px;">
                        <span><i class="bi bi-check-circle" style="color: #10b981;"></i> Converted to Sales: <strong><?= (int)($bill_stats['total_converted'] ?? 0) ?></strong></span>
                        <span><i class="bi bi-x-circle" style="color: #ef4444;"></i> Cancelled: <strong><?= (int)($bill_stats['total_cancelled'] ?? 0) ?></strong></span>
                        <span><i class="bi bi-clock" style="color: #f59e0b;"></i> Expired (10d): <strong><?= (int)($bill_stats['total_expired'] ?? 0) ?></strong></span>
                    </div>
                </div>

            </div>

        </div>

    </main>

    <!-- ==============================================
         3. VIEW BILL MODAL (PROFESSIONAL BILL/PRINT-STYLE)
         Shows ALL products belonging to that temporary bill
         ============================================== -->
    <div id="viewBillModal" class="modal-overlay">
        <div class="modal-card" style="max-width: 720px; width: 95%;">
            <!-- Header -->
            <div class="modal-header-custom" style="background: #f8fafc; border-bottom: 2px solid #e2e8f0; padding: 1.25rem 1.75rem;">
                <div>
                    <h4 class="modal-title-custom" style="display: flex; align-items: center; gap: 8px; font-size: 1.2rem;">
                        <i class="bi bi-file-earmark-text" style="color: #0284c7;"></i>
                        Temporary Customer Bill
                    </h4>
                    <div style="font-size: 0.8rem; color: #64748b; margin-top: 2px;">
                        Estimate / Quotation Slip (Zero stock deduction until purchased)
                    </div>
                </div>
                <button type="button" class="btn-close-modal" onclick="closeViewBillModal()">&times;</button>
            </div>

            <div class="modal-body-custom" style="padding: 1.75rem; max-height: 75vh; overflow-y: auto;">
                <!-- Professional Bill/Slip Box -->
                <div id="printableCustomerBillArea" class="bill-slip-box">
                    
                    <!-- Store Brand Header -->
                    <div style="text-align: center; border-bottom: 2px dashed #cbd5e1; padding-bottom: 12px; margin-bottom: 16px;">
                        <h3 style="margin: 0; font-size: 1.35rem; font-weight: 800; color: #FFFFFF; text-transform: uppercase;">
                            <?= htmlspecialchars(function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale') ?>
                        </h3>
                        <div style="font-size: 0.825rem; color: #64748b; margin-top: 2px;">
                            <?= htmlspecialchars(function_exists('getSetting') ? getSetting('business_address', 'Main Bazar') : 'Main Bazar') ?> | Ph: <?= htmlspecialchars(function_exists('getSetting') ? getSetting('business_phone', '0300-1234567') : '0300-1234567') ?>
                        </div>
                        <div style="display: inline-block; margin-top: 6px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; font-size: 0.75rem; font-weight: 700; padding: 2px 12px; border-radius: 9999px; text-transform: uppercase; letter-spacing: 0.05em;">
                            Temporary Estimate Bill / عارضی بل
                        </div>
                    </div>

                    <!-- Customer Name & Bill Date -->
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 12px 14px; margin-bottom: 16px;">
                        <div>
                            <div style="font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 700;">Customer Name</div>
                            <div id="vbCustomerName" style="font-size: 1.1rem; font-weight: 800; color: #FFFFFF; margin-top: 2px;"></div>
                            <div id="vbCustomerPhone" style="font-size: 0.8rem; color: #64748b; margin-top: 1px;"></div>
                        </div>
                        <div style="text-align: right;">
                            <div style="font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 700;">Bill Date</div>
                            <div id="vbBillDate" style="font-size: 0.95rem; font-weight: 700; color: #0284c7; margin-top: 2px;"></div>
                            <div id="vbValidityBadge" style="font-size: 0.75rem; color: #166534; font-weight: 600; margin-top: 2px;"></div>
                        </div>
                    </div>

                    <!-- Products Table: Shows ALL products belonging to that customer's temporary bill -->
                    <div style="border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; margin-bottom: 16px;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                            <thead>
                                <tr style="background: #f8fafc; border-bottom: 1.5px solid #cbd5e1; color: #334155; font-size: 0.8rem; text-transform: uppercase;">
                                    <th style="padding: 10px 12px; text-align: center; width: 40px;">#</th>
                                    <th style="padding: 10px 12px; text-align: left;">Product Name</th>
                                    <th style="padding: 10px 12px; text-align: right; width: 120px;">Price (PKR)</th>
                                    <th style="padding: 10px 12px; text-align: center; width: 80px;">Quantity</th>
                                    <th style="padding: 10px 12px; text-align: right; width: 130px;">Total</th>
                                </tr>
                            </thead>
                            <tbody id="vbItemsTableBody">
                                <!-- Populated dynamically with all products -->
                            </tbody>
                        </table>
                    </div>

                    <!-- Grand Total (PKR) -->
                    <div style="display: flex; justify-content: flex-end; margin-bottom: 16px;">
                        <div style="width: 290px; background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 10px; padding: 12px 16px;">
                            <div style="display: flex; justify-content: space-between; font-size: 0.85rem; color: #64748b; margin-bottom: 6px;">
                                <span>Total Products:</span>
                                <span id="vbTotalProductsCount" style="font-weight: 700; color: #FFFFFF;"></span>
                            </div>
                            <div style="display: flex; justify-content: space-between; font-size: 0.85rem; color: #64748b; margin-bottom: 6px;">
                                <span>Total Quantity:</span>
                                <span id="vbTotalQty" style="font-weight: 700; color: #FFFFFF;"></span>
                            </div>
                            <div style="display: flex; justify-content: space-between; font-size: 1.25rem; font-weight: 800; color: #FFFFFF; padding-top: 8px; border-top: 1.5px dashed #cbd5e1;">
                                <span>Grand Total:</span>
                                <span id="vbGrandTotal" style="color: #059669;"></span>
                            </div>
                        </div>
                    </div>

                    <!-- Expiry Note -->
                    <div style="font-size: 0.775rem; color: #64748b; text-align: center; padding: 8px 12px; background: #fffbeb; border: 1px dashed #fde68a; border-radius: 8px;">
                        <i class="bi bi-info-circle" style="color: #d97706;"></i>
                        This estimate bill automatically expires after 10 days. Inventory will only be deducted when you click <strong>S. Product</strong>.
                    </div>
                </div>
            </div>

            <!-- Modal Footer: The 3 Existing Buttons (Cancel, Print, S. Product) -->
            <div class="modal-footer-custom" style="background: #f8fafc; border-top: 1px solid #f1f5f9; padding: 1.25rem 1.75rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                <button type="button" class="btn btn-secondary" onclick="closeViewBillModal()" style="padding: 8px 16px; border-radius: 8px; font-weight: 600; border: 1px solid #e2e8f0; background: #ffffff; color: #64748b; cursor: pointer;">
                    Close
                </button>
                <div style="display: inline-flex; align-items: center; gap: 10px;">
                    <!-- 1. Cancel button -->
                    <button type="button" class="btn-action-cancel" onclick="triggerCancelFromView()">
                        <i class="bi bi-trash3"></i> Cancel
                    </button>

                    <!-- 2. Print button -->
                    <button type="button" class="btn-action-print" id="btnPrintBillModal" onclick="printTemporaryBill('', event)" title="Print this temporary bill">
                        <i class="bi bi-printer"></i> Print
                    </button>

                    <!-- 3. S. Product button -->
                    <button type="button" class="btn-action-sell" onclick="triggerSellFromView()">
                        <i class="bi bi-cart-check-fill"></i> S. Product
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- ==============================================
         4. CONFIRM CANCEL MODAL
         ============================================== -->
    <div id="cancelCustomerModal" class="modal-overlay">
        <div class="modal-card" style="max-width: 480px;">
            <div class="modal-header-custom">
                <h4 class="modal-title-custom" style="color: #dc2626;">
                    <i class="bi bi-exclamation-octagon-fill" style="margin-right: 6px;"></i>
                    Cancel Temporary Bill
                </h4>
                <button type="button" class="btn-close-modal" onclick="closeCancelCustomerModal()">&times;</button>
            </div>
            <form method="POST" action="temporary_bills.php">
                <input type="hidden" name="action" value="cancel_customer_temp_bill">
                <input type="hidden" name="customer_name" id="cancelCustomerNameInput">
                <div class="modal-body-custom">
                    <p style="font-size: 0.95rem; color: #334155; margin: 0 0 10px 0;">
                        Are you sure you want to cancel the temporary bill for <strong id="cancelCustomerNameDisplay"></strong>?
                    </p>
                    <p style="font-size: 0.85rem; color: #64748b; margin: 0;">
                        Cancelling will remove this temporary bill from the saved bills list. Zero changes will be made to your inventory or sales ledger.
                    </p>
                </div>
                <div class="modal-footer-custom" style="justify-content: flex-end; gap: 10px;">
                    <button type="button" onclick="closeCancelCustomerModal()" style="padding: 7px 16px; border-radius: 8px; font-weight: 600; border: 1px solid #e2e8f0; background: #ffffff; color: #334155; cursor: pointer;">
                        Back
                    </button>
                    <button type="submit" style="padding: 7px 18px; border-radius: 8px; font-weight: 700; background: #dc2626; color: #ffffff; border: none; cursor: pointer;">
                        Yes, Cancel Bill
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ==============================================
         5. CONFIRM S. PRODUCT (SALE PURCHASE) MODAL
         ============================================== -->
    <!-- ==============================================
         5. CONFIRM S. PRODUCT (SALE PURCHASE) MODAL
         Features Cash vs Credit (Qarz) workflow from current_sale.php
         ============================================== -->
    <div id="sellCustomerModal" class="modal-overlay">
        <div class="modal-card" style="max-width: 620px; width: 95%;">
            <div class="modal-header-custom" style="background: #f0fdf4; border-bottom: 2px solid #bbf7d0;">
                <div>
                    <h4 class="modal-title-custom" style="color: #15803d; display: flex; align-items: center; gap: 8px;">
                        <i class="bi bi-cart-check-fill"></i>
                        Confirm Sale (S. Product)
                    </h4>
                    <div style="font-size: 0.8rem; color: #166534; margin-top: 2px;">
                        Choose Cash or Credit (Qarz) payment option to complete this sale
                    </div>
                </div>
                <button type="button" class="btn-close-modal" onclick="closeSellCustomerModal()">&times;</button>
            </div>
            <form method="POST" action="temporary_bills.php" id="sellCustomerForm" onsubmit="return handleSellSubmit(event);">
                <input type="hidden" name="action" value="sell_customer_temp_bill">
                <input type="hidden" name="original_customer_name" id="sellOriginalCustomerNameInput">
                <input type="hidden" name="payment_type" id="sellPaymentTypeInput" value="cash">

                <div class="modal-body-custom" style="padding: 1.5rem; max-height: 75vh; overflow-y: auto;">
                    
                    <!-- Customer & Items Quick Summary Card -->
                    <div style="background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 12px 16px; margin-bottom: 1.25rem;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <i class="bi bi-person-circle" style="color: #0284c7; font-size: 1.35rem;"></i>
                                <strong id="sellCustomerNameDisplay" style="font-size: 1.05rem; color: #FFFFFF;"></strong>
                            </div>
                            <span id="sellProductCountBadge" class="badge" style="background: #e0f2fe; color: #0369a1; font-weight: 700; padding: 4px 10px; border-radius: 20px;"></span>
                        </div>
                        <div style="display: flex; justify-content: space-between; font-size: 0.85rem; color: #64748b;">
                            <span>Total Units: <strong id="sellTotalQtyDisplay" style="color: #FFFFFF;"></strong></span>
                            <span>Estimate Total: <strong id="sellBillTotalDisplay" style="color: #059669; font-size: 0.95rem;"></strong></span>
                        </div>
                    </div>

                    <!-- 1. Payment Method Toggle (Identical to current_sale.php) -->
                    <div style="margin-bottom: 1.25rem;">
                        <label style="display: block; font-size: 0.875rem; font-weight: 700; color: #334155; margin-bottom: 6px;">
                            Select Payment Option:
                        </label>
                        <div style="display: flex; background: #f8fafc; padding: 4px; border-radius: 10px; border: 1px solid #e2e8f0; gap: 4px;">
                            <label id="sellLblCashSale" style="flex: 1; text-align: center; cursor: pointer; padding: 10px 12px; border-radius: 8px; font-size: 0.95rem; font-weight: 700; background: #ffffff; color: #059669; box-shadow: 0 1px 4px rgba(0,0,0,0.1); transition: all 0.15s ease;">
                                <input type="radio" name="sell_payment_type_toggle" id="sellRadioCashSale" value="cash" checked style="display: none;">
                                💵 Cash Sale
                            </label>
                            <label id="sellLblCreditSale" style="flex: 1; text-align: center; cursor: pointer; padding: 10px 12px; border-radius: 8px; font-size: 0.95rem; font-weight: 700; color: #64748b; transition: all 0.15s ease;">
                                <input type="radio" name="sell_payment_type_toggle" id="sellRadioCreditSale" value="credit" style="display: none;">
                                📝 Credit / Qarz (Khata)
                            </label>
                        </div>
                    </div>

                    <!-- 2. Customer Fields Container (Identical to current_sale.php) -->
                    <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px; margin-bottom: 1.25rem;">
                        <div style="margin-bottom: 0.85rem;">
                            <label for="sellCustomerNameInput" style="display: block; font-size: 0.85rem; font-weight: 600; color: #334155; margin-bottom: 4px;">
                                Customer Name <span id="sellCustReq" style="color: #dc2626; display: none;">* (Required for Credit / Qarz)</span>
                            </label>
                            <input 
                                type="text" 
                                id="sellCustomerNameInput" 
                                name="customer_name"
                                class="form-control-custom" 
                                placeholder="e.g. Muhammad Ali" 
                                autocomplete="off"
                                list="sellCustomerDatalist"
                                style="width: 100%;"
                            >
                            <datalist id="sellCustomerDatalist">
                                <?php if (!empty($customers)): ?>
                                    <?php foreach ($customers as $c): ?>
                                        <option value="<?= htmlspecialchars($c['name']) ?>" data-phone="<?= htmlspecialchars($c['phone'] ?? '') ?>" data-address="<?= htmlspecialchars($c['address'] ?? '') ?>">
                                            <?= htmlspecialchars($c['name']) ?> <?= !empty($c['phone']) ? '(' . htmlspecialchars($c['phone']) . ')' : '' ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </datalist>
                        </div>

                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                            <div>
                                <label for="sellCustomerPhoneInput" style="display: block; font-size: 0.85rem; font-weight: 600; color: #334155; margin-bottom: 4px;">Phone Number</label>
                                <input 
                                    type="text" 
                                    id="sellCustomerPhoneInput" 
                                    name="customer_phone"
                                    class="form-control-custom" 
                                    placeholder="e.g. 0300-1234567" 
                                    style="width: 100%;"
                                >
                            </div>
                            <div>
                                <label for="sellCustomerAddressInput" style="display: block; font-size: 0.85rem; font-weight: 600; color: #334155; margin-bottom: 4px;">Address</label>
                                <input 
                                    type="text" 
                                    id="sellCustomerAddressInput" 
                                    name="customer_address"
                                    class="form-control-custom" 
                                    placeholder="e.g. Main Market, Shop #12" 
                                    style="width: 100%;"
                                >
                            </div>
                        </div>

                        <div id="sellCreditNoticeBanner" style="display: none; margin-top: 10px; background: #fef3c7; border: 1px solid #fde68a; color: #92400e; padding: 10px 14px; border-radius: 8px; font-size: 0.825rem;">
                            <i class="bi bi-info-circle-fill me-1"></i> Outstanding due balance will be recorded automatically into this customer's <strong>Customer Khata</strong> ledger.
                        </div>
                    </div>

                    <!-- 3. Sale Calculation Summary (Identical to current_sale.php) -->
                    <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px; margin-bottom: 1.25rem;">
                        <h5 style="font-size: 0.95rem; font-weight: 700; color: #FFFFFF; margin: 0 0 10px 0; display: flex; align-items: center; gap: 6px;">
                            <span>🧾</span> Sale Summary & Calculations
                        </h5>

                        <!-- Sub Total -->
                        <div class="summary-row">
                            <span style="font-weight: 600; color: #64748b;">Sub Total:</span>
                            <strong style="font-size: 1.05rem; color: #FFFFFF;" id="sellSubTotalDisplay">Rs 0.00</strong>
                        </div>

                        <!-- Discount -->
                        <div class="summary-row">
                            <span style="font-weight: 600; color: #64748b;">Discount (Rs):</span>
                            <input 
                                type="number" 
                                step="0.01" 
                                min="0" 
                                name="discount" 
                                id="sellDiscountInput" 
                                class="summary-input" 
                                value="0.00" 
                                placeholder="0.00"
                            >
                        </div>

                        <!-- Grand Total -->
                        <div class="summary-row summary-row-grand">
                            <span>Grand Total:</span>
                            <span id="sellGrandTotalDisplay">Rs 0.00</span>
                        </div>

                        <!-- Paid Amount -->
                        <div class="summary-row">
                            <span style="font-weight: 600; color: #64748b;">Paid Amount (Rs):</span>
                            <input 
                                type="number" 
                                step="0.01" 
                                min="0" 
                                name="paid_amount" 
                                id="sellPaidInput" 
                                class="summary-input" 
                                value="0.00" 
                                placeholder="0.00"
                            >
                        </div>

                        <!-- Due Amount -->
                        <div class="summary-row">
                            <span style="font-weight: 600; color: #64748b;">Due Amount:</span>
                            <strong style="font-size: 1.1rem; color: #059669;" id="sellDueDisplay">Rs 0.00</strong>
                        </div>
                    </div>

                    <!-- Process Info Banner -->
                    <div style="font-size: 0.825rem; color: #64748b; line-height: 1.45; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; padding: 10px 12px;">
                        <i class="bi bi-shield-check" style="color: #059669; margin-right: 4px;"></i>
                        <strong>Upon confirming sale:</strong> Inventory stock will be deducted, sales record created, customer ledger updated (if credit), temporary bill removed from active estimates, and sales invoice auto-printed.
                    </div>

                </div>

                <!-- Modal Footer Actions -->
                <div class="modal-footer-custom" style="justify-content: flex-end; gap: 10px; padding: 1rem 1.75rem; background: #f8fafc; border-top: 1px solid #f1f5f9;">
                    <button type="button" onclick="closeSellCustomerModal()" style="padding: 9px 18px; border-radius: 8px; font-weight: 600; border: 1px solid #e2e8f0; background: #ffffff; color: #334155; cursor: pointer;">
                        Cancel
                    </button>
                    <button type="submit" id="btnConfirmSellSubmit" class="btn-complete-big" style="width: auto; padding: 9px 24px; font-size: 0.95rem; margin-top: 0;">
                        <i class="bi bi-check2-circle"></i> Complete Sale & Confirm
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- JavaScript for Dynamic Calculation, Autocomplete, View Bill Modal, and Actions -->
    <script>
        // Master Catalog & Customer Data
        const productsCatalog = <?= json_encode($products) ?>;
        const customersList   = <?= json_encode($customers) ?>;

        // Step 1: Customer Form Elements
        const tempCustomerName    = document.getElementById('tempCustomerName');
        const tempCustomerPhone   = document.getElementById('tempCustomerPhone');
        const tempNotes           = document.getElementById('tempNotes');
        const customerSuggestions = document.getElementById('customerSuggestions');
        const custReqNotice       = document.getElementById('custReqNotice');
        const custNoticeIcon      = document.getElementById('custNoticeIcon');
        const custNoticeText      = document.getElementById('custNoticeText');

        // Step 2: Search Elements
        const posProductSearchInput      = document.getElementById('posProductSearchInput');
        const posClearSearchBtn          = document.getElementById('posClearSearchBtn');
        const posSearchResultsContainer  = document.getElementById('posSearchResultsContainer');
        const posSearchResultsGrid       = document.getElementById('posSearchResultsGrid');
        const posSearchAlert             = document.getElementById('posSearchAlert');

        // Step 3: Current Sale Items Table Elements
        const posTableBody        = document.getElementById('posTableBody');
        const posItemCountBadge   = document.getElementById('posItemCountBadge');
        const btnClearCurrentSale = document.getElementById('btnClearCurrentSale');

        // Step 4: Summary & Submission Elements
        const summaryProductsCount = document.getElementById('summaryProductsCount');
        const summaryTotalUnits    = document.getElementById('summaryTotalUnits');
        const summaryGrandTotal    = document.getElementById('summaryGrandTotal');

        const tempBillForm              = document.getElementById('tempBillForm');
        const tempBillAction            = document.getElementById('tempBillAction');
        const originalCustomerNameInput = document.getElementById('originalCustomerNameInput');
        const formCustomerName          = document.getElementById('formCustomerName');
        const formCustomerPhone         = document.getElementById('formCustomerPhone');
        const formNotes                 = document.getElementById('formNotes');
        const formItemsJson             = document.getElementById('formItemsJson');
        const btnSubmitTempBill         = document.getElementById('btnSubmitTempBill');
        const btnSubmitText             = document.getElementById('btnSubmitText');
        const btnSubmitIcon             = document.getElementById('btnSubmitIcon');
        const formCardTitle             = document.getElementById('formCardTitle');
        const formCardBadge             = document.getElementById('formCardBadge');
        const btnCancelEdit             = document.getElementById('btnCancelEdit');

        // Cart items array: [{ id, name, barcode, price, current_stock, qty, notes }]
        let tempCart = [];
        let searchDebounceTimer = null;

        // Escape HTML helper
        function escapeHtml(text) {
            if (!text) return '';
            const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
            return text.toString().replace(/[&<>"']/g, function(m) { return map[m]; });
        }

        // Format PKR helper
        function formatPKR(val) {
            return "Rs " + parseFloat(val || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        // Notification alert
        function showPosAlert(msg, isSuccess = true) {
            if (!posSearchAlert) return;
            posSearchAlert.textContent = msg;
            posSearchAlert.style.display = "block";
            if (isSuccess) {
                posSearchAlert.style.background = "#dcfce7";
                posSearchAlert.style.color = "#166534";
                posSearchAlert.style.border = "1px solid #bbf7d0";
            } else {
                posSearchAlert.style.background = "#fee2e2";
                posSearchAlert.style.color = "#991b1b";
                posSearchAlert.style.border = "1px solid #fecaca";
            }
            setTimeout(() => {
                if (posSearchAlert) posSearchAlert.style.display = "none";
            }, 3500);
        }

        // -------------------------------------------------------------
        // 1. STEP 1: CUSTOMER NAME REQUIREMENT & AUTOCOMPLETE
        // -------------------------------------------------------------
        function updateCustomerRequirementState() {
            const cname = tempCustomerName.value.trim();
            if (cname.length > 0) {
                // Customer provided -> unlock search!
                posProductSearchInput.disabled = false;
                posProductSearchInput.placeholder = "Search product name or scan barcode...";
                custReqNotice.className = "cust-req-notice unlocked";
                custNoticeIcon.className = "bi bi-check-circle-fill";
                custNoticeText.innerHTML = `<strong>Customer Ready:</strong> <span>${escapeHtml(cname)}</span>. Product search and adding is unlocked below.`;
            } else {
                // Customer empty -> lock search!
                posProductSearchInput.disabled = true;
                posProductSearchInput.placeholder = "🔒 Enter Customer Name above first to search products...";
                posSearchResultsContainer.style.display = 'none';
                custReqNotice.className = "cust-req-notice locked";
                custNoticeIcon.className = "bi bi-shield-lock-fill";
                custNoticeText.innerHTML = `<strong>Customer Name is required first:</strong> Please enter or select a customer name above to unlock product search and start adding items.`;
            }
            recalculateSummary();
        }

        tempCustomerName.addEventListener('input', function() {
            updateCustomerRequirementState();

            const query = this.value.trim().toLowerCase();
            if (query.length === 0) {
                customerSuggestions.style.display = 'none';
                return;
            }

            const matches = customersList.filter(c => 
                c.name.toLowerCase().includes(query) || 
                (c.phone && c.phone.includes(query))
            ).slice(0, 8);

            if (matches.length === 0) {
                customerSuggestions.innerHTML = `<div class="suggestion-item" style="color: #64748b; font-style: italic;">Press Enter to use customer "${escapeHtml(this.value)}"</div>`;
                customerSuggestions.style.display = 'block';
                return;
            }

            let html = '';
            matches.forEach(c => {
                html += `
                    <div class="suggestion-item" onclick="selectCustomer('${c.name.replace(/'/g, "\\'")}', '${c.phone ? c.phone.replace(/'/g, "\\'") : ''}')">
                        <div><strong>${escapeHtml(c.name)}</strong></div>
                        <div class="suggestion-meta">${c.phone ? 'Phone: ' + escapeHtml(c.phone) : 'Existing Customer'}</div>
                    </div>
                `;
            });

            customerSuggestions.innerHTML = html;
            customerSuggestions.style.display = 'block';
        });

        function selectCustomer(name, phone) {
            tempCustomerName.value = name;
            if (phone && phone !== 'null') {
                tempCustomerPhone.value = phone;
            }
            customerSuggestions.style.display = 'none';
            updateCustomerRequirementState();
            posProductSearchInput.focus();
        }

        // Close suggestions on click outside
        document.addEventListener('click', function(e) {
            if (!tempCustomerName.contains(e.target) && !customerSuggestions.contains(e.target)) {
                customerSuggestions.style.display = 'none';
            }
            if (!posProductSearchInput.contains(e.target) && !posSearchResultsContainer.contains(e.target)) {
                posSearchResultsContainer.style.display = 'none';
            }
        });

        // -------------------------------------------------------------
        // 2. STEP 2: SEARCH PRODUCTS (LIKE current_sale.php)
        // -------------------------------------------------------------
        function performLiveSearch() {
            const query = posProductSearchInput.value.trim();

            if (posClearSearchBtn) {
                posClearSearchBtn.style.display = query.length > 0 ? "inline-block" : "none";
            }

            if (!query) {
                posSearchResultsContainer.style.display = "none";
                posSearchResultsGrid.innerHTML = "";
                return;
            }

            fetch("search_products.php?q=" + encodeURIComponent(query))
                .then(res => res.json())
                .then(products => {
                    if (!posSearchResultsGrid || !posSearchResultsContainer) return;

                    if (!Array.isArray(products) || products.length === 0) {
                        posSearchResultsGrid.innerHTML = `
                            <div style="grid-column: 1 / -1; padding: 1.5rem; text-align: center; color: #64748b;">
                                <div style="font-size: 1.75rem; margin-bottom: 4px;">🔍</div>
                                <strong>No products found matching "${escapeHtml(query)}"</strong>
                                <p style="font-size: 0.8rem; margin: 4px 0 0 0;">Check spelling or try barcode</p>
                            </div>
                        `;
                        posSearchResultsContainer.style.display = "block";
                        return;
                    }

                    let resultsHtml = "";
                    products.forEach(p => {
                        const isOut = (p.quantity <= 0);
                        const isLow = (p.quantity > 0 && p.quantity <= 5);
                        const stockClass = isOut ? 'stock-out' : (isLow ? 'stock-low' : 'stock-in');
                        const stockText = isOut ? 'Out of Stock (0)' : (isLow ? `Low Stock (${p.quantity})` : `In Stock (${p.quantity})`);

                        resultsHtml += `
                            <div class="search-item-card ${isOut ? 'is-out-of-stock' : ''}" 
                                 onclick='addProductToBill(${JSON.stringify(p)})'>
                                <div class="search-item-info">
                                    <div class="search-item-thumb">
                                        ${p.image ? `<img src="${escapeHtml(p.image)}" alt="${escapeHtml(p.name)}">` : `📦`}
                                    </div>
                                    <div class="search-item-details">
                                        <div class="search-item-name">${escapeHtml(p.name)}</div>
                                        <div class="search-item-meta">
                                            ${p.barcode ? `<span class="search-item-barcode">📟 ${escapeHtml(p.barcode)}</span>` : ''}
                                            <span class="search-item-stock ${stockClass}">● ${stockText}</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="search-item-right">
                                    <div class="search-item-price">${formatPKR(p.sale_price)}</div>
                                    <div style="font-size: 0.75rem; color: #0284c7; font-weight: 700; margin-top: 2px;">
                                        + Add to Bill
                                    </div>
                                </div>
                            </div>
                        `;
                    });

                    posSearchResultsGrid.innerHTML = resultsHtml;
                    posSearchResultsContainer.style.display = "block";
                })
                .catch(err => {
                    console.error("Product search error:", err);
                });
        }

        posProductSearchInput.addEventListener("input", function () {
            clearTimeout(searchDebounceTimer);
            searchDebounceTimer = setTimeout(performLiveSearch, 180);
        });

        posProductSearchInput.addEventListener("keydown", function (e) {
            if (e.key === "Enter") {
                e.preventDefault();
                const rawQuery = this.value.trim();
                if (!rawQuery) return;

                fetch("search_products.php?q=" + encodeURIComponent(rawQuery))
                    .then(res => res.json())
                    .then(products => {
                        if (Array.isArray(products) && products.length > 0) {
                            const exact = products.find(p => p.barcode && p.barcode.toLowerCase() === rawQuery.toLowerCase()) || products[0];
                            addProductToBill(exact);
                        } else {
                            showPosAlert(`❌ No product found for barcode / search "${rawQuery}".`, false);
                        }
                    })
                    .catch(err => console.error(err));
            }
        });

        if (posClearSearchBtn) {
            posClearSearchBtn.addEventListener("click", function () {
                posProductSearchInput.value = "";
                posSearchResultsContainer.style.display = "none";
                this.style.display = "none";
                posProductSearchInput.focus();
            });
        }

        // -------------------------------------------------------------
        // 3. STEP 3: CURRENT SALE ITEMS (MANAGEMENT & RENDERING)
        // -------------------------------------------------------------
        function addProductToBill(product) {
            if (!product) return;

            // Ensure customer name is filled
            const cname = tempCustomerName.value.trim();
            if (!cname) {
                alert("Please enter Customer Name first before adding products.");
                tempCustomerName.focus();
                return;
            }

            const id = parseInt(product.id, 10);
            const name = product.name;
            const barcode = product.barcode || '';
            const price = parseFloat(product.sale_price) || 0;
            const stock = parseInt(product.quantity, 10) || 0;

            const existing = tempCart.find(i => i.id === id);
            if (existing) {
                existing.qty += 1;
                showPosAlert(`✅ Increased "${name}" quantity to ${existing.qty}.`, true);
            } else {
                tempCart.push({
                    id: id,
                    name: name,
                    barcode: barcode,
                    price: price,
                    current_stock: stock,
                    qty: 1,
                    notes: ''
                });
                showPosAlert(`✅ Added "${name}" to Temporary Bill items.`, true);
            }

            renderTempTable();

            posProductSearchInput.value = "";
            posSearchResultsContainer.style.display = "none";
            if (posClearSearchBtn) posClearSearchBtn.style.display = "none";
            posProductSearchInput.focus();
        }

        function renderTempTable() {
            if (!posTableBody) return;

            if (tempCart.length === 0) {
                posTableBody.innerHTML = `
                    <tr id="emptyPosRow">
                        <td colspan="6" style="text-align: center; padding: 3rem 1rem; color: #64748b;">
                            <div style="font-size: 2.5rem; margin-bottom: 8px;">🛒</div>
                            <h4 style="color: #FFFFFF; font-weight: 700; margin-bottom: 4px;">No products added to temporary bill</h4>
                            <p style="font-size: 0.875rem; margin: 0;">Enter Customer Name above and search products to add them to this temporary bill.</p>
                        </td>
                    </tr>
                `;
                if (posItemCountBadge) posItemCountBadge.textContent = "0 items";
                if (btnClearCurrentSale) btnClearCurrentSale.style.display = "none";
                recalculateSummary();
                return;
            }

            let totalUnits = 0;
            let rowsHtml = "";

            tempCart.forEach((item, index) => {
                const lineTotal = item.price * item.qty;
                totalUnits += item.qty;

                rowsHtml += `
                    <tr data-id="${item.id}">
                        <td>
                            <strong style="color: #FFFFFF; font-size: 0.95rem;">${escapeHtml(item.name)}</strong>
                            <div style="font-size: 0.775rem; color: #64748b;">
                                Available Stock: <span style="font-weight: 700; color: ${item.current_stock <= 3 ? '#dc2626' : '#059669'};">${item.current_stock} units</span>
                            </div>
                        </td>
                        <td>
                            <span style="font-family: monospace; font-weight: 700; background: #f8fafc; padding: 2px 6px; border-radius: 4px; font-size: 0.825rem; color: #FFFFFF;">
                                ${escapeHtml(item.barcode || 'N/A')}
                            </span>
                        </td>
                        <td style="text-align: right;">
                            <input 
                                type="number" 
                                step="0.01" 
                                min="0" 
                                class="item-price-input" 
                                data-id="${item.id}" 
                                value="${item.price.toFixed(2)}"
                                style="width: 100px; text-align: right; padding: 4px 8px; border: 1px solid #e2e8f0; border-radius: 6px; font-weight: 700; color: #0284c7;"
                            >
                        </td>
                        <td style="text-align: center;">
                            <div class="qty-control-group">
                                <button type="button" class="qty-step-btn btn-qty-minus" data-id="${item.id}">−</button>
                                <input 
                                    type="number" 
                                    class="pos-qty-input" 
                                    data-id="${item.id}" 
                                    min="1" 
                                    value="${item.qty}"
                                >
                                <button type="button" class="qty-step-btn btn-qty-plus" data-id="${item.id}">+</button>
                            </div>
                        </td>
                        <td style="text-align: right; font-weight: 800; color: #059669; font-size: 1rem;">
                            ${formatPKR(lineTotal)}
                        </td>
                        <td style="text-align: center;">
                            <button type="button" class="btn-pos-remove" data-id="${item.id}">
                                Remove
                            </button>
                        </td>
                    </tr>
                `;
            });

            posTableBody.innerHTML = rowsHtml;
            if (posItemCountBadge) posItemCountBadge.textContent = totalUnits + " unit" + (totalUnits === 1 ? "" : "s") + " (" + tempCart.length + " item" + (tempCart.length === 1 ? "" : "s") + ")";
            if (btnClearCurrentSale) btnClearCurrentSale.style.display = "inline-block";

            attachTableEvents();
            recalculateSummary();
        }

        function attachTableEvents() {
            // Minus button
            document.querySelectorAll(".btn-qty-minus").forEach(btn => {
                btn.addEventListener("click", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    const item = tempCart.find(i => i.id === id);
                    if (item) {
                        if (item.qty > 1) {
                            item.qty -= 1;
                            renderTempTable();
                        } else {
                            if (confirm(`Remove "${item.name}" from temporary bill?`)) {
                                tempCart = tempCart.filter(i => i.id !== id);
                                renderTempTable();
                            }
                        }
                    }
                });
            });

            // Plus button
            document.querySelectorAll(".btn-qty-plus").forEach(btn => {
                btn.addEventListener("click", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    const item = tempCart.find(i => i.id === id);
                    if (item) {
                        item.qty += 1;
                        renderTempTable();
                    }
                });
            });

            // Quantity input
            document.querySelectorAll(".pos-qty-input").forEach(input => {
                input.addEventListener("change", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    let newQty = parseInt(this.value, 10);
                    const item = tempCart.find(i => i.id === id);
                    if (item) {
                        if (isNaN(newQty) || newQty < 1) newQty = 1;
                        item.qty = newQty;
                        renderTempTable();
                    }
                });
            });

            // Price input
            document.querySelectorAll(".item-price-input").forEach(input => {
                input.addEventListener("change", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    let newPrice = parseFloat(this.value);
                    const item = tempCart.find(i => i.id === id);
                    if (item) {
                        if (isNaN(newPrice) || newPrice < 0) newPrice = 0;
                        item.price = newPrice;
                        renderTempTable();
                    }
                });
            });

            // Remove button
            document.querySelectorAll(".btn-pos-remove").forEach(btn => {
                btn.addEventListener("click", function () {
                    const id = parseInt(this.getAttribute("data-id"), 10);
                    tempCart = tempCart.filter(i => i.id !== id);
                    renderTempTable();
                });
            });
        }

        // Clear Table button
        if (btnClearCurrentSale) {
            btnClearCurrentSale.addEventListener("click", function () {
                if (confirm("Clear all items from this temporary bill?")) {
                    tempCart = [];
                    renderTempTable();
                }
            });
        }

        // -------------------------------------------------------------
        // 4. SUMMARY & FORM SUBMISSION
        // -------------------------------------------------------------
        function recalculateSummary() {
            let totalUnits = 0;
            let grandTotal = 0;

            tempCart.forEach(it => {
                totalUnits += it.qty;
                grandTotal += (it.price * it.qty);
            });

            if (summaryProductsCount) summaryProductsCount.textContent = tempCart.length + " item" + (tempCart.length === 1 ? "" : "s");
            if (summaryTotalUnits) summaryTotalUnits.textContent = totalUnits + " unit" + (totalUnits === 1 ? "" : "s");
            if (summaryGrandTotal) summaryGrandTotal.textContent = formatPKR(grandTotal);

            const hasCustomer = tempCustomerName.value.trim().length > 0;
            const hasItems = tempCart.length > 0;

            if (btnSubmitTempBill) {
                btnSubmitTempBill.disabled = !(hasCustomer && hasItems);
            }
        }

        tempBillForm.addEventListener("submit", function (e) {
            const cname = tempCustomerName.value.trim();
            if (!cname) {
                alert("Please enter Customer Name first.");
                tempCustomerName.focus();
                e.preventDefault();
                return;
            }

            if (tempCart.length === 0) {
                alert("Please add at least one product to the Current Sale Items list.");
                posProductSearchInput.focus();
                e.preventDefault();
                return;
            }

            formCustomerName.value = cname;
            formCustomerPhone.value = tempCustomerPhone.value.trim();
            formNotes.value = tempNotes.value.trim();
            formItemsJson.value = JSON.stringify(tempCart);
        });

        // -------------------------------------------------------------
        // 5. UPDATE MODE (CHANGE 2)
        // -------------------------------------------------------------
        function loadBillForUpdate(cb) {
            tempBillAction.value = 'update_temp_bill';
            originalCustomerNameInput.value = cb.customer_name;
            tempCustomerName.value = cb.customer_name;
            tempCustomerPhone.value = cb.customer_phone || '';
            tempNotes.value = (cb.items[0] && cb.items[0].notes) ? cb.items[0].notes : '';

            formCardTitle.textContent = 'Update Temporary Bill (Editing: ' + cb.customer_name + ')';
            formCardBadge.textContent = 'Editing Mode';
            formCardBadge.style.background = '#fef3c7';
            formCardBadge.style.color = '#b45309';

            btnSubmitText.textContent = 'Update Temporary Bill';
            btnSubmitIcon.className = 'bi bi-check-circle-fill';
            btnCancelEdit.style.display = 'inline-block';

            // Load items into tempCart
            tempCart = cb.items.map(it => ({
                id: it.product_id,
                name: it.product_name,
                barcode: it.product_barcode || '',
                price: parseFloat(it.product_price),
                current_stock: parseInt(it.current_stock) || 0,
                qty: parseInt(it.quantity),
                notes: it.notes || ''
            }));

            updateCustomerRequirementState();
            renderTempTable();

            // Smooth scroll to create card
            document.getElementById('createTempBillCard').scrollIntoView({ behavior: 'smooth' });
            showPosAlert(`Loaded ${tempCart.length} products for customer "${cb.customer_name}" into Current Sale Items.`, true);
        }

        function cancelEditMode() {
            tempBillAction.value = 'create_temp_bill';
            originalCustomerNameInput.value = '';
            tempCustomerName.value = '';
            tempCustomerPhone.value = '';
            tempNotes.value = '';

            formCardTitle.textContent = 'Create Temporary Bill';
            formCardBadge.textContent = 'Estimate';
            formCardBadge.style.background = '#e0f2fe';
            formCardBadge.style.color = '#0369a1';

            btnSubmitText.textContent = 'Save Temporary Bill';
            btnSubmitIcon.className = 'bi bi-plus-circle';
            btnCancelEdit.style.display = 'none';

            tempCart = [];
            updateCustomerRequirementState();
            renderTempTable();
        }

        // Direct cancel from Saved Bills row
        function triggerCancelDirect(customerName) {
            document.getElementById('cancelCustomerNameInput').value = customerName;
            document.getElementById('cancelCustomerNameDisplay').textContent = customerName;
            document.getElementById('cancelCustomerModal').style.display = 'flex';
        }

        // -------------------------------------------------------------
        // 6. LIVE TABLE FILTERING (SAVED BILLS)
        // -------------------------------------------------------------
        const billFilterInput = document.getElementById('billFilterInput');
        if (billFilterInput) {
            billFilterInput.addEventListener('input', function() {
                const q = this.value.trim().toLowerCase();
                const rows = document.querySelectorAll('.bill-row-item');
                rows.forEach(row => {
                    const cust = row.getAttribute('data-customer') || '';
                    if (cust.includes(q)) {
                        row.style.display = '';
                    } else {
                        row.style.display = 'none';
                    }
                });
            });
        }

        // -------------------------------------------------------------
        // 7. VIEW BILL MODAL (SHOWS ALL PRODUCTS)
        // -------------------------------------------------------------
        window.activeCustomerBill = null;

        function openViewBillModal(billGroup) {
            window.activeCustomerBill = billGroup;

            document.getElementById('vbCustomerName').textContent = billGroup.customer_name;
            document.getElementById('vbCustomerPhone').textContent = billGroup.customer_phone ? 'Phone: ' + billGroup.customer_phone : '';

            const d = new Date(billGroup.bill_date);
            const dateFormatted = d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + ', ' + d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true });
            document.getElementById('vbBillDate').textContent = dateFormatted;
            document.getElementById('vbValidityBadge').textContent = 'Valid for 10 days (' + Math.max(0, billGroup.days_left) + ' days remaining)';

            const tbody = document.getElementById('vbItemsTableBody');
            let html = '';
            let grandTotal = 0;
            let totalQty = 0;

            billGroup.items.forEach((item, index) => {
                const itemTotal = parseFloat(item.total_amount);
                grandTotal += itemTotal;
                totalQty += parseInt(item.quantity);

                html += `
                    <tr style="border-bottom: 1px solid #f1f5f9;">
                        <td style="padding: 12px 10px; text-align: center; color: #64748b;">${index + 1}</td>
                        <td style="padding: 12px 10px;">
                            <div style="font-weight: 700; color: #FFFFFF;">${escapeHtml(item.product_name)}</div>
                            ${item.notes ? `<div style="font-size: 0.75rem; color: #64748b; font-style: italic; margin-top: 2px;">${escapeHtml(item.notes)}</div>` : ''}
                        </td>
                        <td style="padding: 12px 10px; text-align: right; font-weight: 600; color: #334155;">
                            Rs ${parseFloat(item.product_price).toFixed(2)}
                        </td>
                        <td style="padding: 12px 10px; text-align: center;">
                            <span class="badge" style="background: #f8fafc; color: #FFFFFF; font-weight: 700; padding: 4px 8px; border-radius: 6px;">
                                ${item.quantity}
                            </span>
                        </td>
                        <td style="padding: 12px 10px; text-align: right; font-weight: 800; color: #059669;">
                            Rs ${itemTotal.toFixed(2)}
                        </td>
                    </tr>
                `;
            });

            tbody.innerHTML = html;
            document.getElementById('vbTotalProductsCount').textContent = billGroup.items.length + ' item(s)';
            document.getElementById('vbTotalQty').textContent = totalQty + ' units';
            document.getElementById('vbGrandTotal').textContent = 'Rs ' + grandTotal.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            document.getElementById('viewBillModal').style.display = 'flex';
        }

        function closeViewBillModal() {
            document.getElementById('viewBillModal').style.display = 'none';
        }

        // Cancel action from View Bill Modal
        function triggerCancelFromView() {
            if (!window.activeCustomerBill) return;
            const cname = window.activeCustomerBill.customer_name;
            triggerCancelDirect(cname);
        }

        function closeCancelCustomerModal() {
            document.getElementById('cancelCustomerModal').style.display = 'none';
        }

        // -------------------------------------------------------------
        // 7b. SINGLE PRINT FUNCTION & TRIGGER
        // Ensures exactly ONE print window opens and prevents duplicate triggers
        // -------------------------------------------------------------
        let printWindowRef = null;
        let printLock = false;

        function printTemporaryBill(customerName, event) {
            if (event) {
                if (typeof event.preventDefault === 'function') event.preventDefault();
                if (typeof event.stopPropagation === 'function') event.stopPropagation();
                if (typeof event.stopImmediatePropagation === 'function') event.stopImmediatePropagation();
            }

            // Prevent rapid duplicate clicks / double triggers
            if (printLock) {
                return false;
            }
            printLock = true;
            setTimeout(function() {
                printLock = false;
            }, 1200);

            let cname = customerName;
            if (!cname && window.activeCustomerBill && window.activeCustomerBill.customer_name) {
                cname = window.activeCustomerBill.customer_name;
            }

            if (!cname) {
                return false;
            }

            const printUrl = 'print_temporary_bill.php?customer=' + encodeURIComponent(cname);

            // Open or reuse exactly ONE dedicated print window
            if (printWindowRef && !printWindowRef.closed) {
                printWindowRef.location.href = printUrl;
                printWindowRef.focus();
            } else {
                printWindowRef = window.open(printUrl, 'temporary_bill_single_window');
                if (printWindowRef) {
                    printWindowRef.focus();
                }
            }
            return false;
        }

        // Aliases for compatibility
        function triggerPrintFromView(event) {
            return printTemporaryBill('', event);
        }

        function triggerPrintDirect(customerName, event) {
            return printTemporaryBill(customerName, event);
        }

        // -------------------------------------------------------------
        // 8. ACTION: S. PRODUCT (CASH / CREDIT PAYMENT WORKFLOW)
        // -------------------------------------------------------------
        function openSellCustomerModal(customerBill) {
            if (!customerBill) return;
            window.activeSellCustomerBill = customerBill;

            const cname = customerBill.customer_name || '';
            const cphone = customerBill.customer_phone || '';

            // Find customer in customersList for pre-filling address if available
            let caddr = '';
            if (typeof customersList !== 'undefined' && Array.isArray(customersList)) {
                const match = customersList.find(c => 
                    (c.name && cname && c.name.toLowerCase() === cname.toLowerCase()) || 
                    (c.phone && cphone && c.phone === cphone)
                );
                if (match && match.address) {
                    caddr = match.address;
                }
            }

            const origInput = document.getElementById('sellOriginalCustomerNameInput');
            const nameInput = document.getElementById('sellCustomerNameInput');
            const phoneInput = document.getElementById('sellCustomerPhoneInput');
            const addrInput = document.getElementById('sellCustomerAddressInput');
            const nameDisp = document.getElementById('sellCustomerNameDisplay');
            const badgeEl = document.getElementById('sellProductCountBadge');
            const totalQtyEl = document.getElementById('sellTotalQtyDisplay');
            const billTotalEl = document.getElementById('sellBillTotalDisplay');
            const discInput = document.getElementById('sellDiscountInput');

            if (origInput) origInput.value = cname;
            if (nameInput) nameInput.value = cname;
            if (phoneInput) phoneInput.value = cphone;
            if (addrInput) addrInput.value = caddr;
            if (nameDisp) nameDisp.textContent = cname;

            const pCount = customerBill.items ? customerBill.items.length : 0;
            const uCount = customerBill.total_qty || 0;
            const gTotal = parseFloat(customerBill.grand_total) || 0;

            if (badgeEl) badgeEl.textContent = pCount + ' product' + (pCount === 1 ? '' : 's');
            if (totalQtyEl) totalQtyEl.textContent = uCount + ' units';
            if (billTotalEl) billTotalEl.textContent = formatPKR(gTotal);
            if (discInput) discInput.value = '0.00';

            // Reset submit button state
            const btn = document.getElementById('btnConfirmSellSubmit');
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-check2-circle"></i> Complete Sale & Confirm';
            }

            // Close View Bill modal if open
            closeViewBillModal();

            // Default to Cash Sale
            setSellPaymentType('cash');

            // Show Confirm Modal
            document.getElementById('sellCustomerModal').style.display = 'flex';
        }

        function triggerSellFromView() {
            if (!window.activeCustomerBill) return;
            openSellCustomerModal(window.activeCustomerBill);
        }

        function setSellPaymentType(type) {
            const isCredit = (type === 'credit');
            const paymentInput = document.getElementById('sellPaymentTypeInput');
            if (paymentInput) paymentInput.value = isCredit ? 'credit' : 'cash';

            const lblCash = document.getElementById('sellLblCashSale');
            const lblCredit = document.getElementById('sellLblCreditSale');
            const radioCash = document.getElementById('sellRadioCashSale');
            const radioCredit = document.getElementById('sellRadioCreditSale');
            const custReq = document.getElementById('sellCustReq');
            const noticeBanner = document.getElementById('sellCreditNoticeBanner');
            const paidInput = document.getElementById('sellPaidInput');

            if (isCredit) {
                if (radioCredit) radioCredit.checked = true;
                if (lblCredit) {
                    lblCredit.style.background = '#ffffff';
                    lblCredit.style.color = '#dc2626';
                    lblCredit.style.boxShadow = '0 1px 4px rgba(0,0,0,0.1)';
                }
                if (lblCash) {
                    lblCash.style.background = 'transparent';
                    lblCash.style.color = '#64748b';
                    lblCash.style.boxShadow = 'none';
                }
                if (custReq) custReq.style.display = 'inline';
                if (noticeBanner) noticeBanner.style.display = 'block';
                if (paidInput) paidInput.value = '0.00';
            } else {
                if (radioCash) radioCash.checked = true;
                if (lblCash) {
                    lblCash.style.background = '#ffffff';
                    lblCash.style.color = '#059669';
                    lblCash.style.boxShadow = '0 1px 4px rgba(0,0,0,0.1)';
                }
                if (lblCredit) {
                    lblCredit.style.background = 'transparent';
                    lblCredit.style.color = '#64748b';
                    lblCredit.style.boxShadow = 'none';
                }
                if (custReq) custReq.style.display = 'none';
                if (noticeBanner) noticeBanner.style.display = 'none';
            }

            sellRecalculateSummary();
        }

        function sellRecalculateSummary() {
            if (!window.activeSellCustomerBill) return;
            const subTotal = parseFloat(window.activeSellCustomerBill.grand_total) || 0;
            const subTotalEl = document.getElementById('sellSubTotalDisplay');
            if (subTotalEl) subTotalEl.textContent = formatPKR(subTotal);

            const discInput = document.getElementById('sellDiscountInput');
            let discount = discInput ? (parseFloat(discInput.value) || 0) : 0;
            if (discount < 0) {
                discount = 0;
                if (discInput) discInput.value = '0.00';
            }
            if (discount > subTotal) {
                discount = subTotal;
                if (discInput) discInput.value = subTotal.toFixed(2);
            }

            const grandTotal = Math.max(0, subTotal - discount);
            const grandTotalEl = document.getElementById('sellGrandTotalDisplay');
            if (grandTotalEl) grandTotalEl.textContent = formatPKR(grandTotal);

            const isCredit = document.getElementById('sellPaymentTypeInput') && document.getElementById('sellPaymentTypeInput').value === 'credit';
            const paidInput = document.getElementById('sellPaidInput');

            let paidAmount = 0;
            if (!isCredit) {
                paidAmount = grandTotal;
                if (paidInput) paidInput.value = grandTotal.toFixed(2);
            } else {
                paidAmount = paidInput ? (parseFloat(paidInput.value) || 0) : 0;
                if (paidAmount < 0) paidAmount = 0;
            }

            const dueAmount = Math.max(0, grandTotal - paidAmount);
            const dueEl = document.getElementById('sellDueDisplay');
            if (dueEl) {
                dueEl.textContent = formatPKR(dueAmount);
                dueEl.style.color = dueAmount > 0 ? '#dc2626' : '#059669';
            }
        }

        // Attach listeners for Payment selection & calculations
        const sellLblCash = document.getElementById('sellLblCashSale');
        const sellLblCredit = document.getElementById('sellLblCreditSale');
        if (sellLblCash) sellLblCash.addEventListener('click', () => setSellPaymentType('cash'));
        if (sellLblCredit) sellLblCredit.addEventListener('click', () => setSellPaymentType('credit'));

        const sellDiscountInput = document.getElementById('sellDiscountInput');
        if (sellDiscountInput) sellDiscountInput.addEventListener('input', sellRecalculateSummary);

        const sellPaidInput = document.getElementById('sellPaidInput');
        if (sellPaidInput) {
            sellPaidInput.addEventListener('input', function() {
                if (!window.activeSellCustomerBill) return;
                const subTotal = parseFloat(window.activeSellCustomerBill.grand_total) || 0;
                const discount = parseFloat(document.getElementById('sellDiscountInput')?.value) || 0;
                const grandTotal = Math.max(0, subTotal - discount);
                const paid = parseFloat(this.value) || 0;
                const due = Math.max(0, grandTotal - paid);
                const dueEl = document.getElementById('sellDueDisplay');
                if (dueEl) {
                    dueEl.textContent = formatPKR(due);
                    dueEl.style.color = due > 0 ? '#dc2626' : '#059669';
                }
            });
        }

        const sellCustomerNameInput = document.getElementById('sellCustomerNameInput');
        if (sellCustomerNameInput) {
            sellCustomerNameInput.addEventListener('input', function() {
                const val = this.value.trim().toLowerCase();
                const disp = document.getElementById('sellCustomerNameDisplay');
                if (disp && val) disp.textContent = this.value.trim();
                if (typeof customersList !== 'undefined' && Array.isArray(customersList) && val) {
                    const match = customersList.find(c => c.name && c.name.toLowerCase() === val);
                    if (match) {
                        const phoneIn = document.getElementById('sellCustomerPhoneInput');
                        const addrIn = document.getElementById('sellCustomerAddressInput');
                        if (phoneIn && match.phone && !phoneIn.value) phoneIn.value = match.phone;
                        if (addrIn && match.address && !addrIn.value) addrIn.value = match.address;
                    }
                }
            });
        }

        function handleSellSubmit(e) {
            const isCredit = document.getElementById('sellPaymentTypeInput') && document.getElementById('sellPaymentTypeInput').value === 'credit';
            const nameInput = document.getElementById('sellCustomerNameInput');
            const custName = nameInput ? nameInput.value.trim() : '';

            if (isCredit && !custName) {
                alert('Customer Name is required for Credit / Qarz (Khata) sales.');
                if (nameInput) nameInput.focus();
                if (e && e.preventDefault) e.preventDefault();
                return false;
            }

            const btn = document.getElementById('btnConfirmSellSubmit');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span> Processing Sale...';
            }
            return true;
        }

        function closeSellCustomerModal() {
            document.getElementById('sellCustomerModal').style.display = 'none';
        }

        // Close modals on clicking backdrop
        window.onclick = function(e) {
            if (e.target === document.getElementById('viewBillModal')) closeViewBillModal();
            if (e.target === document.getElementById('cancelCustomerModal')) closeCancelCustomerModal();
            if (e.target === document.getElementById('sellCustomerModal')) closeSellCustomerModal();
        };

        // -------------------------------------------------------------
        // 9. AUTO-PRINT TRIGGER AFTER S. PRODUCT
        // -------------------------------------------------------------
        <?php if (!empty($autoprint_customer)): ?>
            (function() {
                const autoUrl = 'print_temporary_bill.php?customer=<?= urlencode($autoprint_customer) ?>&autoprint=1';
                if (printWindowRef && !printWindowRef.closed) {
                    printWindowRef.location.href = autoUrl;
                    printWindowRef.focus();
                } else {
                    printWindowRef = window.open(autoUrl, 'temporary_bill_single_window');
                    if (printWindowRef) {
                        printWindowRef.focus();
                    }
                }
            })();
        <?php endif; ?>
    </script>

</body>
</html>

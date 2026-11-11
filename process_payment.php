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

$customer_id = isset($data['customer_id']) ? (int)$data['customer_id'] : (isset($_POST['customer_id']) ? (int)$_POST['customer_id'] : 0);
$amount = isset($data['amount']) ? (float)$data['amount'] : (isset($_POST['amount']) ? (float)$_POST['amount'] : 0.00);
$payment_date = isset($data['payment_date']) && !empty(trim($data['payment_date'])) ? trim($data['payment_date']) : (isset($_POST['payment_date']) && !empty(trim($_POST['payment_date'])) ? trim($_POST['payment_date']) : date('Y-m-d'));
$note = isset($data['note']) ? trim($data['note']) : (isset($_POST['note']) ? trim($_POST['note']) : null);
$payment_time = date('H:i:s');

if ($customer_id <= 0) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing Customer ID.']);
    exit;
}

if ($amount <= 0) {
    if (ob_get_length()) ob_clean();
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Payment amount must be greater than zero.']);
    exit;
}

try {
    // Begin Database Transaction
    $pdo->beginTransaction();

    // 1. Verify customer exists
    $stmt_cust = $pdo->prepare("SELECT id, name, phone FROM customers WHERE id = :id FOR UPDATE");
    $stmt_cust->execute([':id' => $customer_id]);
    $customer = $stmt_cust->fetch();

    if (!$customer) {
        throw new Exception("Customer record #$customer_id was not found.");
    }

    // 2. Calculate current total credit and total paid to verify due amount
    $stmt_cr = $pdo->prepare("SELECT COALESCE(SUM((quantity - returned_quantity) * sale_price), 0) AS total_credit FROM credit_transactions WHERE customer_id = :cid");
    $stmt_cr->execute([':cid' => $customer_id]);
    $total_credit = (float)$stmt_cr->fetchColumn();

    $stmt_pd = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) AS total_paid FROM credit_payments WHERE customer_id = :cid");
    $stmt_pd->execute([':cid' => $customer_id]);
    $total_paid = (float)$stmt_pd->fetchColumn();

    $current_due = max(0.00, $total_credit - $total_paid);

    if ($amount > $current_due + 0.0001) {
        throw new Exception("Payment amount (Rs " . number_format($amount, 2) . ") exceeds the current due amount (Rs " . number_format($current_due, 2) . ").");
    }

    // 3. Insert payment record into credit_payments table
    $stmt_insert = $pdo->prepare("INSERT INTO credit_payments (
        customer_id, amount, payment_date, payment_time, note
    ) VALUES (
        :customer_id, :amount, :payment_date, :payment_time, :note
    )");
    $stmt_insert->execute([
        ':customer_id'  => $customer_id,
        ':amount'       => $amount,
        ':payment_date' => $payment_date,
        ':payment_time' => $payment_time,
        ':note'         => $note
    ]);

    // 4. Commit transaction
    $pdo->commit();

    // Recalculate customer khata active balance stats
    $new_stats = getCustomerKhataStats($pdo, $customer_id);

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success'        => true,
        'message'        => 'Payment of Rs ' . number_format($amount, 2) . ' recorded successfully for ' . htmlspecialchars($customer['name']) . '.',
        'customer_id'    => $customer_id,
        'customer_name'  => $customer['name'],
        'amount'         => $amount,
        'payment_date'   => date('d-M-Y', strtotime($payment_date)),
        'payment_time'   => date('h:i A', strtotime($payment_time)),
        'total_credit'   => $new_stats['total_credit'],
        'total_paid'     => $new_stats['total_paid'],
        'due_amount'     => $new_stats['due_amount']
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

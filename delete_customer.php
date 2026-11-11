<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

// Accept only POST requests for deletion
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    if (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Invalid request method. POST required.']);
        exit;
    }
    header("Location: customer_credits.php");
    exit;
}

// Retrieve customer ID from POST data or JSON payload
$customer_id = 0;
$input_json = file_get_contents('php://input');
$json_data = json_decode($input_json, true);

if (isset($json_data['customer_id'])) {
    $customer_id = (int)$json_data['customer_id'];
} elseif (isset($_POST['customer_id'])) {
    $customer_id = (int)$_POST['customer_id'];
}

$is_ajax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') 
    || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
    || !empty($json_data);

// Function to handle response either via JSON or redirect
function respond($success, $message, $redirect_param = '') {
    global $is_ajax;
    if ($is_ajax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $success, 'message' => $message]);
        exit;
    }
    header("Location: customer_credits.php" . ($redirect_param ? '?' . $redirect_param : ''));
    exit;
}

if ($customer_id <= 0) {
    respond(false, 'Invalid customer ID provided.', 'error=invalid_customer');
}

try {
    // 1. Verify customer exists
    $stmt_cust = $pdo->prepare("SELECT id, name FROM customers WHERE id = :id");
    $stmt_cust->execute([':id' => $customer_id]);
    $customer = $stmt_cust->fetch();

    if (!$customer) {
        respond(false, 'Customer record was not found.', 'error=not_found');
    }

    // 2. Re-check CURRENT outstanding Due Amount immediately on server
    $stats = getCustomerKhataStats($pdo, $customer_id);
    $due_amount = (float)($stats['due_amount'] ?? 0.00);

    // If customer has any remaining due amount, BLOCK deletion
    if ($due_amount > 0.0001) {
        respond(
            false, 
            'This customer cannot be deleted because they still have an outstanding due amount.', 
            'error=outstanding_due'
        );
    }

    // 3. Due Amount is exactly 0 -> Proceed with permanent deletion inside transaction
    $pdo->beginTransaction();

    // Remove customer's credit transactions (khata items)
    $stmt_del_cr = $pdo->prepare("DELETE FROM credit_transactions WHERE customer_id = :cid");
    $stmt_del_cr->execute([':cid' => $customer_id]);

    // Remove customer's payment records (jama history)
    $stmt_del_pm = $pdo->prepare("DELETE FROM credit_payments WHERE customer_id = :cid");
    $stmt_del_pm->execute([':cid' => $customer_id]);

    // Detach customer ID from historical sales to preserve business reports, revenue, profits, and return references
    $stmt_unlink_sales = $pdo->prepare("UPDATE sales SET customer_id = NULL WHERE customer_id = :cid");
    $stmt_unlink_sales->execute([':cid' => $customer_id]);

    // Permanently remove customer record
    $stmt_del_cust = $pdo->prepare("DELETE FROM customers WHERE id = :id");
    $stmt_del_cust->execute([':id' => $customer_id]);

    $pdo->commit();

    respond(true, 'Customer deleted successfully.', 'msg=deleted');

} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Customer deletion error: " . $e->getMessage());
    respond(false, 'Database error while deleting customer: ' . $e->getMessage(), 'error=db_error');
}

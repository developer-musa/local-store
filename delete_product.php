<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);
if ($id <= 0) {
    header("Location: products.php");
    exit;
}

try {
    // 1. Fetch product to remove its image
    $stmt = $pdo->prepare("SELECT id, name, image FROM products WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $prod = $stmt->fetch();

    if ($prod) {
        if (!empty($prod['image']) && file_exists(__DIR__ . '/uploads/' . $prod['image'])) {
            @unlink(__DIR__ . '/uploads/' . $prod['image']);
        }
        // Delete product
        $stmt_del = $pdo->prepare("DELETE FROM products WHERE id = :id");
        $stmt_del->execute([':id' => $id]);
    }

    $redirect = isset($_GET['from']) && $_GET['from'] === 'dashboard' ? 'dashboard.php?msg=deleted' : 'products.php?msg=deleted';
    header("Location: " . $redirect);
    exit;
} catch (PDOException $e) {
    die("Database Error deleting product: " . $e->getMessage());
}

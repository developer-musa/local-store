<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

$errors = [];
$success_message = "";

// Default values for form inputs
$name = "";
$barcode = "";
$buying_price = "";
$sale_price = "";
$quantity = "";

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // 1. Sanitize & Retrieve Text Inputs
    $name = trim($_POST['name'] ?? '');
    $barcode = trim($_POST['barcode'] ?? '');
    $buying_price = trim($_POST['buying_price'] ?? '');
    $sale_price = trim($_POST['sale_price'] ?? '');
    $quantity = trim($_POST['quantity'] ?? '');

    // 2. Validate Text Fields (Required)
    if (empty($name)) {
        $errors[] = "Product name is required.";
    }

    if (empty($barcode)) {
        $errors[] = "Barcode is required. Please scan or enter product barcode.";
    } else {
        // Check if barcode already exists
        $stmt_check_bc = $pdo->prepare("SELECT id, name FROM products WHERE barcode = :barcode LIMIT 1");
        $stmt_check_bc->execute([':barcode' => $barcode]);
        $existing_prod = $stmt_check_bc->fetch();
        if ($existing_prod) {
            $errors[] = "Barcode '" . htmlspecialchars($barcode) . "' is already used by '" . htmlspecialchars($existing_prod['name']) . "'. Please enter a unique barcode.";
        }
    }

    if ($buying_price === '' || !is_numeric($buying_price) || (float)$buying_price < 0) {
        $errors[] = "Buying price is required and must be a valid number (0 or greater).";
    }

    if ($sale_price === '' || !is_numeric($sale_price) || (float)$sale_price < 0) {
        $errors[] = "Sale price is required and must be a valid number (0 or greater).";
    }

    if ($quantity === '' || !ctype_digit(strval($quantity)) || (int)$quantity < 0) {
        $errors[] = "Quantity is required and must be a valid non-negative integer.";
    }

    // 3. Process Optional Image Upload
    $image_name = null;
    if (isset($_FILES['image']) && $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['image'];

        if ($file['error'] === UPLOAD_ERR_OK) {
            // Check file size limit (5MB)
            $max_size = 5 * 1024 * 1024;
            if ($file['size'] > $max_size) {
                $errors[] = "Image file is too large. Maximum allowed size is 5MB.";
            }

            // Check file extension
            $file_info = pathinfo($file['name']);
            $extension = strtolower($file_info['extension'] ?? '');
            $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp'];

            if (!in_array($extension, $allowed_extensions)) {
                $errors[] = "Invalid image format. Allowed formats: JPG, JPEG, PNG, WEBP.";
            } else {
                // Verify that the file is an authentic image
                $check_image = @getimagesize($file['tmp_name']);
                if ($check_image === false) {
                    $errors[] = "Uploaded file is not a valid image.";
                } else {
                    $allowed_mimes = ['image/jpeg', 'image/pjpeg', 'image/png', 'image/x-png', 'image/webp'];
                    if (!in_array($check_image['mime'], $allowed_mimes)) {
                        $errors[] = "Invalid image MIME type.";
                    }
                }
            }

            // If valid, save image to uploads directory
            if (empty($errors)) {
                $image_name = time() . '_' . bin2hex(random_bytes(6)) . '.' . $extension;
                $target_path = __DIR__ . '/uploads/' . $image_name;

                if (!move_uploaded_file($file['tmp_name'], $target_path)) {
                    $errors[] = "Failed to save uploaded image.";
                    $image_name = null;
                }
            }
        } elseif ($file['error'] !== UPLOAD_ERR_NO_FILE) {
            $errors[] = "An error occurred during image upload (Error code: " . (int)$file['error'] . ").";
        }
    }

    // 4. Save Product into Database using Prepared Statement
    if (empty($errors)) {
        try {
            $sql = "INSERT INTO products (name, barcode, buying_price, sale_price, image, quantity, created_at) 
                    VALUES (:name, :barcode, :buying_price, :sale_price, :image, :quantity, NOW())";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':name'         => $name,
                ':barcode'      => $barcode,
                ':buying_price' => (float)$buying_price,
                ':sale_price'   => (float)$sale_price,
                ':image'        => $image_name, // can be filename or null
                ':quantity'     => (int)$quantity
            ]);

            // Redirect to dashboard with success message
            header("Location: dashboard.php?msg=added");
            exit;
        } catch (PDOException $e) {
            if ($e->getCode() == 23000 || strpos($e->getMessage(), 'Duplicate entry') !== false) {
                $errors[] = "Barcode '" . htmlspecialchars($barcode) . "' is already used by another product. Please use a unique barcode.";
            } else {
                $errors[] = "Database Error: " . $e->getMessage();
            }
            // If DB insertion fails, clean up uploaded image if exists
            if ($image_name && file_exists(__DIR__ . '/uploads/' . $image_name)) {
                @unlink(__DIR__ . '/uploads/' . $image_name);
            }
        }
    }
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
    <title>Add Product - Irshad Super Store</title>
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
</head>
<body>

    <!-- Navigation Bar -->
    <header class="navbar">
        <div class="nav-container">
            <a href="dashboard.php" class="brand-logo">
                <div class="logo-icon">IS</div>
                <h1>Irshad Super Store</h1>
            </a>
            <nav class="nav-links">
                <a href="dashboard.php" class="nav-link">Dashboard</a>
                <a href="current_sale.php" class="nav-link">Current Sale</a>
                <a href="products.php" class="nav-link">Products</a>
                <a href="today_sales.php" class="nav-link">Today Sales</a>
                <a href="weekly_sales.php" class="nav-link">Weekly Sales</a>
                <a href="customer_credits.php" class="nav-link">Customer Khata</a>
                <a href="settings.php" class="nav-link"><i class="bi bi-gear"></i> Settings</a>
                <a href="add_product.php" class="btn-primary active">+ Add Product</a>
                <a href="logout.php" class="nav-link" style="color: #ef4444; font-weight: 700;">Logout</a>
            </nav>
        </div>
    </header>

    <!-- Main Container -->
    <main class="container">
        <div class="form-container">
            <div class="page-header">
                <div>
                    <h2 class="page-title">Add New Product</h2>
                    <p class="page-subtitle">Fill in the details below to add an item to Irshad Super Store inventory</p>
                </div>
                <div style="display: flex; gap: 8px;">
                    <a href="dashboard.php" class="btn-secondary">&larr; Return to Dashboard</a>
                </div>
            </div>

            <!-- Error Messages Alert -->
            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <div>
                        <strong>Please resolve the following issues:</strong>
                        <ul style="margin-top: 6px; margin-left: 20px; font-size: 0.9rem;">
                            <?php foreach ($errors as $error): ?>
                                <li><?= htmlspecialchars($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <button type="button" class="alert-close">&times;</button>
                </div>
            <?php endif; ?>

            <!-- Add Product Form Card -->
            <div class="card">
                <div class="form-body">
                    <form id="productForm" action="add_product.php" method="POST" enctype="multipart/form-data" novalidate>
                        
                        <!-- Product Name (Required) -->
                        <div class="form-group">
                            <label class="form-label" for="name">
                                Product Name <span class="required">*</span>
                            </label>
                            <input 
                                type="text" 
                                id="name" 
                                name="name" 
                                class="form-control" 
                                placeholder="e.g. Basmati Rice 5kg" 
                                value="<?= htmlspecialchars($name) ?>" 
                                required
                            >
                        </div>

                        <!-- Barcode (Required) -->
                        <div class="form-group">
                            <label class="form-label" for="barcode">
                                Barcode <span class="required">*</span>
                            </label>
                            <input 
                                type="text" 
                                id="barcode" 
                                name="barcode" 
                                class="form-control" 
                                placeholder="Scan or enter product barcode" 
                                value="<?= htmlspecialchars($barcode) ?>" 
                                autocomplete="off"
                                required
                            >
                            <small style="color: #64748b; font-size: 0.8rem; margin-top: 4px; display: block;">
                                Scan with a USB barcode scanner or enter barcode manually. Must be unique.
                            </small>
                        </div>

                        <!-- Buying & Sale Prices (Required, PKR) -->
                        <div class="form-row">
                            <div class="form-group">
                                <label class="form-label" for="buying_price">
                                    Buying Price (PKR) <span class="required">*</span>
                                </label>
                                <input 
                                    type="number" 
                                    step="0.01" 
                                    min="0" 
                                    id="buying_price" 
                                    name="buying_price" 
                                    class="form-control" 
                                    placeholder="0.00" 
                                    value="<?= htmlspecialchars($buying_price) ?>" 
                                    required
                                >
                            </div>

                            <div class="form-group">
                                <label class="form-label" for="sale_price">
                                    Sale Price (PKR) <span class="required">*</span>
                                </label>
                                <input 
                                    type="number" 
                                    step="0.01" 
                                    min="0" 
                                    id="sale_price" 
                                    name="sale_price" 
                                    class="form-control" 
                                    placeholder="0.00" 
                                    value="<?= htmlspecialchars($sale_price) ?>" 
                                    required
                                >
                            </div>
                        </div>

                        <!-- Quantity (Required) -->
                        <div class="form-group">
                            <label class="form-label" for="quantity">
                                Quantity (Stock Count) <span class="required">*</span>
                            </label>
                            <input 
                                type="number" 
                                min="0" 
                                step="1"
                                id="quantity" 
                                name="quantity" 
                                class="form-control" 
                                placeholder="e.g. 25" 
                                value="<?= htmlspecialchars($quantity) ?>" 
                                required
                            >
                        </div>

                        <!-- Product Image (Optional) -->
                        <div class="form-group">
                            <label class="form-label" for="product_image">
                                Product Image <span style="font-size: 0.8rem; font-weight: normal; color: var(--text-muted);">(Optional)</span>
                            </label>
                            <div class="file-upload-box" id="fileUploadBox" onclick="document.getElementById('product_image').click();">
                                <p style="font-weight: 600; color: #334155;">Click to choose product image (optional)</p>
                                <p style="font-size: 0.8rem; color: #64748b; margin-top: 4px;">Supports JPG, JPEG, PNG, WEBP (Max 5MB)</p>
                                <input 
                                    type="file" 
                                    id="product_image" 
                                    name="image" 
                                    accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" 
                                    style="display: none;"
                                >
                            </div>
                            
                            <div id="imagePreviewWrapper" class="image-preview-wrapper">
                                <p style="font-size: 0.825rem; color: #64748b; font-weight: 500; margin-bottom: 6px;">Selected Image Preview:</p>
                                <img id="imagePreview" src="#" alt="Product Preview">
                                <div style="margin-top: 6px;">
                                    <span id="fileNameDisplay" style="font-size: 0.75rem; color: #64748b;"></span>
                                    <button type="button" id="removeImageBtn" style="margin-left: 8px; font-size: 0.75rem; color: #ef4444; background: none; border: none; cursor: pointer; text-decoration: underline;">Remove Image</button>
                                </div>
                            </div>
                        </div>

                        <!-- Form Actions -->
                        <div class="form-actions">
                            <a href="dashboard.php" class="btn-secondary">Cancel</a>
                            <button type="submit" class="btn-primary" id="submitBtn">Add Product</button>
                        </div>

                    </form>
                </div>
            </div>
        </div>
    </main>

    <script src="script.js?v=<?= time() ?>"></script>
</body>
</html>

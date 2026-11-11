<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$db_error = "";
$products = [];
$total_products = 0;
$total_quantity = 0;
$total_inventory_value = 0.00;

try {
    // 1. Calculate overall inventory stats
    $stats_stmt = $pdo->query("SELECT 
        COUNT(id) AS total_products, 
        COALESCE(SUM(quantity), 0) AS total_quantity, 
        COALESCE(SUM(buying_price * quantity), 0.00) AS total_inventory_value 
        FROM products");
    $stats = $stats_stmt->fetch();
    $total_products = (int)($stats['total_products'] ?? 0);
    $total_quantity = (int)($stats['total_quantity'] ?? 0);
    $total_inventory_value = (float)($stats['total_inventory_value'] ?? 0.00);

    // 2. Filter products query by Name or Barcode
    $where_sql = "";
    $params = [];
    if ($search !== '') {
        $where_sql = "WHERE (name LIKE :search OR barcode LIKE :search)";
        $params[':search'] = "%" . $search . "%";
    }

    $stmt = $pdo->prepare("SELECT id, name, barcode, buying_price, sale_price, image, quantity, created_at 
                           FROM products 
                           $where_sql 
                           ORDER BY id DESC");
    $stmt->execute($params);
    $products = $stmt->fetchAll();

} catch (PDOException $e) {
    $db_error = "Database Query Error: " . $e->getMessage();
}

$msg = isset($_GET['msg']) ? $_GET['msg'] : '';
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
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">
    <style>
        .barcode-badge {
            background-color: #f8fafc;
            color: #FFFFFF;
            font-family: 'Courier New', Courier, monospace;
            font-weight: 700;
            font-size: 0.875rem;
            padding: 4px 8px;
            border-radius: 6px;
            border: 1px solid #e2e8f0;
            letter-spacing: 0.05em;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .table-products th {
            background-color: #f8fafc;
            color: #64748b;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.05em;
            padding: 12px 16px;
            border-bottom: 2px solid #e2e8f0;
            white-space: nowrap;
        }
        .table-products td {
            padding: 14px 16px;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
            color: #FFFFFF;
            font-size: 0.9rem;
        }
        .table-products tbody tr:hover {
            background-color: #f8fafc;
        }
    </style>
</head>
<body>
<?php
/**
 * Global Navigation Bar Component
 * Abbas Wholesale / Irshad Super Store
 * Displays navigation links, user profile details, role badge, and secure logout.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!function_exists('getSetting')) {
    if (file_exists(__DIR__ . '/settings_helper.php')) {
        require_once __DIR__ . '/settings_helper.php';
    }
}

$current_page = basename($_SERVER['PHP_SELF'] ?? '');
$brand_title  = function_exists('getSetting') ? getSetting('business_name', 'Abbas Wholesale') : 'Abbas Wholesale';

// User session details
$is_logged_in = isset($_SESSION['user_id']);
$user_name    = $_SESSION['user_fullname'] ?? $_SESSION['user_username'] ?? 'Administrator';
$user_uname   = $_SESSION['user_username'] ?? 'admin';
$user_role    = ucfirst($_SESSION['user_role'] ?? 'Admin');
$is_admin     = strtolower($_SESSION['user_role'] ?? 'admin') === 'admin';
?>
<!-- Top Navigation Bar -->
<header class="navbar">
    <div class="nav-container" style="max-width: 1400px;">
        <a href="dashboard.php" class="brand-logo">
            <div class="logo-icon">IS</div>
            <h1><?= htmlspecialchars($brand_title) ?></h1>
        </a>
        <nav class="nav-links" style="flex-wrap: wrap;">
            <a href="dashboard.php" class="nav-link <?= $current_page === 'dashboard.php' ? 'active' : '' ?>">Dashboard</a>
            <a href="current_sale.php" class="nav-link <?= $current_page === 'current_sale.php' ? 'active' : '' ?>">Current Sale</a>
            <a href="products.php" class="nav-link <?= $current_page === 'products.php' ? 'active' : '' ?>">Products</a>
            <a href="today_sales.php" class="nav-link <?= $current_page === 'today_sales.php' ? 'active' : '' ?>">Today Sales</a>
            <a href="weekly_sales.php" class="nav-link <?= $current_page === 'weekly_sales.php' ? 'active' : '' ?>">Weekly Sales</a>
            <a href="monthly_sales.php" class="nav-link <?= $current_page === 'monthly_sales.php' ? 'active' : '' ?>"><i class="bi bi-calendar-month"></i> Monthly Sale Record</a>
            <a href="edit_bill.php" class="nav-link <?= $current_page === 'edit_bill.php' ? 'active' : '' ?>"><i class="bi bi-receipt-cutoff"></i> Edit Bill</a>
            <a href="customer_credits.php" class="nav-link <?= in_array($current_page, ['customer_credits.php', 'customer_khata.php']) ? 'active' : '' ?>">Customer Khata</a>
            <a href="customer_sale_return.php" class="nav-link <?= in_array($current_page, ['customer_sale_return.php', 'print_customer_return.php']) ? 'active' : '' ?>"><i class="bi bi-arrow-return-left"></i> Customer Return</a>
            <a href="temporary_bills.php" class="nav-link <?= in_array($current_page, ['temporary_bills.php', 'print_temporary_bill.php']) ? 'active' : '' ?>"><i class="bi bi-file-earmark-text"></i> Temporary Bill</a>
            <a href="wholesale_khata.php" class="nav-link <?= in_array($current_page, ['wholesale_khata.php', 'supplier_khata.php']) ? 'active' : '' ?>"><i class="bi bi-truck"></i> Wholesale Khata</a>
            <a href="zakat.php" class="nav-link <?= $current_page === 'zakat.php' ? 'active' : '' ?>"><i class="bi bi-moon-stars"></i> Zakat (زکوٰۃ)</a>
            
            <?php if ($is_admin): ?>
                <a href="settings.php" class="nav-link <?= $current_page === 'settings.php' ? 'active' : '' ?>"><i class="bi bi-gear"></i> Settings</a>
            <?php endif; ?>

            <?php if ($is_logged_in): ?>
                <a href="logout.php" class="nav-link text-danger d-inline-flex align-items-center gap-1 fw-bold" title="Logout from system" style="margin-left: 2px;">
                    <i class="bi bi-box-arrow-right"></i> Logout
                </a>
            <?php endif; ?>
        </nav>
    </div>
</header>


    <!-- Main Content Container -->
    <main class="container py-4">

        <!-- Notification Alerts -->
        <?php if ($msg === 'added'): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i> Product was successfully added to inventory!
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif ($msg === 'updated'): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bi bi-check-circle-fill me-2"></i> Product was successfully updated!
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php elseif ($msg === 'deleted'): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <i class="bi bi-trash-fill me-2"></i> Product was successfully deleted!
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <?php if (!empty($db_error)): ?>
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-2"></i> <?= htmlspecialchars($db_error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <!-- Page Header -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-3">
            <div>
                <div class="d-flex align-items-center gap-2 mb-1">
                    <h2 class="page-title mb-0">Products Inventory & Barcodes</h2>
                    <span class="badge bg-primary px-3 py-2 rounded-pill" style="font-size: 0.85rem;">
                        <i class="bi bi-upc-scan me-1"></i> Barcode Enabled
                    </span>
                </div>
                <p class="text-muted mb-0" style="font-size: 0.9rem;">
                    Manage items, barcodes, prices, stock counts, and edit product records
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="add_product.php" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-plus-circle"></i> Add New Product
                </a>
                <a href="current_sale.php" class="btn btn-success btn-sm d-inline-flex align-items-center gap-1">
                    <i class="bi bi-cart-plus"></i> Go to Current Sale
                </a>
            </div>
        </div>

        <!-- Metric Cards -->
        <div class="row g-3 mb-4">
            <div class="col-12 col-sm-4">
                <div class="stat-card h-100">
                    <div class="stat-icon blue">📦</div>
                    <div class="stat-info">
                        <div class="stat-label">Total Products</div>
                        <div class="stat-value"><?= number_format($total_products) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-sm-4">
                <div class="stat-card h-100">
                    <div class="stat-icon green">📊</div>
                    <div class="stat-info">
                        <div class="stat-label">Total Stock Units</div>
                        <div class="stat-value"><?= number_format($total_quantity) ?></div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-sm-4">
                <div class="stat-card h-100">
                    <div class="stat-icon amber">💰</div>
                    <div class="stat-info">
                        <div class="stat-label">Inventory Value</div>
                        <div class="stat-value">Rs <?= number_format($total_inventory_value, 2) ?></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Products Table Card -->
        <div class="card shadow-sm border-0" style="border-radius: 12px; overflow: hidden;">
            <div class="card-header bg-white py-3 px-4 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h5 class="mb-0 fw-bold text-dark d-flex align-items-center gap-2">
                        <i class="bi bi-boxes text-primary"></i> Product Catalog
                    </h5>
                    <span class="text-muted small">
                        Showing <?= count($products) ?> product(s) in catalog
                    </span>
                </div>

                <!-- Product & Barcode Search Form -->
                <form method="GET" action="products.php" class="d-flex align-items-center gap-2 flex-grow-1 flex-sm-grow-0" style="max-width: 420px; width: 100%;">
                    <div class="input-group">
                        <span class="input-group-text bg-light border-end-0 text-muted">
                            <i class="bi bi-upc-scan"></i>
                        </span>
                        <input 
                            type="text" 
                            name="search" 
                            class="form-control border-start-0 ps-0" 
                            placeholder="Search by name or barcode..." 
                            value="<?= htmlspecialchars($search) ?>"
                            autocomplete="off"
                            autofocus
                        >
                        <?php if ($search !== ''): ?>
                            <a href="products.php" class="btn btn-outline-secondary" title="Clear Search">
                                <i class="bi bi-x-lg"></i>
                            </a>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary">
                            Search
                        </button>
                    </div>
                </form>
            </div>

            <!-- Table Body -->
            <div class="table-responsive">
                <table class="table table-products table-hover mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Product Name</th>
                            <th scope="col">Barcode</th>
                            <th scope="col" class="text-end">Buying Price</th>
                            <th scope="col" class="text-end">Sale Price</th>
                            <th scope="col" class="text-center">Quantity</th>
                            <th scope="col" class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($products)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-5">
                                    <div class="text-muted">
                                        <div style="font-size: 2.5rem;" class="mb-2">📦</div>
                                        <h5 class="fw-semibold text-dark">No Products Found</h5>
                                        <?php if ($search !== ''): ?>
                                            <p class="small text-muted mb-3">No products matched your search "<strong><?= htmlspecialchars($search) ?></strong>".</p>
                                            <a href="products.php" class="btn btn-sm btn-outline-primary">Reset Filter</a>
                                        <?php else: ?>
                                            <p class="small text-muted mb-3">No products have been added yet.</p>
                                            <a href="add_product.php" class="btn btn-sm btn-primary">
                                                <i class="bi bi-plus-circle me-1"></i> Add First Product
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($products as $p): 
                                $qty = (int)$p['quantity'];
                                $isOut = ($qty <= 0);
                            ?>
                                <tr>
                                    <td>
                                        <div class="d-flex align-items-center gap-3">
                                            <?php if (!empty($p['image']) && file_exists(__DIR__ . '/uploads/' . $p['image'])): ?>
                                                <img src="uploads/<?= htmlspecialchars($p['image']) ?>" alt="<?= htmlspecialchars($p['name']) ?>" style="width: 42px; height: 42px; object-fit: cover; border-radius: 6px; border: 1px solid #e2e8f0;">
                                            <?php else: ?>
                                                <div style="width: 42px; height: 42px; background: #eff6ff; color: #2563eb; border-radius: 6px; display: flex; align-items: center; justify-content: center; font-size: 1.25rem;"><i class="bi bi-box-seam"></i></div>
                                            <?php endif; ?>
                                            <div>
                                                <div class="fw-bold text-dark"><?= htmlspecialchars($p['name']) ?></div>
                                                <small class="text-muted">ID: #<?= (int)$p['id'] ?></small>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="barcode-badge">
                                            <i class="bi bi-upc"></i> <?= htmlspecialchars($p['barcode'] ?? 'N/A') ?>
                                        </span>
                                    </td>
                                    <td class="text-end text-muted">
                                        Rs <?= number_format((float)$p['buying_price'], 2) ?>
                                    </td>
                                    <td class="text-end fw-bold text-dark">
                                        Rs <?= number_format((float)$p['sale_price'], 2) ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($isOut): ?>
                                            <span class="badge bg-danger">Out of Stock (0)</span>
                                        <?php elseif ($qty <= 5): ?>
                                            <span class="badge bg-warning text-dark">Low Stock (<?= $qty ?>)</span>
                                        <?php else: ?>
                                            <span class="badge bg-success">In Stock (<?= $qty ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <div class="d-inline-flex gap-1 align-items-center">
                                            <a href="edit_product.php?id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-outline-primary" title="Edit Product">
                                                <i class="bi bi-pencil-square"></i> Edit
                                            </a>
                                            <a href="delete_product.php?id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-outline-danger" onclick="return confirm('Are you sure you want to delete \'<?= htmlspecialchars(addslashes($p['name'])) ?>\'?');" title="Delete Product">
                                                <i class="bi bi-trash"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </main>

    <!-- Bootstrap 5 Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>

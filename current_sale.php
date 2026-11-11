<?php
require_once __DIR__ . '/auth.php';
require_once 'config.php';

// Fetch existing customers for autocomplete
$existing_customers = [];
try {
    $existing_customers = $pdo->query("SELECT id, name, phone, address FROM customers ORDER BY name ASC")->fetchAll();
} catch (PDOException $e) {
    // Graceful fallback
}

// Check for bill edit query parameter
$edit_bill_param = trim($_GET['bill'] ?? $_GET['invoice'] ?? '');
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
   <!-- <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">    -->
    <!-- Application Style -->
    <link rel="stylesheet" href="style.css?v=<?= time() ?>">   
    <style>
        .pos-container {
            max-width: 1280px;
            margin: 0 auto;
            padding: 1.5rem 1rem 3rem 1rem;
        }

        /* Large Search Bar Styling */
        .pos-search-wrapper {
            background: #ffffff;
            border-radius: 14px;
            padding: 1.5rem;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
            border: 1px solid #e2e8f0;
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
            font-size: 1.15rem;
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
            height: 60px;
            font-size: 1.25rem;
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
            opacity: 0.6;
            cursor: not-allowed;
            background: #fef2f2;
            border-color: #fecaca;
        }

        .search-item-card.is-out-of-stock:hover {
            background: #fef2f2;
            border-color: #fecaca;
            transform: none;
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

        /* POS Table Area */
        .pos-table-card {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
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

        /* Summary Section Layout */
        .pos-bottom-grid {
            display: grid;
            grid-template-columns: 1.2fr 1fr;
            gap: 1.5rem;
        }

        @media (max-width: 900px) {
            .pos-bottom-grid {
                grid-template-columns: 1fr;
            }
        }

        .pos-summary-card {
            background: #ffffff;
            border-radius: 14px;
            padding: 1.5rem;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06);
            border: 1px solid #e2e8f0;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 0;
            border-bottom: 1px dashed #e2e8f0;
            font-size: 0.95rem;
        }

        .summary-row:last-child {
            border-bottom: none;
        }

        .summary-row-grand {
            padding: 14px 0;
            font-size: 1.25rem;
            font-weight: 800;
            color: #047857;
            border-top: 2px solid #e2e8f0;
            border-bottom: 2px solid #e2e8f0;
            margin: 8px 0;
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
            width: 100%;
            background: linear-gradient(135deg, #059669 0%, #047857 100%);
            color: #ffffff;
            border: none;
            padding: 16px 24px;
            border-radius: 12px;
            font-size: 1.2rem;
            font-weight: 800;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            box-shadow: 0 4px 15px rgba(5, 150, 105, 0.3);
            transition: all 0.2s ease;
            margin-top: 1rem;
        }

        .btn-complete-big:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(5, 150, 105, 0.4);
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        }

        .btn-complete-big:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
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
$business_name = $brand_title;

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
    <main class="pos-container no-print">

        <!-- Page Header -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem; flex-wrap: wrap; gap: 10px;">
            <div>
                <h2 style="font-size: 1.6rem; font-weight: 800; color: #FFFFFF; margin: 0;">🛒 Point of Sale (Current Sale)</h2>
                <p style="color: #64748b; font-size: 0.875rem; margin: 2px 0 0 0;">Search products, enter quantities, process cash or credit sales, and print invoices</p>
            </div>
            <div style="display: flex; gap: 8px;">
                <a href="today_sales.php" class="btn-secondary" style="font-size: 0.85rem; padding: 8px 14px;">📅 Today's Sales</a>
                <a href="customer_credits.php" class="btn-secondary" style="font-size: 0.85rem; padding: 8px 14px;">📖 Customer Khata</a>
            </div>
        </div>

        <!-- 0. BILL SEARCH & EDIT SECTION (MAX 5 DAYS WINDOW) -->
        <section class="pos-bill-search-wrapper" style="background: #ffffff; border-radius: 14px; padding: 1.25rem 1.5rem; box-shadow: 0 4px 20px rgba(0, 0, 0, 0.06); border: 1px solid #e2e8f0; margin-bottom: 1.5rem; position: relative;">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.75rem; flex-wrap: wrap; gap: 8px;">
                <div style="font-size: 1.1rem; font-weight: 700; color: #FFFFFF; display: flex; align-items: center; gap: 8px;">
                    <span>🧾</span> Search &amp; Edit Previous Sale Bill
                    <span style="font-size: 0.75rem; font-weight: 700; background: #e0f2fe; color: #0284c7; padding: 3px 10px; border-radius: 20px; border: 1px solid #bae6fd;">
                        ⏱️ Editable for 5 Days Only
                    </span>
                </div>
                <div style="font-size: 0.825rem; color: #64748b;">
                    Search by Bill Number (e.g. <em>INV-...</em>) or Customer Name to reload &amp; add more products
                </div>
            </div>

            <div style="position: relative;">
                <div style="display: flex; gap: 10px; align-items: center;">
                    <div style="position: relative; flex: 1;">
                        <span style="position: absolute; left: 16px; top: 50%; transform: translateY(-50%); font-size: 1.15rem; color: #64748b; pointer-events: none;">📄</span>
                        <input 
                            type="text" 
                            id="posBillSearchInput" 
                            class="form-control" 
                            placeholder="Enter Bill Number (e.g. INV-2026...) or Customer Name..." 
                            value="<?= htmlspecialchars($edit_bill_param) ?>"
                            autocomplete="off"
                            style="width: 100%; height: 50px; font-size: 1.05rem; font-weight: 600; padding: 10px 42px 10px 46px; border-radius: 10px; border: 2px solid #cbd5e1; background: #f8fafc; color: #FFFFFF; transition: all 0.2s; outline: none;"
                        >
                        <button type="button" id="posClearBillSearchBtn" style="position: absolute; right: 14px; top: 50%; transform: translateY(-50%); background: none; border: none; font-size: 1.35rem; color: #94a3b8; cursor: pointer; display: none; line-height: 1;" title="Clear">&times;</button>
                    </div>
                    <button type="button" id="btnSearchBillSubmit" class="btn btn-primary" style="height: 50px; padding: 0 22px; font-weight: 700; border-radius: 10px; display: inline-flex; align-items: center; gap: 8px; background: #2563eb; color: #ffffff; border: none; cursor: pointer; white-space: nowrap; box-shadow: 0 2px 8px rgba(37,99,235,0.25);">
                        <span>🔍 Find Bill</span>
                    </button>
                </div>

                <!-- Live Matching Bills Dropdown -->
                <div id="posBillSearchResultsContainer" style="display: none; position: absolute; top: 100%; left: 0; right: 0; z-index: 1050; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 10px; box-shadow: 0 12px 30px rgba(0,0,0,0.15); max-height: 340px; overflow-y: auto; margin-top: 6px;">
                    <div id="posBillSearchResultsList"></div>
                </div>
            </div>

            <!-- Active Editing Mode Alert Banner -->
            <div id="posActiveBillBanner" style="display: none; margin-top: 14px; padding: 14px 18px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; color: #92400e; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                <div style="flex: 1; min-width: 280px;">
                    <div style="font-weight: 800; font-size: 1.05rem; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <span style="font-size: 1.25rem;">✏️</span>
                        <span>Currently Editing Bill:</span>
                        <span id="activeBillNumberBadge" style="background: #b45309; color: #ffffff; padding: 3px 10px; border-radius: 6px; font-family: monospace; font-size: 0.95rem;"></span>
                        <span id="activeBillAgeBadge" style="font-size: 0.775rem; background: #dbeafe; color: #1e40af; padding: 3px 8px; border-radius: 6px; font-weight: 600;"></span>
                    </div>
                    <div style="font-size: 0.85rem; margin-top: 5px; color: #78350f;">
                        Customer details and previous products loaded into table below. You can add 1, 2, 3 or more products, change quantities, then click <strong>"Update &amp; Reprint Bill"</strong> to save and print.
                    </div>
                </div>
                <div>
                    <button type="button" id="btnCancelBillEdit" class="btn btn-outline-danger" style="font-weight: 700; font-size: 0.85rem; padding: 8px 16px; border-radius: 8px; border: 1px solid #ef4444; background: #ffffff; color: #dc2626; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                        <span>✕ Cancel Edit &amp; New Sale</span>
                    </button>
                </div>
            </div>
        </section>

        <!-- 1. TOP LARGE PRODUCT SEARCH BAR -->
        <section class="pos-search-wrapper">
            <div class="pos-search-header">
                <div class="pos-search-title">
                    <span>🔍</span> Search Product Name & Barcode
                </div>
                <div style="font-size: 0.825rem; color: #64748b;">
                    Type product name (e.g. <em>"Pan"</em>) or scan barcode with USB scanner
                </div>
            </div>

            <div class="search-input-box">
                <span class="search-icon-left">🔎</span>
                <input 
                    type="text" 
                    id="posProductSearchInput" 
                    class="pos-search-input" 
                    placeholder="Search product name or scan barcode..." 
                    autocomplete="off"
                    autofocus
                >
                <button type="button" id="posClearSearchBtn" class="pos-clear-search" title="Clear Search">&times;</button>
            </div>

            <!-- Live Search Results Dropdown/Grid -->
            <div id="posSearchResultsContainer" class="pos-results-container">
                <div id="posSearchResultsGrid" class="pos-results-grid"></div>
            </div>

            <!-- Search Notification Banner -->
            <div id="posSearchAlert" style="display: none; margin-top: 10px; padding: 10px 14px; border-radius: 8px; font-size: 0.875rem; font-weight: 600;"></div>
        </section>

        <!-- 2. CURRENT SALE TABLE -->
        <section class="pos-table-card">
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
                            <th style="width: 160px;">Barcode</th>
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
                                <h4 style="color: #FFFFFF; font-weight: 700; margin-bottom: 4px;">No products added to current sale</h4>
                                <p style="font-size: 0.875rem; margin: 0;">Use the search bar above to find and add products to this sale.</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- 3. BOTTOM SALE SUMMARY & CUSTOMER KHATA SECTION -->
        <section class="pos-bottom-grid">
            
            <!-- Left Card: Customer & Payment Method (Cash vs Credit) -->
            <div class="pos-summary-card">
                <h4 style="font-size: 1.1rem; font-weight: 700; color: #FFFFFF; margin-top: 0; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px;">
                    <span>💳</span> Payment Method & Customer
                </h4>

                <!-- Payment Method Toggle -->
                <div style="margin-bottom: 1.25rem;">
                    <label style="display: block; font-size: 0.85rem; font-weight: 600; color: #64748b; margin-bottom: 6px;">Select Payment Option:</label>
                    <div style="display: flex; background: #f8fafc; padding: 4px; border-radius: 10px; border: 1px solid #e2e8f0;">
                        <label id="lblCashSale" style="flex: 1; text-align: center; cursor: pointer; padding: 8px 12px; border-radius: 8px; font-size: 0.95rem; font-weight: 700; background: #ffffff; color: #059669; box-shadow: 0 1px 4px rgba(0,0,0,0.1); transition: all 0.15s ease;">
                            <input type="radio" name="pos_payment_type" id="radioCashSale" value="cash" checked style="display: none;">
                            💵 Cash Sale
                        </label>
                        <label id="lblCreditSale" style="flex: 1; text-align: center; cursor: pointer; padding: 8px 12px; border-radius: 8px; font-size: 0.95rem; font-weight: 700; color: #64748b; transition: all 0.15s ease;">
                            <input type="radio" name="pos_payment_type" id="radioCreditSale" value="credit" style="display: none;">
                            📝 Credit / Udhaar (Khata)
                        </label>
                    </div>
                </div>

                <!-- Customer Fields -->
                <div id="customerFieldsContainer">
                    <div style="margin-bottom: 0.85rem;">
                        <label for="posCustomerName" style="display: block; font-size: 0.85rem; font-weight: 600; color: #334155; margin-bottom: 4px;">
                            Customer Name <span id="posCustReq" style="color: #ef4444; display: none;">* (Required for Credit)</span>
                        </label>
                        <input 
                            type="text" 
                            id="posCustomerName" 
                            class="form-control" 
                            placeholder="e.g. Muhammad Ali" 
                            autocomplete="off"
                            list="posCustomerDatalist"
                            style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0;"
                        >
                        <datalist id="posCustomerDatalist">
                            <?php if (!empty($existing_customers)): ?>
                                <?php foreach ($existing_customers as $c): ?>
                                    <option value="<?= htmlspecialchars($c['name']) ?>" data-phone="<?= htmlspecialchars($c['phone'] ?? '') ?>" data-address="<?= htmlspecialchars($c['address'] ?? '') ?>">
                                        <?= htmlspecialchars($c['name']) ?> <?= !empty($c['phone']) ? '(' . htmlspecialchars($c['phone']) . ')' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </datalist>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 0.85rem;">
                        <div>
                            <label for="posCustomerPhone" style="display: block; font-size: 0.85rem; font-weight: 600; color: #334155; margin-bottom: 4px;">Phone Number</label>
                            <input 
                                type="text" 
                                id="posCustomerPhone" 
                                class="form-control" 
                                placeholder="e.g. 0300-1234567" 
                                style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0;"
                            >
                        </div>
                        <div>
                            <label for="posCustomerAddress" style="display: block; font-size: 0.85rem; font-weight: 600; color: #334155; margin-bottom: 4px;">Address</label>
                            <input 
                                type="text" 
                                id="posCustomerAddress" 
                                class="form-control" 
                                placeholder="e.g. Main Market, Shop #12" 
                                style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid #e2e8f0;"
                            >
                        </div>
                    </div>

                    <div id="creditNoticeBanner" style="display: none; background: #fef3c7; border: 1px solid #fde68a; color: #92400e; padding: 10px 14px; border-radius: 8px; font-size: 0.825rem;">
                        <i class="bi bi-info-circle-fill me-1"></i> Outstanding due balance will be recorded automatically into this customer's <strong>Customer Khata</strong> ledger.
                    </div>
                </div>

            </div>

            <!-- Right Card: Sale Calculation Summary & Complete Sale Action -->
            <div class="pos-summary-card">
                <h4 style="font-size: 1.1rem; font-weight: 700; color: #FFFFFF; margin-top: 0; margin-bottom: 1rem; display: flex; align-items: center; gap: 8px;">
                    <span>🧾</span> Sale Summary
                </h4>

                <!-- Sub Total -->
                <div class="summary-row">
                    <span style="font-weight: 600; color: #64748b;">Sub Total:</span>
                    <strong style="font-size: 1.1rem; color: #FFFFFF;" id="posSubTotalDisplay">Rs 0.00</strong>
                </div>

                <!-- Discount -->
                <div class="summary-row">
                    <span style="font-weight: 600; color: #64748b;">Discount (Rs):</span>
                    <input 
                        type="number" 
                        step="0.01" 
                        min="0" 
                        id="posDiscountInput" 
                        class="summary-input" 
                        value="0.00" 
                        placeholder="0.00"
                    >
                </div>

                <!-- Grand Total -->
                <div class="summary-row summary-row-grand">
                    <span>Grand Total:</span>
                    <span id="posGrandTotalDisplay">Rs 0.00</span>
                </div>

                <!-- Paid Amount -->
                <div class="summary-row">
                    <span style="font-weight: 600; color: #64748b;">Paid Amount (Rs):</span>
                    <input 
                        type="number" 
                        step="0.01" 
                        min="0" 
                        id="posPaidInput" 
                        class="summary-input" 
                        value="0.00" 
                        placeholder="0.00"
                    >
                </div>

                <!-- Due Amount -->
                <div class="summary-row">
                    <span style="font-weight: 600; color: #64748b;">Due Amount:</span>
                    <strong style="font-size: 1.1rem; color: #dc2626;" id="posDueDisplay">Rs 0.00</strong>
                </div>

                <!-- Complete Sale Button -->
                <button type="button" id="btnPosCompleteSale" class="btn-complete-big" disabled>
                    <span>✓ Complete Sale</span>
                </button>
            </div>

        </section>

    </main>

    <!-- BILL / INVOICE PREVIEW MODAL -->
    <div id="billModal" class="modal-overlay">
        <div class="modal-card">
            <div class="modal-header no-print">
                <h3 class="modal-title">Official Sales Receipt</h3>
                <button type="button" class="modal-close-btn" id="closeBillModalBtn">&times;</button>
            </div>
            
            <div class="modal-body" style="background: #f8fafc;">
                
                <!-- Printable Receipt Area -->
                <div id="printableBillArea" class="bill-container print-bill">
                    <div class="bill-header">
                        <div class="bill-store-name"><?= htmlspecialchars($business_name) ?></div>
                        <div class="bill-subtitle" style="font-size: 0.8rem; color: #64748b; margin-top: 2px;">Official Sales Receipt / Tax Invoice</div>
                    </div>

                    <!-- Customer & Invoice Meta Details -->
                    <div class="bill-customer-info bill-customer">
                        <div class="bill-info-line">
                            <span class="bill-info-label">Customer:</span>
                            <span class="bill-info-val" id="billCustomerName">Walk-in Customer</span>
                        </div>
                        <div class="bill-info-line" id="billPhoneRow">
                            <span class="bill-info-label">Phone:</span>
                            <span class="bill-info-val" id="billCustomerPhone">--</span>
                        </div>
                        <div class="bill-info-line" id="billAddressRow">
                            <span class="bill-info-label">Address:</span>
                            <span class="bill-info-val" id="billCustomerAddress">--</span>
                        </div>
                        <div class="bill-info-line">
                            <span class="bill-info-label">Date/Time:</span>
                            <span class="bill-info-val" id="billDateDisplay">--</span>
                        </div>
                        <div class="bill-info-line">
                            <span class="bill-info-label">Invoice #:</span>
                            <span class="bill-info-val" id="billInvoiceId">--</span>
                        </div>
                        <div class="bill-info-line">
                            <span class="bill-info-label">Payment:</span>
                            <span class="bill-info-val" id="billPaymentType" style="font-weight: 700;">Cash</span>
                        </div>
                    </div>

                    <table class="bill-table">
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th style="text-align: center;">Qty</th>
                                <th style="text-align: right;">Price</th>
                                <th style="text-align: right;">Total</th>
                            </tr>
                        </thead>
                        <tbody id="billTableBody">
                            <!-- Populated dynamically -->
                        </tbody>
                    </table>

                    <div class="bill-divider"></div>

                    <div class="bill-totals-section bill-total">
                        <div class="bill-total-row" style="display: flex; justify-content: space-between; padding: 3px 0; font-size: 0.85rem;">
                            <span>Sub Total:</span>
                            <span id="billSubTotal">Rs 0.00</span>
                        </div>
                        <div class="bill-total-row d-none" style="display: none; justify-content: space-between; padding: 3px 0; font-size: 0.85rem;" id="billDiscountRow">
                            <span>Discount:</span>
                            <span id="billDiscount">- Rs 0.00</span>
                        </div>
                        <div class="bill-grand-total" style="margin-top: 6px; padding-top: 6px; border-top: 1px dashed #cbd5e1;">
                            <span>Grand Total:</span>
                            <span id="billGrandTotal" style="color: #047857;">Rs 0.00</span>
                        </div>
                        <div class="bill-total-row" style="display: flex; justify-content: space-between; padding: 3px 0; font-size: 0.85rem;" id="billPaidRow">
                            <span>Paid Amount:</span>
                            <span id="billPaid" style="font-weight: 700; color: #059669;">Rs 0.00</span>
                        </div>
                        <div class="bill-total-row" style="display: flex; justify-content: space-between; padding: 3px 0; font-size: 0.85rem;" id="billDueRow">
                            <span>Due / Khata:</span>
                            <span id="billDue" style="font-weight: 700; color: #dc2626;">Rs 0.00</span>
                        </div>
                    </div>

                    <div class="bill-footer">
                        <p>Thank you for shopping with us!</p>
                        <p style="font-size: 0.725rem; margin-top: 4px; color: #94a3b8;">Irshad Super Store POS</p>
                    </div>
                </div>

                <!-- Modal Actions -->
                <div class="modal-actions no-print" style="margin-top: 1.25rem;">
                    <button type="button" class="btn-secondary" id="closeBillBtn">Close</button>
                    <button type="button" class="btn-print-bill" id="btnPrintBillAction">
                        🖨️ Print Bill / PDF
                    </button>
                </div>

            </div>
        </div>
    </div>

    <!-- POS Specific Script -->
    <script>
        window.INITIAL_EDIT_BILL = <?= json_encode($edit_bill_param) ?>;
    </script>
    <script src="script.js?v=<?= time() ?>"></script>
</body>
</html>

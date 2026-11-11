<?php
// Set application timezone for Pakistan
date_default_timezone_set('Asia/Karachi');

// Database Configuration for XAMPP
$host = "localhost";
$db_name = "store";
$username = "root";
$password = "";

try {
    // 1. Initial connection to ensure database exists
    $init_pdo = new PDO("mysql:host=$host;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
    $init_pdo->exec("CREATE DATABASE IF NOT EXISTS `$db_name` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    // 2. Connect to the "store" database
    $pdo = new PDO("mysql:host=$host;dbname=$db_name;charset=utf8mb4", $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);

    // Ensure MySQL session time zone matches Asia/Karachi (UTC+5)
    $pdo->exec("SET time_zone = '+05:00'");

    // 3. Ensure the products table exists
    $table_products_sql = "CREATE TABLE IF NOT EXISTS `products` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(255) NOT NULL,
        `buying_price` DECIMAL(10,2) NOT NULL,
        `sale_price` DECIMAL(10,2) NOT NULL,
        `image` VARCHAR(255) DEFAULT NULL,
        `quantity` INT NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_products_sql);

    // 4. Ensure column `image` allows NULL in case it was created with NOT NULL earlier
    $pdo->exec("ALTER TABLE `products` MODIFY COLUMN `image` VARCHAR(255) DEFAULT NULL");

    // 4a. Ensure column `barcode` exists and is unique in products table
    $cols_barcode = $pdo->query("SHOW COLUMNS FROM `products` LIKE 'barcode'")->fetchAll();
    if (empty($cols_barcode)) {
        $pdo->exec("ALTER TABLE `products` ADD COLUMN `barcode` VARCHAR(100) DEFAULT NULL AFTER `name`");
    }
    // Clean empty strings to NULL before adding unique index
    $pdo->exec("UPDATE `products` SET `barcode` = NULL WHERE `barcode` = ''");
    $indexes_barcode = $pdo->query("SHOW INDEX FROM `products` WHERE Key_name = 'idx_products_barcode' OR (Column_name = 'barcode' AND Non_unique = 0)")->fetchAll();
    if (empty($indexes_barcode)) {
        // If there are existing products with NULL barcode, assign unique placeholder barcode e.g. 'PRD-1001'
        $existing_nulls = $pdo->query("SELECT id FROM `products` WHERE `barcode` IS NULL OR `barcode` = ''")->fetchAll();
        foreach ($existing_nulls as $np) {
            $gen_code = 'BAR' . str_pad($np['id'], 6, '0', STR_PAD_LEFT);
            $pdo->exec("UPDATE `products` SET `barcode` = '$gen_code' WHERE `id` = " . (int)$np['id']);
        }
        $pdo->exec("ALTER TABLE `products` ADD UNIQUE INDEX `idx_products_barcode` (`barcode`)");
    }

    // 5. Ensure the sales table exists
    $table_sales_sql = "CREATE TABLE IF NOT EXISTS `sales` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `product_id` INT NOT NULL,
        `product_name` VARCHAR(255) NOT NULL,
        `quantity` INT NOT NULL,
        `buying_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        `sale_price` DECIMAL(10,2) NOT NULL,
        `total` DECIMAL(10,2) NOT NULL,
        `profit` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        `customer_name` VARCHAR(255) DEFAULT NULL,
        `customer_phone` VARCHAR(50) DEFAULT NULL,
        `customer_address` TEXT DEFAULT NULL,
        `sale_date` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_sales_sql);

    // 6. Ensure columns `buying_price` and `profit` exist for existing installations
    $cols_bp = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'buying_price'")->fetchAll();
    if (empty($cols_bp)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `buying_price` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `quantity`");
    }

    $cols_profit = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'profit'")->fetchAll();
    if (empty($cols_profit)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `profit` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `total`");
    }

    // 7. Ensure customer columns exist in sales table
    $cols_cname = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'customer_name'")->fetchAll();
    if (empty($cols_cname)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `customer_name` VARCHAR(255) DEFAULT NULL AFTER `profit`");
    }

    $cols_cphone = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'customer_phone'")->fetchAll();
    if (empty($cols_cphone)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `customer_phone` VARCHAR(50) DEFAULT NULL AFTER `customer_name`");
    }

    $cols_caddr = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'customer_address'")->fetchAll();
    if (empty($cols_caddr)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `customer_address` TEXT DEFAULT NULL AFTER `customer_phone`");
    }

    // 8. Ensure return tracking columns exist in sales table
    $cols_ret_qty = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'returned_quantity'")->fetchAll();
    if (empty($cols_ret_qty)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `returned_quantity` INT NOT NULL DEFAULT 0 AFTER `quantity`");
    }

    $cols_ret_status = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'return_status'")->fetchAll();
    if (empty($cols_ret_status)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `return_status` VARCHAR(50) NOT NULL DEFAULT 'none' AFTER `returned_quantity`");
    }

    // 9. Ensure the returns history table exists
    $table_returns_sql = "CREATE TABLE IF NOT EXISTS `returns` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `sale_id` INT NOT NULL,
        `product_id` INT NOT NULL,
        `customer_name` VARCHAR(255) DEFAULT NULL,
        `product_name` VARCHAR(255) NOT NULL,
        `returned_quantity` INT NOT NULL,
        `sale_price` DECIMAL(10,2) NOT NULL,
        `return_amount` DECIMAL(10,2) NOT NULL,
        `return_date` DATE NOT NULL,
        `return_time` TIME NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sale_id` (`sale_id`),
        INDEX `idx_product_id` (`product_id`),
        INDEX `idx_return_date` (`return_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_returns_sql);

    // 9a. Ensure optional tracking columns exist in returns table
    $cols_ret_cid = $pdo->query("SHOW COLUMNS FROM `returns` LIKE 'customer_id'")->fetchAll();
    if (empty($cols_ret_cid)) {
        $pdo->exec("ALTER TABLE `returns` ADD COLUMN `customer_id` INT DEFAULT NULL AFTER `sale_id`");
    }

    $cols_ret_inv = $pdo->query("SHOW COLUMNS FROM `returns` LIKE 'invoice_number'")->fetchAll();
    if (empty($cols_ret_inv)) {
        $pdo->exec("ALTER TABLE `returns` ADD COLUMN `invoice_number` VARCHAR(100) DEFAULT NULL AFTER `customer_id`");
    }

    $cols_ret_notes = $pdo->query("SHOW COLUMNS FROM `returns` LIKE 'notes'")->fetchAll();
    if (empty($cols_ret_notes)) {
        $pdo->exec("ALTER TABLE `returns` ADD COLUMN `notes` TEXT DEFAULT NULL AFTER `return_amount`");
    }

    // 10. Ensure customers table exists
    $table_customers_sql = "CREATE TABLE IF NOT EXISTS `customers` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(255) NOT NULL,
        `phone` VARCHAR(50) DEFAULT NULL,
        `address` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_cust_phone` (`phone`),
        INDEX `idx_cust_name` (`name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_customers_sql);

    // 11. Ensure credit_transactions table exists
    $table_credit_tx_sql = "CREATE TABLE IF NOT EXISTS `credit_transactions` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `customer_id` INT NOT NULL,
        `sale_id` INT DEFAULT NULL,
        `product_id` INT NOT NULL,
        `product_name` VARCHAR(255) NOT NULL,
        `quantity` INT NOT NULL,
        `returned_quantity` INT NOT NULL DEFAULT 0,
        `sale_price` DECIMAL(10,2) NOT NULL,
        `total_amount` DECIMAL(10,2) NOT NULL,
        `transaction_type` VARCHAR(50) NOT NULL DEFAULT 'credit',
        `transaction_date` DATE NOT NULL,
        `transaction_time` TIME NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_cr_cust` (`customer_id`),
        INDEX `idx_cr_sale` (`sale_id`),
        INDEX `idx_cr_prod` (`product_id`),
        INDEX `idx_cr_date` (`transaction_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_credit_tx_sql);

    // 12. Ensure credit_payments table exists
    $table_credit_pm_sql = "CREATE TABLE IF NOT EXISTS `credit_payments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `customer_id` INT NOT NULL,
        `amount` DECIMAL(10,2) NOT NULL,
        `payment_date` DATE NOT NULL,
        `payment_time` TIME NOT NULL,
        `note` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_cp_cust` (`customer_id`),
        INDEX `idx_cp_date` (`payment_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_credit_pm_sql);

    // 13. Ensure sales table has customer_id and payment_type
    $cols_cid = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'customer_id'")->fetchAll();
    if (empty($cols_cid)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `customer_id` INT DEFAULT NULL AFTER `product_id`");
    }

    $cols_ptype = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'payment_type'")->fetchAll();
    if (empty($cols_ptype)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `payment_type` VARCHAR(50) NOT NULL DEFAULT 'cash' AFTER `customer_address`");
    }

    $cols_disc = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'discount'")->fetchAll();
    if (empty($cols_disc)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `discount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `total`");
    }

    // 14. Ensure sales table has invoice_number column
    $cols_inv = $pdo->query("SHOW COLUMNS FROM `sales` LIKE 'invoice_number'")->fetchAll();
    if (empty($cols_inv)) {
        $pdo->exec("ALTER TABLE `sales` ADD COLUMN `invoice_number` VARCHAR(100) DEFAULT NULL AFTER `id`");
        $pdo->exec("UPDATE `sales` SET `invoice_number` = CONCAT('INV-', LPAD(id, 6, '0')) WHERE `invoice_number` IS NULL");
    }

    // Safely backfill any older sales records where buying_price or profit was 0.00
    $pdo->exec("UPDATE `sales` s 
                JOIN `products` p ON s.product_id = p.id 
                SET s.buying_price = p.buying_price, 
                    s.profit = (s.sale_price - p.buying_price) * s.quantity 
                WHERE s.buying_price = 0.00 AND s.profit = 0.00");

    // 15. Ensure Wholesale / Supplier Khata tables exist
    $table_suppliers_sql = "CREATE TABLE IF NOT EXISTS `supplier_accounts` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `name` VARCHAR(255) NOT NULL,
        `phone` VARCHAR(50) DEFAULT NULL,
        `address` TEXT DEFAULT NULL,
        `notes` TEXT DEFAULT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'active',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_supp_name` (`name`),
        INDEX `idx_supp_phone` (`phone`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_suppliers_sql);

    $table_sp_sql = "CREATE TABLE IF NOT EXISTS `supplier_purchases` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `supplier_id` INT NOT NULL,
        `invoice_no` VARCHAR(100) DEFAULT NULL,
        `purchase_date` DATE NOT NULL,
        `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        `notes` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sp_supplier` (`supplier_id`),
        INDEX `idx_sp_date` (`purchase_date`),
        INDEX `idx_sp_invoice` (`invoice_no`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_sp_sql);

    $table_spi_sql = "CREATE TABLE IF NOT EXISTS `supplier_purchase_items` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `purchase_id` INT NOT NULL,
        `supplier_id` INT NOT NULL,
        `product_id` INT DEFAULT NULL,
        `product_name` VARCHAR(255) NOT NULL,
        `quantity` INT NOT NULL,
        `buying_price` DECIMAL(10,2) NOT NULL,
        `total_price` DECIMAL(12,2) NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_spi_purchase` (`purchase_id`),
        INDEX `idx_spi_supplier` (`supplier_id`),
        INDEX `idx_spi_product` (`product_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_spi_sql);

    // 15a. Ensure column `returned_quantity` exists in `supplier_purchase_items`
    $cols_spi_ret = $pdo->query("SHOW COLUMNS FROM `supplier_purchase_items` LIKE 'returned_quantity'")->fetchAll();
    if (empty($cols_spi_ret)) {
        $pdo->exec("ALTER TABLE `supplier_purchase_items` ADD COLUMN `returned_quantity` INT NOT NULL DEFAULT 0 AFTER `quantity`");
    }

    // 15b. Ensure Wholesale / Supplier Returns tables exist
    $table_sr_sql = "CREATE TABLE IF NOT EXISTS `supplier_returns` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `return_no` VARCHAR(100) NOT NULL,
        `supplier_id` INT NOT NULL,
        `purchase_id` INT DEFAULT NULL,
        `return_date` DATE NOT NULL,
        `return_time` TIME NOT NULL,
        `total_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        `notes` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sr_supplier` (`supplier_id`),
        INDEX `idx_sr_purchase` (`purchase_id`),
        INDEX `idx_sr_date` (`return_date`),
        INDEX `idx_sr_return_no` (`return_no`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_sr_sql);

    $table_sri_sql = "CREATE TABLE IF NOT EXISTS `supplier_return_items` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `return_id` INT NOT NULL,
        `supplier_id` INT NOT NULL,
        `purchase_id` INT DEFAULT NULL,
        `purchase_item_id` INT DEFAULT NULL,
        `product_id` INT NOT NULL,
        `product_name` VARCHAR(255) NOT NULL,
        `quantity` INT NOT NULL,
        `buying_price` DECIMAL(10,2) NOT NULL,
        `total_price` DECIMAL(12,2) NOT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_sri_return` (`return_id`),
        INDEX `idx_sri_supplier` (`supplier_id`),
        INDEX `idx_sri_purchase` (`purchase_id`),
        INDEX `idx_sri_item` (`purchase_item_id`),
        INDEX `idx_sri_product` (`product_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_sri_sql);

    $table_spm_sql = "CREATE TABLE IF NOT EXISTS `supplier_payments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `supplier_id` INT NOT NULL,
        `amount` DECIMAL(12,2) NOT NULL,
        `payment_date` DATE NOT NULL,
        `payment_time` TIME NOT NULL,
        `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
        `reference_note` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_spm_supplier` (`supplier_id`),
        INDEX `idx_spm_date` (`payment_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_spm_sql);

    // 16. Ensure Zakat tables exist
    $table_zakat_records_sql = "CREATE TABLE IF NOT EXISTS `zakat_records` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `zakat_year` INT NOT NULL,
        `calculation_date` DATE NOT NULL,
        `cash_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `bank_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `receivable_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `inventory_value` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `other_assets` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `total_assets` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `supplier_payable` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `other_liabilities` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `total_liabilities` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `net_zakatable_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `nisab_threshold` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `nisab_status` VARCHAR(20) NOT NULL DEFAULT 'reached',
        `zakat_rate` DECIMAL(5,2) NOT NULL DEFAULT 2.50,
        `zakat_due` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `notes` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `uk_zakat_year` (`zakat_year`),
        INDEX `idx_zakat_date` (`calculation_date`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_zakat_records_sql);

    $table_zakat_payments_sql = "CREATE TABLE IF NOT EXISTS `zakat_payments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `zakat_record_id` INT NOT NULL,
        `payment_date` DATE NOT NULL,
        `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
        `recipient_note` VARCHAR(255) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX `idx_zp_record` (`zakat_record_id`),
        INDEX `idx_zp_date` (`payment_date`),
        CONSTRAINT `fk_zp_record` FOREIGN KEY (`zakat_record_id`) REFERENCES `zakat_records`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_zakat_payments_sql);

    // 17. Ensure Temporary Customer Bills table exists
    $table_temporary_bills_sql = "CREATE TABLE IF NOT EXISTS `temporary_bills` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `bill_number` VARCHAR(100) UNIQUE,
        `customer_name` VARCHAR(255) NOT NULL,
        `customer_phone` VARCHAR(50) DEFAULT NULL,
        `product_id` INT NOT NULL,
        `product_name` VARCHAR(255) NOT NULL,
        `product_price` DECIMAL(10,2) NOT NULL,
        `quantity` INT NOT NULL,
        `total_amount` DECIMAL(10,2) NOT NULL,
        `notes` TEXT DEFAULT NULL,
        `status` VARCHAR(50) NOT NULL DEFAULT 'pending',
        `sale_id` INT DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `expires_at` DATETIME DEFAULT NULL,
        INDEX `idx_tb_cust` (`customer_name`),
        INDEX `idx_tb_status` (`status`),
        INDEX `idx_tb_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
    $pdo->exec($table_temporary_bills_sql);

} catch (PDOException $e) {
    die("Database Connection Error: " . $e->getMessage());
}

// Ensure the uploads directory exists
$upload_dir = __DIR__ . '/uploads';
if (!is_dir($upload_dir)) {
    mkdir($upload_dir, 0777, true);
}

/**
 * Calculates current store dashboard statistics and period metrics (Today, Weekly, Monthly)
 *
 * @param PDO $pdo
 * @return array
 */
function getStoreDashboardMetrics($pdo) {
    // 1. Inventory counts & total value from products table
    $prod_sql = "SELECT 
        COUNT(id) AS total_products,
        COALESCE(SUM(quantity), 0) AS total_quantity,
        COALESCE(SUM(buying_price * quantity), 0) AS total_inventory_value
    FROM products";
    $prod_stats = $pdo->query($prod_sql)->fetch();

    // 2. Sales and profit metrics strictly from sales table using Asia/Karachi time
    $metrics_sql = "SELECT 
        COALESCE(SUM(CASE WHEN DATE(sale_date) = CURDATE() THEN total ELSE 0 END), 0) AS today_sales,
        COALESCE(SUM(CASE WHEN DATE(sale_date) = CURDATE() THEN profit ELSE 0 END), 0) AS today_profit,
        COALESCE(SUM(CASE WHEN YEARWEEK(sale_date, 1) = YEARWEEK(CURDATE(), 1) THEN total ELSE 0 END), 0) AS weekly_sales,
        COALESCE(SUM(CASE WHEN YEARWEEK(sale_date, 1) = YEARWEEK(CURDATE(), 1) THEN profit ELSE 0 END), 0) AS weekly_profit,
        COALESCE(SUM(CASE WHEN YEAR(sale_date) = YEAR(CURDATE()) AND MONTH(sale_date) = MONTH(CURDATE()) THEN total ELSE 0 END), 0) AS monthly_sales,
        COALESCE(SUM(CASE WHEN YEAR(sale_date) = YEAR(CURDATE()) AND MONTH(sale_date) = MONTH(CURDATE()) THEN profit ELSE 0 END), 0) AS monthly_profit
    FROM sales";
    $sale_stats = $pdo->query($metrics_sql)->fetch();

    // 3. Total registered customers count
    $cust_sql = "SELECT COUNT(id) AS total_customers FROM customers";
    $cust_stats = $pdo->query($cust_sql)->fetch();

    // 4. Total outstanding Due / Credit balance across all customer khatas
    $due_sql = "SELECT 
        COALESCE(SUM(GREATEST(0.00, customer_credit - customer_paid)), 0.00) AS total_due
    FROM (
        SELECT 
            c.id,
            COALESCE(cr.tot_credit, 0.00) AS customer_credit,
            COALESCE(pm.tot_paid, 0.00) AS customer_paid
        FROM customers c
        LEFT JOIN (
            SELECT customer_id, SUM((quantity - returned_quantity) * sale_price) AS tot_credit
            FROM credit_transactions
            GROUP BY customer_id
        ) cr ON c.id = cr.customer_id
        LEFT JOIN (
            SELECT customer_id, SUM(amount) AS tot_paid
            FROM credit_payments
            GROUP BY customer_id
        ) pm ON c.id = pm.customer_id
    ) cust_balances";
    $due_stats = $pdo->query($due_sql)->fetch();

    // 5. Total Wholesale / Supplier Due and count of suppliers
    $supp_due_sql = "SELECT 
        COUNT(id) AS total_suppliers,
        COALESCE(SUM(GREATEST(0.00, (supp_purchases - supp_returns) - supp_payments)), 0.00) AS total_supplier_due
    FROM (
        SELECT 
            s.id,
            COALESCE(p.tot_purchase, 0.00) AS supp_purchases,
            COALESCE(ret.tot_returns, 0.00) AS supp_returns,
            COALESCE(pm.tot_paid, 0.00) AS supp_payments
        FROM supplier_accounts s
        LEFT JOIN (
            SELECT supplier_id, SUM(total_amount) AS tot_purchase
            FROM supplier_purchases
            GROUP BY supplier_id
        ) p ON s.id = p.supplier_id
        LEFT JOIN (
            SELECT supplier_id, SUM(total_amount) AS tot_returns
            FROM supplier_returns
            GROUP BY supplier_id
        ) ret ON s.id = ret.supplier_id
        LEFT JOIN (
            SELECT supplier_id, SUM(amount) AS tot_paid
            FROM supplier_payments
            GROUP BY supplier_id
        ) pm ON s.id = pm.supplier_id
        WHERE s.status = 'active'
    ) s_balances";
    $supp_stats = $pdo->query($supp_due_sql)->fetch();

    return [
        'total_products'        => (int)($prod_stats['total_products'] ?? 0),
        'total_stock'           => (int)($prod_stats['total_quantity'] ?? 0),
        'total_quantity'        => (int)($prod_stats['total_quantity'] ?? 0),
        'total_inventory_value' => (float)($prod_stats['total_inventory_value'] ?? 0.00),
        'today_sales'           => (float)($sale_stats['today_sales'] ?? 0.00),
        'today_profit'          => (float)($sale_stats['today_profit'] ?? 0.00),
        'weekly_sales'          => (float)($sale_stats['weekly_sales'] ?? 0.00),
        'weekly_profit'         => (float)($sale_stats['weekly_profit'] ?? 0.00),
        'monthly_sales'         => (float)($sale_stats['monthly_sales'] ?? 0.00),
        'monthly_profit'        => (float)($sale_stats['monthly_profit'] ?? 0.00),
        'total_customers'       => (int)($cust_stats['total_customers'] ?? 0),
        'total_due'             => (float)($due_stats['total_due'] ?? 0.00),
        'total_suppliers'       => (int)($supp_stats['total_suppliers'] ?? 0),
        'total_supplier_due'    => (float)($supp_stats['total_supplier_due'] ?? 0.00)
    ];
}

/**
 * Calculates current Supplier Khata statistics for a specific wholesale supplier.
 *
 * @param PDO $pdo
 * @param int $supplier_id
 * @return array ['total_purchases' => float, 'total_returns' => float, 'adjusted_purchases' => float, 'total_paid' => float, 'current_due' => float, 'purchase_count' => int, 'return_count' => int, 'payment_count' => int]
 */
function getSupplierKhataStats($pdo, $supplier_id) {
    $stmt_purch = $pdo->prepare("SELECT 
        COALESCE(SUM(total_amount), 0.00) AS total_purchases,
        COUNT(id) AS purchase_count
        FROM supplier_purchases 
        WHERE supplier_id = :sid");
    $stmt_purch->execute([':sid' => $supplier_id]);
    $purch_data = $stmt_purch->fetch();

    $stmt_ret = $pdo->prepare("SELECT 
        COALESCE(SUM(total_amount), 0.00) AS total_returns,
        COUNT(id) AS return_count
        FROM supplier_returns 
        WHERE supplier_id = :sid");
    $stmt_ret->execute([':sid' => $supplier_id]);
    $ret_data = $stmt_ret->fetch();

    $stmt_paid = $pdo->prepare("SELECT 
        COALESCE(SUM(amount), 0.00) AS total_paid,
        COUNT(id) AS payment_count
        FROM supplier_payments 
        WHERE supplier_id = :sid");
    $stmt_paid->execute([':sid' => $supplier_id]);
    $paid_data = $stmt_paid->fetch();

    $total_purchases    = (float)($purch_data['total_purchases'] ?? 0.00);
    $total_returns      = (float)($ret_data['total_returns'] ?? 0.00);
    $adjusted_purchases = max(0.00, $total_purchases - $total_returns);
    $total_paid         = (float)($paid_data['total_paid'] ?? 0.00);
    $current_due        = max(0.00, ($total_purchases - $total_returns) - $total_paid);

    return [
        'total_purchases'    => $total_purchases,
        'total_returns'      => $total_returns,
        'adjusted_purchases' => $adjusted_purchases,
        'total_paid'         => $total_paid,
        'current_due'        => $current_due,
        'purchase_count'     => (int)($purch_data['purchase_count'] ?? 0),
        'return_count'       => (int)($ret_data['return_count'] ?? 0),
        'payment_count'      => (int)($paid_data['payment_count'] ?? 0)
    ];
}

/**
 * Computes monthly sales metrics and daily breakdown matching monthly_sales.php
 *
 * @param PDO $pdo
 * @param string $year_month Format: YYYY-MM
 * @return array
 */
function getMonthlySalesSummary($pdo, $year_month) {
    $month_start = $year_month . '-01 00:00:00';
    $month_end   = date('Y-m-01 00:00:00', strtotime($month_start . ' +1 month'));
    $month_title = date('F Y', strtotime($month_start));

    // Summary query for the selected month (matches monthly_sales.php)
    $stmt_tot = $pdo->prepare("SELECT 
        COALESCE(SUM(total), 0.00) AS monthly_sales,
        COALESCE(SUM(profit), 0.00) AS monthly_profit,
        COUNT(DISTINCT COALESCE(invoice_number, id)) AS total_invoices,
        COUNT(DISTINCT DATE(sale_date)) AS active_days
        FROM sales 
        WHERE sale_date >= :m_start AND sale_date < :m_end 
          AND return_status != 'full'");
    $stmt_tot->execute([
        ':m_start' => $month_start,
        ':m_end'   => $month_end
    ]);
    $month_totals = $stmt_tot->fetch();

    $monthly_total_sales    = $month_totals ? (float)$month_totals['monthly_sales'] : 0.00;
    $monthly_total_profit   = $month_totals ? (float)$month_totals['monthly_profit'] : 0.00;
    $monthly_total_invoices = $month_totals ? (int)$month_totals['total_invoices'] : 0;
    $monthly_active_days    = $month_totals ? (int)$month_totals['active_days'] : 0;

    // Daily Sales Grouped by Date (Each date appears once)
    $stmt_daily = $pdo->prepare("SELECT 
        DATE(sale_date) AS sale_day,
        COALESCE(SUM(total), 0.00) AS daily_sales,
        COALESCE(SUM(profit), 0.00) AS daily_profit,
        COUNT(DISTINCT COALESCE(invoice_number, id)) AS invoice_count,
        COALESCE(SUM(GREATEST(0, quantity - returned_quantity)), 0) AS total_items
        FROM sales 
        WHERE sale_date >= :m_start AND sale_date < :m_end 
          AND return_status != 'full'
        GROUP BY DATE(sale_date)
        ORDER BY sale_day DESC");
    $stmt_daily->execute([
        ':m_start' => $month_start,
        ':m_end'   => $month_end
    ]);
    $daily_sales_records = $stmt_daily->fetchAll();

    return [
        'year_month'             => $year_month,
        'month_title'            => $month_title,
        'monthly_total_sales'    => $monthly_total_sales,
        'monthly_total_profit'   => $monthly_total_profit,
        'monthly_total_invoices' => $monthly_total_invoices,
        'monthly_active_days'    => $monthly_active_days,
        'daily_sales_records'    => $daily_sales_records
    ];
}

/**
 * Calculates current Khata statistics for a specific customer.
 *
 * Active Customer Balance Summary:
 * - When due amount reaches 0.00 (fully settled): Total Credit = 0.00, Total Paid = 0.00, Current Due = 0.00
 * - When new credit is taken after full settlement: active summary starts fresh from the new credit amount
 * - While active due exists: shows active credit, active paid towards it, and current due
 * - Old transaction and payment records remain 100% intact in database for ledger history and printing
 *
 * @param PDO $pdo
 * @param int $customer_id
 * @return array ['total_credit' => float, 'total_paid' => float, 'due_amount' => float, 'lifetime_credit' => float, 'lifetime_paid' => float, 'lifetime_due' => float]
 */
function getCustomerKhataStats($pdo, $customer_id) {
    // 1. Fetch all product credit transactions
    $stmt_cr = $pdo->prepare("SELECT 
        id, quantity, returned_quantity, sale_price, transaction_date, transaction_time 
        FROM credit_transactions 
        WHERE customer_id = :cid 
        ORDER BY transaction_date ASC, transaction_time ASC, id ASC");
    $stmt_cr->execute([':cid' => $customer_id]);
    $transactions = $stmt_cr->fetchAll();

    // 2. Fetch all payments
    $stmt_pm = $pdo->prepare("SELECT 
        id, amount, payment_date, payment_time 
        FROM credit_payments 
        WHERE customer_id = :cid 
        ORDER BY payment_date ASC, payment_time ASC, id ASC");
    $stmt_pm->execute([':cid' => $customer_id]);
    $payments = $stmt_pm->fetchAll();

    $lifetime_credit = 0.00;
    $lifetime_paid = 0.00;
    $events = [];

    foreach ($transactions as $tx) {
        $timestamp = strtotime($tx['transaction_date'] . ' ' . $tx['transaction_time']);
        $orig_qty = (int)$tx['quantity'];
        $ret_qty = (int)$tx['returned_quantity'];
        $price = (float)$tx['sale_price'];

        $orig_amt = $orig_qty * $price;
        $events[] = [
            'type'      => 'credit',
            'timestamp' => $timestamp,
            'amount'    => $orig_amt
        ];
        $lifetime_credit += $orig_amt;

        if ($ret_qty > 0) {
            $ret_amt = $ret_qty * $price;
            $events[] = [
                'type'      => 'return',
                'timestamp' => $timestamp + 1,
                'amount'    => $ret_amt
            ];
            $lifetime_credit -= $ret_amt;
        }
    }

    foreach ($payments as $pm) {
        $timestamp = strtotime($pm['payment_date'] . ' ' . $pm['payment_time']);
        $amt = (float)$pm['amount'];
        $events[] = [
            'type'      => 'payment',
            'timestamp' => $timestamp,
            'amount'    => $amt
        ];
        $lifetime_paid += $amt;
    }

    $lifetime_credit = max(0.00, $lifetime_credit);
    $lifetime_due = max(0.00, $lifetime_credit - $lifetime_paid);

    // If lifetime balance is completely paid off, summary cards must be 0.00
    if ($lifetime_due <= 0.0001) {
        return [
            'total_credit'    => 0.00,
            'total_paid'      => 0.00,
            'due_amount'      => 0.00,
            'lifetime_credit' => $lifetime_credit,
            'lifetime_paid'   => $lifetime_paid,
            'lifetime_due'    => 0.00
        ];
    }

    // Sort events chronologically to find the active cycle since last zero balance
    usort($events, function($a, $b) {
        if ($a['timestamp'] === $b['timestamp']) {
            $type_order = ['credit' => 1, 'return' => 2, 'payment' => 3];
            $order_a = $type_order[$a['type']] ?? 2;
            $order_b = $type_order[$b['type']] ?? 2;
            return $order_a <=> $order_b;
        }
        return $a['timestamp'] <=> $b['timestamp'];
    });

    $running_balance = 0.00;
    $cycle_credit = 0.00;
    $cycle_paid = 0.00;

    foreach ($events as $ev) {
        if ($ev['type'] === 'credit') {
            $running_balance += $ev['amount'];
            $cycle_credit += $ev['amount'];
        } elseif ($ev['type'] === 'return') {
            $running_balance -= $ev['amount'];
            $cycle_credit -= $ev['amount'];
        } elseif ($ev['type'] === 'payment') {
            $running_balance -= $ev['amount'];
            $cycle_paid += $ev['amount'];
        }

        // When running balance reaches zero, the previous credit cycle is settled
        if ($running_balance <= 0.0001) {
            $running_balance = 0.00;
            $cycle_credit = 0.00;
            $cycle_paid = 0.00;
        }
    }

    $active_credit = max(0.00, $cycle_credit);
    $active_paid = max(0.00, $cycle_paid);
    $active_due = max(0.00, $active_credit - $active_paid);

    return [
        'total_credit'    => $active_credit,
        'total_paid'      => $active_paid,
        'due_amount'      => $active_due,
        'lifetime_credit' => $lifetime_credit,
        'lifetime_paid'   => $lifetime_paid,
        'lifetime_due'    => $lifetime_due
    ];
}

/**
 * Retrieves the latest Zakat summary status for the dashboard
 *
 * @param PDO $pdo
 * @return array
 */
function getZakatDashboardSummary($pdo) {
    try {
        $stmt = $pdo->query("SELECT z.*, 
            COALESCE((SELECT SUM(amount) FROM zakat_payments WHERE zakat_record_id = z.id), 0.00) AS total_paid
            FROM zakat_records z 
            ORDER BY z.zakat_year DESC, z.calculation_date DESC 
            LIMIT 1");
        $rec = $stmt->fetch();
        if (!$rec) {
            return [
                'has_record'    => false,
                'zakat_year'    => null,
                'status'        => 'not_calculated',
                'status_label'  => 'Not Calculated',
                'zakat_due'     => 0.00,
                'total_paid'    => 0.00,
                'remaining_due' => 0.00
            ];
        }

        $due = (float)$rec['zakat_due'];
        $paid = (float)$rec['total_paid'];
        $remaining = max(0.00, $due - $paid);
        $is_below = ($rec['nisab_status'] === 'below' || $due <= 0.0001);

        if ($is_below) {
            $status = 'below_nisab';
            $status_label = 'Below Nisab';
        } elseif ($remaining <= 0.0001) {
            $status = 'paid';
            $status_label = 'Paid / Cleared';
        } elseif ($paid > 0.0001) {
            $status = 'partially_paid';
            $status_label = 'Partially Paid';
        } else {
            $status = 'due';
            $status_label = 'Zakat Due';
        }

        return [
            'has_record'        => true,
            'id'                => (int)$rec['id'],
            'zakat_year'        => (int)$rec['zakat_year'],
            'calculation_date'  => $rec['calculation_date'],
            'status'            => $status,
            'status_label'      => $status_label,
            'net_zakatable'     => (float)$rec['net_zakatable_amount'],
            'zakat_due'         => $due,
            'total_paid'        => $paid,
            'remaining_due'     => $remaining
        ];
    } catch (PDOException $e) {
        return [
            'has_record'    => false,
            'zakat_year'    => null,
            'status'        => 'not_calculated',
            'status_label'  => 'Not Calculated',
            'zakat_due'     => 0.00,
            'total_paid'    => 0.00,
            'remaining_due' => 0.00
        ];
    }
}

/**
 * Retrieves summary metrics for Temporary Customer Bills and updates expired records
 *
 * @param PDO $pdo
 * @return array
 */
function getTemporaryBillsSummary($pdo) {
    try {
        // Automatically expire bills older than 10 days
        $pdo->exec("UPDATE temporary_bills 
                    SET status = 'expired' 
                    WHERE status = 'pending' 
                      AND (expires_at < NOW() OR created_at < DATE_SUB(NOW(), INTERVAL 10 DAY))");

        $stmt = $pdo->query("SELECT 
            COUNT(id) AS active_count,
            COALESCE(SUM(quantity), 0) AS active_qty,
            COALESCE(SUM(total_amount), 0.00) AS active_amount
            FROM temporary_bills 
            WHERE status = 'pending'");
        $row = $stmt->fetch();

        return [
            'active_count'  => (int)($row['active_count'] ?? 0),
            'active_qty'    => (int)($row['active_qty'] ?? 0),
            'active_amount' => (float)($row['active_amount'] ?? 0.00)
        ];
    } catch (PDOException $e) {
        return [
            'active_count'  => 0,
            'active_qty'    => 0,
            'active_amount' => 0.00
        ];
    }
}
?>

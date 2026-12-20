<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/db.php';

$pdo->exec("
    CREATE TABLE IF NOT EXISTS auth_users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        role ENUM('CUSTOMER', 'RESTAURANT') NOT NULL,
        email VARCHAR(254) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        first_name VARCHAR(80) NOT NULL,
        customer_id BIGINT UNSIGNED NULL,
        restaurant_id BIGINT UNSIGNED NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_auth_users_email (email),
        UNIQUE KEY uq_auth_users_customer (customer_id),
        KEY idx_auth_users_restaurant (restaurant_id),
        CONSTRAINT fk_auth_users_customer FOREIGN KEY (customer_id)
            REFERENCES customers (id) ON DELETE CASCADE,
        CONSTRAINT fk_auth_users_restaurant FOREIGN KEY (restaurant_id)
            REFERENCES restaurants (id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$column = $pdo->query(
    "SELECT COUNT(*)
     FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'auth_users'
       AND COLUMN_NAME = 'loyalty_terms_accepted_at'"
)->fetchColumn();
if ((int) $column === 0) {
    $pdo->exec('ALTER TABLE auth_users ADD COLUMN loyalty_terms_accepted_at DATETIME NULL AFTER restaurant_id');
}

$pdo->exec("
    ALTER TABLE auth_users
    MODIFY role ENUM('CUSTOMER', 'RESTAURANT', 'SUPER_ADMIN', 'EMPLOYEE') NOT NULL
");

$employeeTypeColumn = $pdo->query(
    "SELECT COUNT(*)
     FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'auth_users'
       AND COLUMN_NAME = 'employee_type'"
)->fetchColumn();
if ((int) $employeeTypeColumn === 0) {
    $pdo->exec("
        ALTER TABLE auth_users
        ADD COLUMN employee_type ENUM('MANAGER', 'SERVER', 'DELIVERY') NULL AFTER role
    ");
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS employee_account_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        email VARCHAR(254) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        first_name VARCHAR(80) NOT NULL,
        employee_type ENUM('MANAGER', 'SERVER', 'DELIVERY') NOT NULL,
        restaurant_id BIGINT UNSIGNED NOT NULL,
        requested_by BIGINT UNSIGNED NULL,
        status ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
        reviewed_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_employee_requests_status (status, created_at),
        KEY idx_employee_requests_email (email),
        CONSTRAINT fk_employee_requests_restaurant FOREIGN KEY (restaurant_id)
            REFERENCES restaurants (id) ON DELETE CASCADE,
        CONSTRAINT fk_employee_requests_requester FOREIGN KEY (requested_by)
            REFERENCES auth_users (id) ON DELETE SET NULL,
        CONSTRAINT fk_employee_requests_reviewer FOREIGN KEY (reviewed_by)
            REFERENCES auth_users (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$requesterColumn = $pdo->query(
    "SELECT COUNT(*)
     FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'employee_account_requests'
       AND COLUMN_NAME = 'requested_by'"
)->fetchColumn();
if ((int) $requesterColumn === 0) {
    $pdo->exec('ALTER TABLE employee_account_requests ADD COLUMN requested_by BIGINT UNSIGNED NULL AFTER restaurant_id');
}

$requesterConstraint = $pdo->query(
    "SELECT COUNT(*)
     FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE()
       AND TABLE_NAME = 'employee_account_requests'
       AND CONSTRAINT_NAME = 'fk_employee_requests_requester'"
)->fetchColumn();
if ((int) $requesterConstraint === 0) {
    $pdo->exec(
        'ALTER TABLE employee_account_requests
         ADD CONSTRAINT fk_employee_requests_requester FOREIGN KEY (requested_by)
         REFERENCES auth_users (id) ON DELETE SET NULL'
    );
}

$pdo->exec("
    CREATE TABLE IF NOT EXISTS admin_product_change_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        request_type ENUM('CREATE_PRODUCT', 'UPDATE_PRODUCT') NOT NULL,
        restaurant_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NULL,
        requested_by BIGINT UNSIGNED NOT NULL,
        details_json LONGTEXT NOT NULL,
        status ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
        reviewed_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        PRIMARY KEY (id),
        KEY idx_product_change_requests_status (status, created_at),
        KEY idx_product_change_requests_restaurant (restaurant_id),
        KEY idx_product_change_requests_product (product_id),
        CONSTRAINT fk_product_change_requests_restaurant FOREIGN KEY (restaurant_id)
            REFERENCES restaurants (id) ON DELETE CASCADE,
        CONSTRAINT fk_product_change_requests_product FOREIGN KEY (product_id)
            REFERENCES products (id) ON DELETE SET NULL,
        CONSTRAINT fk_product_change_requests_requester FOREIGN KEY (requested_by)
            REFERENCES auth_users (id) ON DELETE CASCADE,
        CONSTRAINT fk_product_change_requests_reviewer FOREIGN KEY (reviewed_by)
            REFERENCES auth_users (id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

echo "Migration d’authentification appliquée.\n";

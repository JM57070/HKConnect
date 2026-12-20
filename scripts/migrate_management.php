<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/db.php';

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS restaurant_loyalty_settings (
        restaurant_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        earning_basis VARCHAR(10) NOT NULL DEFAULT \'ORDER\',
        threshold INT UNSIGNED NOT NULL DEFAULT 5,
        reward_label VARCHAR(140) NULL,
        eligible_product_ids TEXT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_loyalty_settings_restaurant
            FOREIGN KEY (restaurant_id) REFERENCES restaurants(id)
            ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS loyalty_transactions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        restaurant_id BIGINT UNSIGNED NOT NULL,
        customer_id BIGINT UNSIGNED NOT NULL,
        order_id BIGINT UNSIGNED NULL,
        transaction_type VARCHAR(10) NOT NULL,
        earning_basis VARCHAR(10) NOT NULL,
        units INT UNSIGNED NOT NULL,
        reward_label VARCHAR(140) NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_loyalty_order_earning (order_id, transaction_type),
        KEY idx_loyalty_customer (restaurant_id, customer_id, created_at),
        CONSTRAINT fk_loyalty_tx_restaurant
            FOREIGN KEY (restaurant_id) REFERENCES restaurants(id)
            ON DELETE CASCADE,
        CONSTRAINT fk_loyalty_tx_customer
            FOREIGN KEY (customer_id) REFERENCES customers(id)
            ON DELETE CASCADE,
        CONSTRAINT fk_loyalty_tx_order
            FOREIGN KEY (order_id) REFERENCES orders(id)
            ON DELETE SET NULL,
        CONSTRAINT fk_loyalty_tx_user
            FOREIGN KEY (created_by) REFERENCES auth_users(id)
            ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$pdo->exec(
    'INSERT INTO restaurant_loyalty_settings (restaurant_id)
     SELECT id FROM restaurants
     ON DUPLICATE KEY UPDATE restaurant_id = VALUES(restaurant_id)'
);

echo "Migration gestion appliquee.\n";

<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_common.php';

header('Content-Type: application/json; charset=utf-8');
$method = $_SERVER['REQUEST_METHOD'];
$user = auth_require_user($pdo);
$isSuperAdmin = $user['role'] === 'SUPER_ADMIN';
if (!$isSuperAdmin && $user['role'] !== 'RESTAURANT') {
    auth_json_error(403, 'Accès interdit.');
}

$resolveRestaurantId = static function ($requestedId) use ($pdo): int {
    $restaurantId = filter_var($requestedId, FILTER_VALIDATE_INT);
    if ($restaurantId === false || $restaurantId === null || $restaurantId <= 0) {
        auth_json_error(422, 'Sélectionnez un restaurant valide.');
    }

    $restaurantQuery = $pdo->prepare('SELECT id FROM restaurants WHERE id = :id LIMIT 1');
    $restaurantQuery->execute(['id' => $restaurantId]);
    if (!$restaurantQuery->fetchColumn()) {
        auth_json_error(404, 'Restaurant introuvable.');
    }

    return (int) $restaurantId;
};

if ($method === 'GET' && ($_GET['scope'] ?? '') === 'restaurants') {
    if (!$isSuperAdmin) {
        auth_json_error(403, 'Accès interdit.');
    }
    $restaurantsQuery = $pdo->query('SELECT id, slug, name FROM restaurants ORDER BY name, id');
    echo json_encode([
        'restaurants' => array_map(static fn(array $restaurant): array => [
            'id' => (int) $restaurant['id'],
            'slug' => (string) $restaurant['slug'],
            'name' => (string) $restaurant['name'],
        ], $restaurantsQuery->fetchAll()),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$restaurantId = $isSuperAdmin
    ? null
    : $user['restaurant_id'];
if ($isSuperAdmin && $method === 'GET') {
    $restaurantId = $resolveRestaurantId($_GET['restaurant_id'] ?? null);
} elseif (!$isSuperAdmin && $restaurantId === null) {
    auth_json_error(403, 'Aucun restaurant n’est associé à ce compte.');
}

if ($method === 'GET') {
    $summary = $pdo->prepare(
        "SELECT
            SUM(CASE WHEN DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS today_orders,
            SUM(CASE WHEN DATE(o.created_at) = CURDATE() AND o.status <> 'CANCELLED' THEN o.total_cents ELSE 0 END) AS today_revenue_cents,
            SUM(CASE WHEN DATE(o.created_at) = CURDATE() AND o.status <> 'CANCELLED' THEN o.commission_cents ELSE 0 END) AS today_commission_cents,
            SUM(CASE WHEN o.status IN ('PENDING', 'ACCEPTED', 'PREPARING', 'READY') THEN 1 ELSE 0 END) AS open_orders,
            COUNT(DISTINCT o.customer_id) AS customers,
            SUM(CASE WHEN o.customer_id IS NULL OR NOT EXISTS (
                SELECT 1 FROM auth_users u WHERE u.customer_id = o.customer_id AND u.role = 'CUSTOMER'
            ) THEN 1 ELSE 0 END) AS guest_orders
         FROM orders o
         WHERE o.restaurant_id = :restaurant_id"
    );
    $summary->execute(['restaurant_id' => $restaurantId]);
    $metrics = $summary->fetch() ?: [];

    $productsQuery = $pdo->prepare(
        'SELECT p.id, p.name, p.price_cents, p.is_available, c.name AS category_name
         FROM products p
         JOIN categories c ON c.id = p.category_id
         WHERE p.restaurant_id = :restaurant_id
         ORDER BY c.sort_order, p.sort_order, p.id'
    );
    $productsQuery->execute(['restaurant_id' => $restaurantId]);

    $categoriesQuery = $pdo->prepare(
        'SELECT id, name
         FROM categories
         WHERE restaurant_id = :restaurant_id
         ORDER BY sort_order, id'
    );
    $categoriesQuery->execute(['restaurant_id' => $restaurantId]);

    $restaurantQuery = $pdo->prepare(
        'SELECT id, slug, name, is_open, closing_time, prep_minutes_default, delivery_enabled
         FROM restaurants
         WHERE id = :restaurant_id
         LIMIT 1'
    );
    $restaurantQuery->execute(['restaurant_id' => $restaurantId]);
    $restaurant = $restaurantQuery->fetch();
    if (!$restaurant) {
        auth_json_error(404, 'Restaurant introuvable.');
    }

    $loyaltyQuery = $pdo->prepare(
        'SELECT enabled, earning_basis, threshold, reward_label, eligible_product_ids
         FROM restaurant_loyalty_settings
         WHERE restaurant_id = :restaurant_id
         LIMIT 1'
    );
    $loyaltyQuery->execute(['restaurant_id' => $restaurantId]);
    $loyalty = $loyaltyQuery->fetch();
    if (!$loyalty) {
        auth_json_error(500, 'La configuration de fidélité manque. Exécutez scripts/migrate_management.php.');
    }

    $customerQuery = $pdo->prepare(
        'SELECT c.id, c.first_name, u.email,
                COUNT(DISTINCT o.id) AS order_count,
                COALESCE(SUM(CASE WHEN o.status <> \'CANCELLED\' THEN o.total_cents ELSE 0 END), 0) AS spend_cents,
                MAX(o.created_at) AS last_order,
                COALESCE(MAX(loyalty.order_units), 0) AS stamp_orders,
                COALESCE(MAX(loyalty.item_units), 0) AS stamp_items
         FROM customers c
         JOIN orders o ON o.customer_id = c.id AND o.restaurant_id = :restaurant_id
         LEFT JOIN auth_users u ON u.customer_id = c.id AND u.role = \'CUSTOMER\'
         LEFT JOIN (
            SELECT customer_id,
                   SUM(CASE WHEN earning_basis = \'ORDER\'
                       THEN CASE WHEN transaction_type = \'EARN\' THEN units ELSE -units END ELSE 0 END) AS order_units,
                   SUM(CASE WHEN earning_basis = \'ITEM\'
                       THEN CASE WHEN transaction_type = \'EARN\' THEN units ELSE -units END ELSE 0 END) AS item_units
            FROM loyalty_transactions
            WHERE restaurant_id = :loyalty_restaurant_id
            GROUP BY customer_id
         ) loyalty ON loyalty.customer_id = c.id
         GROUP BY c.id, c.first_name, u.email
         ORDER BY last_order DESC
         LIMIT 100'
    );
    $customerQuery->execute([
        'restaurant_id' => $restaurantId,
        'loyalty_restaurant_id' => $restaurantId,
    ]);

    $memberQuery = $pdo->prepare(
        'SELECT COUNT(DISTINCT u.id)
         FROM auth_users u
         JOIN orders o ON o.customer_id = u.customer_id AND o.restaurant_id = :restaurant_id
         WHERE u.role = \'CUSTOMER\' AND u.loyalty_terms_accepted_at IS NOT NULL'
    );
    $memberQuery->execute(['restaurant_id' => $restaurantId]);

    $redemptionsQuery = $pdo->prepare(
        'SELECT COUNT(*)
         FROM loyalty_transactions
         WHERE restaurant_id = :restaurant_id AND transaction_type = \'REDEEM\''
    );
    $redemptionsQuery->execute(['restaurant_id' => $restaurantId]);

    $statsQuery = $pdo->prepare(
        'SELECT DATE(created_at) AS order_date,
                COUNT(*) AS order_count,
                COALESCE(SUM(CASE WHEN status <> \'CANCELLED\' THEN total_cents ELSE 0 END), 0) AS revenue_cents,
                COALESCE(SUM(CASE WHEN status <> \'CANCELLED\' THEN commission_cents ELSE 0 END), 0) AS commission_cents
         FROM orders
         WHERE restaurant_id = :restaurant_id
           AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
         GROUP BY DATE(created_at)
         ORDER BY order_date'
    );
    $statsQuery->execute(['restaurant_id' => $restaurantId]);
    $eligibleProducts = json_decode((string) ($loyalty['eligible_product_ids'] ?? '[]'), true);
    if (!is_array($eligibleProducts)) {
        error_log('HKconnect loyalty settings contain invalid eligible product IDs.');
        auth_json_error(500, 'La sélection des produits fidélité est invalide.');
    }

    echo json_encode([
        'restaurant' => [
            'id' => (int) $restaurant['id'],
            'slug' => (string) $restaurant['slug'],
            'name' => (string) $restaurant['name'],
            'is_open' => (bool) $restaurant['is_open'],
            'closing_time' => $restaurant['closing_time'],
            'prep_minutes_default' => (int) $restaurant['prep_minutes_default'],
            'delivery_enabled' => (bool) $restaurant['delivery_enabled'],
        ],
        'loyalty' => [
            'enabled' => (bool) $loyalty['enabled'],
            'earning_basis' => (string) $loyalty['earning_basis'],
            'threshold' => (int) $loyalty['threshold'],
            'reward_label' => $loyalty['reward_label'],
            'eligible_product_ids' => array_map('intval', $eligibleProducts),
            'members_count' => (int) $memberQuery->fetchColumn(),
            'redemptions_count' => (int) $redemptionsQuery->fetchColumn(),
        ],
        'metrics' => [
            'today_orders' => (int) ($metrics['today_orders'] ?? 0),
            'today_revenue_cents' => (int) ($metrics['today_revenue_cents'] ?? 0),
            'today_commission_cents' => (int) ($metrics['today_commission_cents'] ?? 0),
            'open_orders' => (int) ($metrics['open_orders'] ?? 0),
            'customers' => (int) ($metrics['customers'] ?? 0),
            'guest_orders' => (int) ($metrics['guest_orders'] ?? 0),
        ],
        'products' => array_map(static fn(array $product): array => [
            'id' => (int) $product['id'],
            'name' => $product['name'],
            'category_name' => $product['category_name'],
            'price_cents' => (int) $product['price_cents'],
            'is_available' => (bool) $product['is_available'],
        ], $productsQuery->fetchAll()),
        'categories' => array_map(static fn(array $category): array => [
            'id' => (int) $category['id'],
            'name' => $category['name'],
        ], $categoriesQuery->fetchAll()),
        'customers' => array_map(static fn(array $customer): array => [
            'id' => (int) $customer['id'],
            'first_name' => (string) $customer['first_name'],
            'email' => $customer['email'] === null ? null : (string) $customer['email'],
            'order_count' => (int) $customer['order_count'],
            'spend_cents' => (int) $customer['spend_cents'],
            'stamp_orders' => (int) $customer['stamp_orders'],
            'stamp_items' => (int) $customer['stamp_items'],
            'last_order' => (string) $customer['last_order'],
        ], $customerQuery->fetchAll()),
        'stats' => array_map(static fn(array $day): array => [
            'date' => (string) $day['order_date'],
            'orders' => (int) $day['order_count'],
            'revenue_cents' => (int) $day['revenue_cents'],
            'commission_cents' => (int) $day['commission_cents'],
        ], $statsQuery->fetchAll()),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    auth_json_error(405, 'Méthode non autorisée.');
}

auth_require_csrf();
$payload = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($payload)) {
    auth_json_error(400, 'Payload JSON invalide.');
}
if ($isSuperAdmin) {
    $restaurantId = $resolveRestaurantId($payload['restaurant_id'] ?? null);
}

$action = (string) ($payload['action'] ?? '');
if ($action === 'update-settings') {
    $isOpen = $payload['is_open'] ?? null;
    $deliveryEnabled = $payload['delivery_enabled'] ?? null;
    $closingTime = is_string($payload['closing_time'] ?? null) ? $payload['closing_time'] : '';
    $prepMinutes = filter_var($payload['prep_minutes_default'] ?? null, FILTER_VALIDATE_INT);
    if (
        !is_bool($isOpen) || !is_bool($deliveryEnabled)
        || ($closingTime !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $closingTime))
        || $prepMinutes === false || $prepMinutes === null || $prepMinutes < 1 || $prepMinutes > 240
    ) {
        auth_json_error(422, 'Vérifiez les horaires, le délai de préparation et les options de commande.');
    }

    $update = $pdo->prepare(
        'UPDATE restaurants
         SET is_open = :is_open,
             delivery_enabled = :delivery_enabled,
             closing_time = :closing_time,
             prep_minutes_default = :prep_minutes_default
         WHERE id = :restaurant_id'
    );
    $update->execute([
        'is_open' => $isOpen ? 1 : 0,
        'delivery_enabled' => $deliveryEnabled ? 1 : 0,
        'closing_time' => $closingTime !== '' ? $closingTime : null,
        'prep_minutes_default' => $prepMinutes,
        'restaurant_id' => $restaurantId,
    ]);

    echo json_encode(['saved' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'save-loyalty') {
    $enabled = $payload['enabled'] ?? null;
    $basis = is_string($payload['earning_basis'] ?? null) ? $payload['earning_basis'] : '';
    $threshold = filter_var($payload['threshold'] ?? null, FILTER_VALIDATE_INT);
    $rewardLabel = trim(is_string($payload['reward_label'] ?? null) ? $payload['reward_label'] : '');
    $productIds = $payload['eligible_product_ids'] ?? [];
    if (
        !is_bool($enabled) || !in_array($basis, ['ORDER', 'ITEM'], true)
        || $threshold === false || $threshold === null || $threshold < 1 || $threshold > 100
        || strlen($rewardLabel) > 140 || !is_array($productIds)
        || ($enabled && $rewardLabel === '')
    ) {
        auth_json_error(422, 'Vérifiez le seuil, la règle de cumul et la récompense.');
    }

    $eligibleIds = [];
    foreach ($productIds as $productIdRaw) {
        $productId = filter_var($productIdRaw, FILTER_VALIDATE_INT);
        if ($productId === false || $productId === null || $productId <= 0) {
            auth_json_error(422, 'La sélection des produits fidélité est invalide.');
        }
        $eligibleIds[] = (int) $productId;
    }
    $eligibleIds = array_values(array_unique($eligibleIds));
    if ($enabled && $basis === 'ITEM' && $eligibleIds === []) {
        auth_json_error(422, 'Choisissez au moins un article éligible à la fidélité.');
    }
    if ($eligibleIds !== []) {
        $placeholders = implode(',', array_fill(0, count($eligibleIds), '?'));
        $eligibleQuery = $pdo->prepare(
            "SELECT COUNT(*) FROM products
             WHERE restaurant_id = ? AND id IN ({$placeholders})"
        );
        $eligibleQuery->execute(array_merge([$restaurantId], $eligibleIds));
        if ((int) $eligibleQuery->fetchColumn() !== count($eligibleIds)) {
            auth_json_error(422, 'Un ou plusieurs articles ne correspondent pas au restaurant sélectionné.');
        }
    }

    $save = $pdo->prepare(
        'INSERT INTO restaurant_loyalty_settings
            (restaurant_id, enabled, earning_basis, threshold, reward_label, eligible_product_ids)
         VALUES
            (:restaurant_id, :enabled, :earning_basis, :threshold, :reward_label, :eligible_product_ids)
         ON DUPLICATE KEY UPDATE
            enabled = VALUES(enabled),
            earning_basis = VALUES(earning_basis),
            threshold = VALUES(threshold),
            reward_label = VALUES(reward_label),
            eligible_product_ids = VALUES(eligible_product_ids)'
    );
    $save->execute([
        'restaurant_id' => $restaurantId,
        'enabled' => $enabled ? 1 : 0,
        'earning_basis' => $basis,
        'threshold' => $threshold,
        'reward_label' => $rewardLabel !== '' ? $rewardLabel : null,
        'eligible_product_ids' => json_encode($eligibleIds, JSON_THROW_ON_ERROR),
    ]);

    echo json_encode(['saved' => true, 'enabled' => $enabled], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'redeem-loyalty') {
    $customerId = filter_var($payload['customer_id'] ?? null, FILTER_VALIDATE_INT);
    if ($customerId === false || $customerId === null || $customerId <= 0) {
        auth_json_error(422, 'Client invalide.');
    }

    $pdo->beginTransaction();
    try {
        $customerQuery = $pdo->prepare('SELECT id FROM customers WHERE id = :id FOR UPDATE');
        $customerQuery->execute(['id' => $customerId]);
        $customer = $customerQuery->fetch();
        if (!$customer) {
            $pdo->rollBack();
            auth_json_error(404, 'Client introuvable.');
        }

        $memberQuery = $pdo->prepare(
            'SELECT id FROM auth_users
             WHERE customer_id = :customer_id
               AND role = \'CUSTOMER\'
               AND loyalty_terms_accepted_at IS NOT NULL
             LIMIT 1'
        );
        $memberQuery->execute(['customer_id' => $customerId]);
        if (!$memberQuery->fetchColumn()) {
            $pdo->rollBack();
            auth_json_error(403, 'Ce client n’est pas inscrit au programme de fidélité.');
        }

        $restaurantOrder = $pdo->prepare(
            'SELECT id FROM orders
             WHERE restaurant_id = :restaurant_id AND customer_id = :customer_id
             LIMIT 1'
        );
        $restaurantOrder->execute(['restaurant_id' => $restaurantId, 'customer_id' => $customerId]);
        if (!$restaurantOrder->fetchColumn()) {
            $pdo->rollBack();
            auth_json_error(404, 'Aucune commande de ce client pour ce restaurant.');
        }

        $settingsQuery = $pdo->prepare(
            'SELECT enabled, earning_basis, threshold, reward_label
             FROM restaurant_loyalty_settings
             WHERE restaurant_id = :restaurant_id
             FOR UPDATE'
        );
        $settingsQuery->execute(['restaurant_id' => $restaurantId]);
        $settings = $settingsQuery->fetch();
        if (!$settings || !(bool) $settings['enabled'] || trim((string) $settings['reward_label']) === '') {
            $pdo->rollBack();
            auth_json_error(409, 'Le programme ou sa récompense n’est pas configuré.');
        }

        $basis = (string) $settings['earning_basis'];
        $balanceQuery = $pdo->prepare(
            'SELECT COALESCE(SUM(CASE WHEN transaction_type = \'EARN\' THEN units ELSE -units END), 0)
             FROM loyalty_transactions
             WHERE restaurant_id = :restaurant_id
               AND customer_id = :customer_id
               AND earning_basis = :earning_basis'
        );
        $balanceQuery->execute([
            'restaurant_id' => $restaurantId,
            'customer_id' => $customerId,
            'earning_basis' => $basis,
        ]);
        $balance = (int) $balanceQuery->fetchColumn();
        $threshold = (int) $settings['threshold'];
        if ($balance < $threshold) {
            $pdo->rollBack();
            auth_json_error(409, 'Le client n’a pas encore atteint le seuil de fidélité.');
        }

        $redeem = $pdo->prepare(
            'INSERT INTO loyalty_transactions
                (restaurant_id, customer_id, transaction_type, earning_basis, units, reward_label, created_by)
             VALUES
                (:restaurant_id, :customer_id, \'REDEEM\', :earning_basis, :units, :reward_label, :created_by)'
        );
        $redeem->execute([
            'restaurant_id' => $restaurantId,
            'customer_id' => $customerId,
            'earning_basis' => $basis,
            'units' => $threshold,
            'reward_label' => $settings['reward_label'],
            'created_by' => $user['id'],
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('HKconnect loyalty redemption failed: ' . get_class($error));
        auth_json_error(500, 'Impossible d’enregistrer la récompense.');
    }

    echo json_encode(['redeemed' => true, 'reward_label' => $settings['reward_label']], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'propose-product-update') {
    $productId = filter_var($payload['product_id'] ?? null, FILTER_VALIDATE_INT);
    $priceCents = filter_var($payload['price_cents'] ?? null, FILTER_VALIDATE_INT);
    $available = $payload['is_available'] ?? null;
    if (
        $productId === false || $productId === null || $productId <= 0
        || $priceCents === false || $priceCents === null || $priceCents < 0 || $priceCents > 999999
        || !is_bool($available)
    ) {
        auth_json_error(422, 'Produit, prix ou disponibilité invalide.');
    }

    $exists = $pdo->prepare(
        'SELECT p.id, p.name, p.price_cents, p.is_available
         FROM products p
         WHERE p.id = :id AND p.restaurant_id = :restaurant_id
         LIMIT 1'
    );
    $exists->execute(['id' => $productId, 'restaurant_id' => $restaurantId]);
    $product = $exists->fetch();
    if (!$product) {
        auth_json_error(404, 'Produit introuvable.');
    }

    $pending = $pdo->prepare(
        'SELECT id
         FROM admin_product_change_requests
         WHERE product_id = :product_id AND request_type = \'UPDATE_PRODUCT\' AND status = \'PENDING\'
         LIMIT 1'
    );
    $pending->execute(['product_id' => $productId]);
    if ($pending->fetchColumn()) {
        auth_json_error(409, 'Une modification de ce produit est déjà en attente de validation.');
    }

    $details = json_encode([
        'product_name' => $product['name'],
        'price_cents' => $priceCents,
        'is_available' => $available,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $insert = $pdo->prepare(
        'INSERT INTO admin_product_change_requests
            (request_type, restaurant_id, product_id, requested_by, details_json)
         VALUES
            (\'UPDATE_PRODUCT\', :restaurant_id, :product_id, :requested_by, :details_json)'
    );
    $insert->execute([
        'restaurant_id' => $restaurantId,
        'product_id' => $productId,
        'requested_by' => $user['id'],
        'details_json' => $details,
    ]);

    echo json_encode(['submitted' => true, 'request_id' => (int) $pdo->lastInsertId()]);
    exit;
}

if ($action === 'propose-product-create') {
    $categoryId = filter_var($payload['category_id'] ?? null, FILTER_VALIDATE_INT);
    $name = trim(is_string($payload['name'] ?? null) ? $payload['name'] : '');
    $description = trim(is_string($payload['description'] ?? null) ? $payload['description'] : '');
    $priceCents = filter_var($payload['price_cents'] ?? null, FILTER_VALIDATE_INT);
    if (
        $categoryId === false || $categoryId === null || $categoryId <= 0
        || $name === '' || strlen($name) > 140
        || strlen($description) > 255
        || $priceCents === false || $priceCents === null || $priceCents < 0 || $priceCents > 999999
    ) {
        auth_json_error(422, 'Catégorie, nom, description ou prix invalide.');
    }

    $categoryQuery = $pdo->prepare(
        'SELECT id, name
         FROM categories
         WHERE id = :id AND restaurant_id = :restaurant_id
         LIMIT 1'
    );
    $categoryQuery->execute(['id' => $categoryId, 'restaurant_id' => $restaurantId]);
    $category = $categoryQuery->fetch();
    if (!$category) {
        auth_json_error(404, 'Catégorie introuvable.');
    }

    $details = json_encode([
        'category_id' => $categoryId,
        'category_name' => $category['name'],
        'name' => $name,
        'description' => $description,
        'price_cents' => $priceCents,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $insert = $pdo->prepare(
        'INSERT INTO admin_product_change_requests
            (request_type, restaurant_id, requested_by, details_json)
         VALUES
            (\'CREATE_PRODUCT\', :restaurant_id, :requested_by, :details_json)'
    );
    $insert->execute([
        'restaurant_id' => $restaurantId,
        'requested_by' => $user['id'],
        'details_json' => $details,
    ]);

    echo json_encode(['submitted' => true, 'request_id' => (int) $pdo->lastInsertId()]);
    exit;
}

auth_json_error(400, 'Action de gestion invalide.');

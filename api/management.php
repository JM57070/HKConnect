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
    $restaurantsQuery = $pdo->query('SELECT id, name FROM restaurants ORDER BY name, id');
    echo json_encode([
        'restaurants' => array_map(static fn(array $restaurant): array => [
            'id' => (int) $restaurant['id'],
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
            SUM(CASE WHEN DATE(created_at) = CURDATE() AND status <> 'CANCELLED' THEN total_cents ELSE 0 END) AS today_revenue_cents,
            SUM(CASE WHEN status IN ('PENDING', 'ACCEPTED', 'PREPARING', 'READY') THEN 1 ELSE 0 END) AS open_orders,
            COUNT(DISTINCT customer_id) AS customers
         FROM orders
         WHERE restaurant_id = :restaurant_id"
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

    echo json_encode([
        'metrics' => [
            'today_orders' => (int) ($metrics['today_orders'] ?? 0),
            'today_revenue_cents' => (int) ($metrics['today_revenue_cents'] ?? 0),
            'open_orders' => (int) ($metrics['open_orders'] ?? 0),
            'customers' => (int) ($metrics['customers'] ?? 0),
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

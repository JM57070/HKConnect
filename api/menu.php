<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Méthode non autorisée']);
    exit;
}

require_once __DIR__ . '/../config/db.php';

$slug = isset($_GET['restaurant']) ? trim((string) $_GET['restaurant']) : 'hk-doner';
$includeUnavailable = isset($_GET['include_unavailable']) && $_GET['include_unavailable'] === '1';

try {
    // 1. Restaurant
    $stmt = $pdo->prepare(
        'SELECT id, slug, name, is_open, closing_time, prep_minutes_default, delivery_enabled
         FROM restaurants
         WHERE slug = :slug
         LIMIT 1'
    );
    $stmt->execute(['slug' => $slug]);
    $restaurant = $stmt->fetch();

    if (!$restaurant) {
        http_response_code(404);
        echo json_encode(['error' => 'Restaurant introuvable']);
        exit;
    }

    $restaurantId = (int) $restaurant['id'];

    // 2. Tables QR actives
    $stmtTables = $pdo->prepare(
        'SELECT id, code, label
         FROM tables_qr
         WHERE restaurant_id = :restaurant_id AND is_active = 1
         ORDER BY code ASC'
    );
    $stmtTables->execute(['restaurant_id' => $restaurantId]);
    $tablesQr = $stmtTables->fetchAll();

    // 3. Catégories
    $stmtCats = $pdo->prepare(
        'SELECT id, name, sort_order
         FROM categories
         WHERE restaurant_id = :restaurant_id
         ORDER BY sort_order ASC, id ASC'
    );
    $stmtCats->execute(['restaurant_id' => $restaurantId]);
    $categories = $stmtCats->fetchAll();

    // 4. Produits
    $sqlProducts =
        'SELECT id, category_id, name, description, price_cents, badge, allergens, is_available, sort_order
         FROM products
         WHERE restaurant_id = :restaurant_id';

    if (!$includeUnavailable) {
        $sqlProducts .= ' AND is_available = 1';
    }
    $sqlProducts .= ' ORDER BY sort_order ASC, id ASC';

    $stmtProducts = $pdo->prepare($sqlProducts);
    $stmtProducts->execute(['restaurant_id' => $restaurantId]);
    $products = $stmtProducts->fetchAll();

    if ($products === []) {
        echo json_encode([
            'restaurant' => [
                'id' => $restaurantId,
                'slug' => $restaurant['slug'],
                'name' => $restaurant['name'],
                'is_open' => (bool) $restaurant['is_open'],
                'closing_time' => $restaurant['closing_time'],
                'prep_minutes_default' => (int) $restaurant['prep_minutes_default'],
                'delivery_enabled' => (bool) $restaurant['delivery_enabled'],
            ],
            'fulfillment_modes' => [
                ['code' => 'A_EMPORTER', 'label' => 'À EMPORTER', 'enabled' => true],
                ['code' => 'SUR_PLACE', 'label' => 'SUR PLACE', 'enabled' => true],
                ['code' => 'LIVRAISON_BIENTOT', 'label' => 'LIVRAISON BIENTÔT', 'enabled' => (bool) $restaurant['delivery_enabled']],
            ],
            'tables_qr' => $tablesQr,
            'categories' => [],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 5. Groupes d'options de tous les produits chargés
    $productIds = array_map(static fn(array $p): int => (int) $p['id'], $products);
    $placeholders = implode(',', array_fill(0, count($productIds), '?'));

    $stmtGroups = $pdo->prepare(
        "SELECT id, product_id, name, min_select, max_select, is_required, sort_order
         FROM option_groups
         WHERE product_id IN ({$placeholders})
         ORDER BY sort_order ASC, id ASC"
    );
    $stmtGroups->execute($productIds);
    $optionGroups = $stmtGroups->fetchAll();

    // 6. Options (items) de tous les groupes
    $itemsByGroup = [];
    if ($optionGroups !== []) {
        $groupIds = array_map(static fn(array $g): int => (int) $g['id'], $optionGroups);
        $groupPlaceholders = implode(',', array_fill(0, count($groupIds), '?'));

        $sqlItems =
            "SELECT id, option_group_id, name, price_delta_cents, is_available
             FROM option_items
             WHERE option_group_id IN ({$groupPlaceholders})";

        if (!$includeUnavailable) {
            $sqlItems .= ' AND is_available = 1';
        }
        $sqlItems .= ' ORDER BY id ASC';

        $stmtItems = $pdo->prepare($sqlItems);
        $stmtItems->execute($groupIds);

        foreach ($stmtItems->fetchAll() as $item) {
            $gid = (int) $item['option_group_id'];
            $itemsByGroup[$gid][] = [
                'id' => (int) $item['id'],
                'name' => $item['name'],
                'price_delta_cents' => (int) $item['price_delta_cents'],
                'is_available' => (bool) $item['is_available'],
            ];
        }
    }

    // Indexation des groupes par produit
    $groupsByProduct = [];
    foreach ($optionGroups as $group) {
        $pid = (int) $group['product_id'];
        $gid = (int) $group['id'];
        $groupsByProduct[$pid][] = [
            'id' => $gid,
            'name' => $group['name'],
            'min_select' => (int) $group['min_select'],
            'max_select' => (int) $group['max_select'],
            'is_required' => (bool) $group['is_required'],
            'items' => $itemsByGroup[$gid] ?? [],
        ];
    }

    // Indexation des produits par catégorie
    $productsByCategory = [];
    foreach ($products as $product) {
        $cid = (int) $product['category_id'];
        $pid = (int) $product['id'];
        $productsByCategory[$cid][] = [
            'id' => $pid,
            'name' => $product['name'],
            'description' => $product['description'],
            'price_cents' => (int) $product['price_cents'],
            'badge' => $product['badge'],
            'allergens' => $product['allergens'],
            'is_available' => (bool) $product['is_available'],
            'option_groups' => $groupsByProduct[$pid] ?? [],
        ];
    }

    // Assemblage final
    $tree = [];
    foreach ($categories as $category) {
        $cid = (int) $category['id'];
        $tree[] = [
            'id' => $cid,
            'name' => $category['name'],
            'products' => $productsByCategory[$cid] ?? [],
        ];
    }

    echo json_encode([
        'restaurant' => [
            'id' => $restaurantId,
            'slug' => $restaurant['slug'],
            'name' => $restaurant['name'],
            'is_open' => (bool) $restaurant['is_open'],
            'closing_time' => $restaurant['closing_time'],
            'prep_minutes_default' => (int) $restaurant['prep_minutes_default'],
            'delivery_enabled' => (bool) $restaurant['delivery_enabled'],
        ],
        'fulfillment_modes' => [
            ['code' => 'A_EMPORTER', 'label' => 'À EMPORTER', 'enabled' => true],
            ['code' => 'SUR_PLACE', 'label' => 'SUR PLACE', 'enabled' => true],
            ['code' => 'LIVRAISON_BIENTOT', 'label' => 'LIVRAISON BIENTÔT', 'enabled' => (bool) $restaurant['delivery_enabled']],
        ],
        'tables_qr' => $tablesQr,
        'categories' => $tree,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Erreur lors du chargement du menu']);
}
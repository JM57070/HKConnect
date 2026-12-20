<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Idempotency-Key');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Méthode non autorisée']);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_common.php';

$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody ?: '', true);

if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['error' => 'Payload JSON invalide']);
    exit;
}

$authUser = auth_current_user($pdo);
if ($authUser !== null && $authUser['role'] === 'CUSTOMER') {
    auth_require_csrf();
}

$restaurantSlug = trim((string) ($data['restaurant'] ?? 'hk-doner'));
$firstName = $authUser !== null && $authUser['role'] === 'CUSTOMER'
    ? $authUser['first_name']
    : trim((string) ($data['customer_first_name'] ?? ''));
$phoneRaw = isset($data['customer_phone']) ? trim((string) $data['customer_phone']) : '';
$fulfillmentType = (string) ($data['fulfillment_type'] ?? 'A_EMPORTER');
$tableCode = isset($data['table_code']) ? trim((string) $data['table_code']) : '';
$slotType = (string) ($data['slot_type'] ?? 'ASAP');
$scheduledFor = isset($data['scheduled_for']) && $data['scheduled_for'] !== '' ? (string) $data['scheduled_for'] : null;
$itemsInput = $data['items'] ?? null;

$headerIdempotency = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
$idempotencyKey = trim((string) ($data['idempotency_key'] ?? $headerIdempotency));

if ($firstName === '') {
    http_response_code(422);
    echo json_encode(['error' => 'Le prénom est obligatoire']);
    exit;
}

if ($idempotencyKey === '' || strlen($idempotencyKey) > 64) {
    http_response_code(422);
    echo json_encode(['error' => 'idempotency_key invalide ou manquante']);
    exit;
}

$allowedModes = ['A_EMPORTER', 'SUR_PLACE', 'LIVRAISON_BIENTOT'];
if (!in_array($fulfillmentType, $allowedModes, true)) {
    http_response_code(422);
    echo json_encode(['error' => 'Mode de retrait invalide']);
    exit;
}

$allowedSlots = ['ASAP', 'SCHEDULED'];
if (!in_array($slotType, $allowedSlots, true)) {
    http_response_code(422);
    echo json_encode(['error' => 'Créneau invalide']);
    exit;
}

if (!is_array($itemsInput) || $itemsInput === []) {
    http_response_code(422);
    echo json_encode(['error' => 'Le panier est vide']);
    exit;
}

try {
    // 1. Restaurant
    $stmtResto = $pdo->prepare(
        'SELECT id, slug, name, is_open, delivery_enabled
         FROM restaurants
         WHERE slug = :slug
         LIMIT 1'
    );
    $stmtResto->execute(['slug' => $restaurantSlug]);
    $restaurant = $stmtResto->fetch();

    if (!$restaurant) {
        http_response_code(404);
        echo json_encode(['error' => 'Restaurant introuvable']);
        exit;
    }

    $restaurantId = (int) $restaurant['id'];

    if (!(bool) $restaurant['is_open']) {
        http_response_code(409);
        echo json_encode(['error' => 'Le restaurant est actuellement fermé']);
        exit;
    }

    if ($fulfillmentType === 'LIVRAISON_BIENTOT' && !(bool) $restaurant['delivery_enabled']) {
        http_response_code(409);
        echo json_encode(['error' => 'La livraison n’est pas encore active']);
        exit;
    }

    // 2. Table QR si SUR_PLACE
    $tableQrId = null;
    if ($fulfillmentType === 'SUR_PLACE') {
        if ($tableCode === '') {
            http_response_code(422);
            echo json_encode(['error' => 'Le code de table est requis pour SUR_PLACE']);
            exit;
        }
        $stmtTable = $pdo->prepare(
            'SELECT id FROM tables_qr
             WHERE restaurant_id = :restaurant_id AND code = :code AND is_active = 1
             LIMIT 1'
        );
        $stmtTable->execute(['restaurant_id' => $restaurantId, 'code' => $tableCode]);
        $tableRow = $stmtTable->fetch();
        if (!$tableRow) {
            http_response_code(422);
            echo json_encode(['error' => 'Table QR introuvable ou inactive']);
            exit;
        }
        $tableQrId = (int) $tableRow['id'];
    }

    // 3. Vérification idempotence avant transaction
    $stmtExisting = $pdo->prepare(
        'SELECT id, order_number, status, subtotal_cents, commission_cents, total_cents, payment_status
         FROM orders
         WHERE idempotency_key = :idempotency_key
         LIMIT 1'
    );
    $stmtExisting->execute(['idempotency_key' => $idempotencyKey]);
    $existingOrder = $stmtExisting->fetch();

    if ($existingOrder) {
        http_response_code(200);
        echo json_encode([
            'idempotent_replay' => true,
            'order' => $existingOrder,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Préparations hors boucle
    $stmtProduct = $pdo->prepare(
        'SELECT id, name, price_cents, is_available
         FROM products
         WHERE id = :id AND restaurant_id = :restaurant_id
         LIMIT 1'
    );

    $stmtGroups = $pdo->prepare(
        'SELECT id, name, min_select, max_select, is_required
         FROM option_groups
         WHERE product_id = :product_id'
    );

    $stmtOption = $pdo->prepare(
        'SELECT id, option_group_id, name, price_delta_cents, is_available
         FROM option_items
         WHERE id = :id'
    );

    // 4. Recalcul et validation complète côté serveur
    $computedItems = [];
    $subtotalCents = 0;

    foreach ($itemsInput as $index => $line) {
        if (!is_array($line)) {
            http_response_code(422);
            echo json_encode(['error' => "Ligne panier #{$index} invalide"]);
            exit;
        }

        $productId = (int) ($line['product_id'] ?? 0);
        $quantity = (int) ($line['quantity'] ?? 0);
        $selectedOptionIds = $line['option_item_ids'] ?? [];

        if ($productId <= 0 || $quantity <= 0 || $quantity > 50 || !is_array($selectedOptionIds)) {
            http_response_code(422);
            echo json_encode(['error' => "Produit ou quantité invalide sur la ligne #{$index}"]);
            exit;
        }

        $stmtProduct->execute(['id' => $productId, 'restaurant_id' => $restaurantId]);
        $product = $stmtProduct->fetch();

        if (!$product || !(bool) $product['is_available']) {
            http_response_code(409);
            echo json_encode(['error' => "Produit indisponible (ID {$productId})"]);
            exit;
        }

        $stmtGroups->execute(['product_id' => $productId]);
        $groups = $stmtGroups->fetchAll();

        $groupsById = [];
        $countByGroup = [];
        foreach ($groups as $g) {
            $gid = (int) $g['id'];
            $groupsById[$gid] = $g;
            $countByGroup[$gid] = 0;
        }

        $optionSnapshots = [];
        $unitPriceCents = (int) $product['price_cents'];

        foreach ($selectedOptionIds as $optIdRaw) {
            $optId = (int) $optIdRaw;
            $stmtOption->execute(['id' => $optId]);
            $opt = $stmtOption->fetch();

            if (!$opt || !(bool) $opt['is_available']) {
                http_response_code(409);
                echo json_encode(['error' => "Option indisponible (ID {$optId})"]);
                exit;
            }

            $gid = (int) $opt['option_group_id'];
            if (!isset($groupsById[$gid])) {
                http_response_code(422);
                echo json_encode(['error' => "Option {$optId} incompatible avec le produit {$productId}"]);
                exit;
            }

            $countByGroup[$gid]++;
            $delta = (int) $opt['price_delta_cents'];
            $unitPriceCents += $delta;

            $optionSnapshots[] = [
                'name' => (string) $opt['name'],
                'price_delta_cents' => $delta,
            ];
        }

        foreach ($groups as $g) {
            $gid = (int) $g['id'];
            $minSelect = (int) $g['min_select'];
            $maxSelect = (int) $g['max_select'];
            $picked = $countByGroup[$gid];

            if ($picked < $minSelect || $picked > $maxSelect) {
                http_response_code(422);
                echo json_encode([
                    'error' => "Sélection invalide pour « {$g['name']} » sur {$product['name']} (attendu {$minSelect} à {$maxSelect})",
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        $subtotalCents += $unitPriceCents * $quantity;

        $computedItems[] = [
            'product_id' => $productId,
            'name' => (string) $product['name'],
            'unit_price_cents' => $unitPriceCents,
            'quantity' => $quantity,
            'options' => $optionSnapshots,
        ];
    }

    $commissionCents = 0;
    $totalCents = $subtotalCents + $commissionCents;

    // Téléphone masqué + hash optionnel (clé HMAC à déplacer en variable d'environnement)
    $phoneMasked = null;
    $customerId = $authUser !== null && $authUser['role'] === 'CUSTOMER'
        ? $authUser['customer_id']
        : null;
    if ($authUser !== null && $authUser['role'] === 'CUSTOMER' && $customerId === null) {
        http_response_code(403);
        echo json_encode(['error' => 'Aucun profil client n’est associé à ce compte.']);
        exit;
    }
    if ($phoneRaw !== '' && ($authUser === null || $authUser['role'] !== 'CUSTOMER')) {
        $digits = preg_replace('/\D+/', '', $phoneRaw) ?? '';
        if ($digits !== '') {
            $phoneMasked = substr($digits, 0, 2) . str_repeat('•', max(0, strlen($digits) - 4)) . substr($digits, -2);
            $hmacSecret = getenv('HKCONNECT_PHONE_SECRET') ?: 'change-me-in-local-env';
            $phoneHash = hash_hmac('sha256', $digits, $hmacSecret);

            $stmtCust = $pdo->prepare('SELECT id FROM customers WHERE phone_hash = :hash LIMIT 1');
            $stmtCust->execute(['hash' => $phoneHash]);
            $cust = $stmtCust->fetch();

            if ($cust) {
                $customerId = (int) $cust['id'];
                $pdo->prepare('UPDATE customers SET stamp_orders = stamp_orders + 1 WHERE id = :id')
                    ->execute(['id' => $customerId]);
            } else {
                $pdo->prepare('INSERT INTO customers (phone_hash, first_name, stamp_orders) VALUES (:hash, :name, 1)')
                    ->execute(['hash' => $phoneHash, 'name' => $firstName]);
                $customerId = (int) $pdo->lastInsertId();
            }
        }
    }

    // 5. Transaction SQL d'insertion
    $pdo->beginTransaction();

    if ($authUser !== null && $authUser['role'] === 'CUSTOMER') {
        $pdo->prepare(
            'UPDATE customers
             SET first_name = :first_name, stamp_orders = stamp_orders + 1
             WHERE id = :id'
        )->execute(['first_name' => $firstName, 'id' => $customerId]);
    }

    $orderNumber = 'HK-' . date('ymd') . '-' . random_int(1000, 9999);

    $stmtInsertOrder = $pdo->prepare(
        'INSERT INTO orders (
            restaurant_id, customer_id, table_qr_id, order_number,
            customer_first_name, customer_phone_masked,
            fulfillment_type, slot_type, scheduled_for, status,
            subtotal_cents, commission_cents, total_cents,
            payment_status, idempotency_key
         ) VALUES (
            :restaurant_id, :customer_id, :table_qr_id, :order_number,
            :customer_first_name, :customer_phone_masked,
            :fulfillment_type, :slot_type, :scheduled_for, :status,
            :subtotal_cents, :commission_cents, :total_cents,
            :payment_status, :idempotency_key
         )'
    );

    $stmtInsertOrder->execute([
        'restaurant_id' => $restaurantId,
        'customer_id' => $customerId,
        'table_qr_id' => $tableQrId,
        'order_number' => $orderNumber,
        'customer_first_name' => $firstName,
        'customer_phone_masked' => $phoneMasked,
        'fulfillment_type' => $fulfillmentType,
        'slot_type' => $slotType,
        'scheduled_for' => $scheduledFor,
        'status' => 'PENDING',
        'subtotal_cents' => $subtotalCents,
        'commission_cents' => $commissionCents,
        'total_cents' => $totalCents,
        'payment_status' => 'UNPAID',
        'idempotency_key' => $idempotencyKey,
    ]);

    $orderId = (int) $pdo->lastInsertId();

    $stmtInsertItem = $pdo->prepare(
        'INSERT INTO order_items (order_id, product_id, product_name_snapshot, unit_price_cents, quantity)
         VALUES (:order_id, :product_id, :name, :unit_price_cents, :quantity)'
    );

    $stmtInsertOpt = $pdo->prepare(
        'INSERT INTO order_item_options (order_item_id, option_name_snapshot, price_delta_cents)
         VALUES (:order_item_id, :name, :price_delta_cents)'
    );

    foreach ($computedItems as $ci) {
        $stmtInsertItem->execute([
            'order_id' => $orderId,
            'product_id' => $ci['product_id'],
            'name' => $ci['name'],
            'unit_price_cents' => $ci['unit_price_cents'],
            'quantity' => $ci['quantity'],
        ]);
        $orderItemId = (int) $pdo->lastInsertId();

        foreach ($ci['options'] as $optSnap) {
            $stmtInsertOpt->execute([
                'order_item_id' => $orderItemId,
                'name' => $optSnap['name'],
                'price_delta_cents' => $optSnap['price_delta_cents'],
            ]);
        }
    }

    $pdo->commit();

    http_response_code(201);
    echo json_encode([
        'order' => [
            'id' => $orderId,
            'order_number' => $orderNumber,
            'status' => 'PENDING',
            'fulfillment_type' => $fulfillmentType,
            'subtotal_cents' => $subtotalCents,
            'commission_cents' => $commissionCents,
            'total_cents' => $totalCents,
            'payment_status' => 'UNPAID',
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Conflit d'unicité sur idempotency_key (double clic simultané)
    if ((string) $e->getCode() === '23000') {
        $stmtRetry = $pdo->prepare(
            'SELECT id, order_number, status, subtotal_cents, commission_cents, total_cents, payment_status
             FROM orders WHERE idempotency_key = :k LIMIT 1'
        );
        $stmtRetry->execute(['k' => $idempotencyKey]);
        $row = $stmtRetry->fetch();
        if ($row) {
            http_response_code(200);
            echo json_encode(['idempotent_replay' => true, 'order' => $row], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    http_response_code(500);
    echo json_encode(['error' => 'Erreur lors de l’enregistrement de la commande']);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['error' => 'Erreur serveur']);
}
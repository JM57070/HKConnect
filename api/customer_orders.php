<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_common.php';

header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    auth_json_error(405, 'Méthode non autorisée.');
}

$user = auth_require_role($pdo, 'CUSTOMER');
if ($user['customer_id'] === null) {
    auth_json_error(403, 'Aucun profil client n’est associé à ce compte.');
}

$stmt = $pdo->prepare(
    'SELECT order_number, status, fulfillment_type, total_cents, created_at
     FROM orders
     WHERE customer_id = :customer_id
     ORDER BY created_at DESC
     LIMIT 30'
);
$stmt->execute(['customer_id' => $user['customer_id']]);
$orders = array_map(static function (array $order): array {
    return [
        'order_number' => $order['order_number'],
        'status' => $order['status'],
        'fulfillment_type' => $order['fulfillment_type'],
        'total_cents' => (int) $order['total_cents'],
        'created_at' => $order['created_at'],
    ];
}, $stmt->fetchAll());

$restaurantQuery = $pdo->prepare('SELECT id FROM restaurants WHERE slug = \'hk-doner\' LIMIT 1');
$restaurantQuery->execute();
$restaurantId = $restaurantQuery->fetchColumn();
if ($restaurantId === false) {
    auth_json_error(500, 'Restaurant introuvable pour la fidélité.');
}

$loyaltyQuery = $pdo->prepare(
    'SELECT enabled, earning_basis, threshold, reward_label
     FROM restaurant_loyalty_settings
     WHERE restaurant_id = :restaurant_id
     LIMIT 1'
);
$loyaltyQuery->execute(['restaurant_id' => $restaurantId]);
$loyalty = $loyaltyQuery->fetch();
if (!$loyalty) {
    auth_json_error(500, 'La configuration de fidélité manque. Exécutez scripts/migrate_management.php.');
}

$balanceQuery = $pdo->prepare(
    'SELECT COALESCE(SUM(CASE WHEN transaction_type = \'EARN\' THEN units ELSE -units END), 0)
     FROM loyalty_transactions
     WHERE restaurant_id = :restaurant_id
       AND customer_id = :customer_id
       AND earning_basis = :earning_basis'
);
$balanceQuery->execute([
    'restaurant_id' => $restaurantId,
    'customer_id' => $user['customer_id'],
    'earning_basis' => $loyalty['earning_basis'],
]);
$currentUnits = (int) $balanceQuery->fetchColumn();

echo json_encode([
    'orders' => $orders,
    'loyalty' => [
        'enabled' => (bool) $loyalty['enabled'],
        'earning_basis' => (string) $loyalty['earning_basis'],
        'threshold' => (int) $loyalty['threshold'],
        'reward_label' => $loyalty['reward_label'],
        'current_units' => $currentUnits,
    ],
], JSON_UNESCAPED_UNICODE);

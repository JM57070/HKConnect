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

$loyalty = $pdo->prepare('SELECT stamp_orders, stamp_items FROM customers WHERE id = :id LIMIT 1');
$loyalty->execute(['id' => $user['customer_id']]);
$stamps = $loyalty->fetch();

echo json_encode([
    'orders' => $orders,
    'loyalty' => $stamps ? [
        'orders' => (int) $stamps['stamp_orders'],
        'items' => (int) $stamps['stamp_items'],
    ] : ['orders' => 0, 'items' => 0],
], JSON_UNESCAPED_UNICODE);

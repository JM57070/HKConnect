<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/db.php';

function json_error(int $code, string $message): never
{
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $orderNumber = strtoupper(trim((string) ($_GET['order_number'] ?? '')));
    if ($orderNumber === '' || strlen($orderNumber) > 40) {
        json_error(422, 'order_number invalide');
    }

    $stmt = $pdo->prepare('
        SELECT
            o.id,
            o.order_number,
            o.customer_first_name,
            o.fulfillment_type,
            t.label AS table_label,
            o.slot_type,
            o.scheduled_for,
            o.status,
            o.subtotal_cents,
            o.commission_cents,
            o.total_cents,
            o.payment_status,
            o.created_at,
            o.accepted_at,
            o.promised_at,
            o.eta_version,
            o.customer_eta_dirty,
            r.name AS restaurant_name,
            r.slug AS restaurant_slug
        FROM orders o
        JOIN restaurants r ON r.id = o.restaurant_id
        LEFT JOIN tables_qr t ON t.id = o.table_qr_id
        WHERE o.order_number = :order_number
        LIMIT 1
    ');
    $stmt->execute(['order_number' => $orderNumber]);
    $order = $stmt->fetch();

    if (!$order) {
        json_error(404, 'Commande introuvable');
    }

    $orderId = (int) $order['id'];

    // Cumul des ajustements + dernier ajustement
    $stmtSum = $pdo->prepare('
        SELECT
            COALESCE(SUM(delta_minutes), 0) AS total_adjustment_minutes,
            COUNT(*) AS adjustments_count
        FROM order_time_adjustments
        WHERE order_id = :order_id
    ');
    $stmtSum->execute(['order_id' => $orderId]);
    $summary = $stmtSum->fetch() ?: ['total_adjustment_minutes' => 0, 'adjustments_count' => 0];

    $stmtLast = $pdo->prepare('
        SELECT delta_minutes, reason_code, note, created_at
        FROM order_time_adjustments
        WHERE order_id = :order_id
        ORDER BY id DESC
        LIMIT 1
    ');
    $stmtLast->execute(['order_id' => $orderId]);
    $lastAdjustment = $stmtLast->fetch() ?: null;

    // Lignes de commande (résumé client)
    $stmtItems = $pdo->prepare('
        SELECT id, product_name_snapshot, unit_price_cents, quantity
        FROM order_items
        WHERE order_id = :order_id
        ORDER BY id ASC
    ');
    $stmtItems->execute(['order_id' => $orderId]);
    $items = $stmtItems->fetchAll();

    $itemsFormatted = [];
    foreach ($items as $item) {
        $stmtOpts = $pdo->prepare('
            SELECT option_name_snapshot, price_delta_cents
            FROM order_item_options
            WHERE order_item_id = :item_id
            ORDER BY id ASC
        ');
        $stmtOpts->execute(['item_id' => (int) $item['id']]);
        $itemsFormatted[] = [
            'name' => $item['product_name_snapshot'],
            'unit_price_cents' => (int) $item['unit_price_cents'],
            'quantity' => (int) $item['quantity'],
            'options' => array_map(
                static fn(array $o): array => [
                    'name' => $o['option_name_snapshot'],
                    'price_delta_cents' => (int) $o['price_delta_cents'],
                ],
                $stmtOpts->fetchAll()
            ),
        ];
    }

    $promisedAt = $order['promised_at'];
    $remainingMinutes = null;
    if ($promisedAt !== null && in_array($order['status'], ['ACCEPTED', 'PREPARING'], true)) {
        $diffSeconds = (new DateTimeImmutable((string) $promisedAt))->getTimestamp() - time();
        $remainingMinutes = max(0, (int) ceil($diffSeconds / 60));
    }

    echo json_encode([
        'order' => [
            'order_number' => $order['order_number'],
            'restaurant' => [
                'name' => $order['restaurant_name'],
                'slug' => $order['restaurant_slug'],
            ],
            'customer_first_name' => $order['customer_first_name'],
            'fulfillment_type' => $order['fulfillment_type'],
            'table_label' => $order['table_label'],
            'slot_type' => $order['slot_type'],
            'scheduled_for' => $order['scheduled_for'],
            'status' => $order['status'],
            'payment_status' => $order['payment_status'],
            'subtotal_cents' => (int) $order['subtotal_cents'],
            'commission_cents' => (int) $order['commission_cents'],
            'total_cents' => (int) $order['total_cents'],
            'timestamps' => [
                'created_at' => $order['created_at'],
                'accepted_at' => $order['accepted_at'],
                'promised_at' => $promisedAt,
                'remaining_minutes' => $remainingMinutes,
            ],
            'eta' => [
                'version' => (int) $order['eta_version'],
                'dirty' => (bool) $order['customer_eta_dirty'],
                'total_adjustment_minutes' => (int) $summary['total_adjustment_minutes'],
                'adjustments_count' => (int) $summary['adjustments_count'],
                'last_adjustment' => $lastAdjustment ? [
                    'delta_minutes' => (int) $lastAdjustment['delta_minutes'],
                    'reason_code' => $lastAdjustment['reason_code'],
                    'note' => $lastAdjustment['note'],
                    'created_at' => $lastAdjustment['created_at'],
                ] : null,
            ],
            'items' => $itemsFormatted,
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        json_error(400, 'Payload JSON invalide');
    }

    $orderNumber = strtoupper(trim((string) ($data['order_number'] ?? '')));
    $seenVersion = (int) ($data['eta_version'] ?? 0);

    if ($orderNumber === '' || $seenVersion <= 0) {
        json_error(422, 'order_number et eta_version sont requis');
    }

    // Acquittement : remet customer_eta_dirty à 0 uniquement si la version correspond
    $stmt = $pdo->prepare('
        UPDATE orders
        SET customer_eta_dirty = 0
        WHERE order_number = :order_number
          AND eta_version <= :seen_version
    ');
    $stmt->execute([
        'order_number' => $orderNumber,
        'seen_version' => $seenVersion,
    ]);

    if ($stmt->rowCount() === 0) {
        $check = $pdo->prepare('SELECT eta_version, customer_eta_dirty FROM orders WHERE order_number = :order_number LIMIT 1');
        $check->execute(['order_number' => $orderNumber]);
        $row = $check->fetch();
        if (!$row) {
            json_error(404, 'Commande introuvable');
        }
        echo json_encode([
            'acknowledged' => false,
            'current_eta_version' => (int) $row['eta_version'],
            'dirty' => (bool) $row['customer_eta_dirty'],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode([
        'acknowledged' => true,
        'order_number' => $orderNumber,
        'eta_version' => $seenVersion,
        'dirty' => false,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

json_error(405, 'Méthode non autorisée');
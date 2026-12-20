<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_common.php';

function json_error(int $code, string $message): never
{
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        json_error(400, 'Payload JSON invalide');
    }
    return $data;
}

$method = $_SERVER['REQUEST_METHOD'];
$user = auth_require_user($pdo);
$isSuperAdmin = $user['role'] === 'SUPER_ADMIN';
if (!$isSuperAdmin && $user['role'] !== 'RESTAURANT') {
    json_error(403, 'Accès interdit.');
}
if (!$isSuperAdmin && $user['restaurant_id'] === null) {
    json_error(403, 'Aucun restaurant n’est associé à ce compte.');
}

if ($method === 'GET') {
    $slug = trim((string) ($_GET['restaurant'] ?? 'hk-doner'));
    $statusParam = trim((string) ($_GET['status'] ?? 'PENDING,ACCEPTED,PREPARING,READY'));
    $modeParam = trim((string) ($_GET['mode'] ?? ''));

    $allowedStatuses = ['PENDING', 'ACCEPTED', 'PREPARING', 'READY', 'COMPLETED', 'CANCELLED'];
    $statuses = array_values(array_intersect(
        $allowedStatuses,
        array_filter(array_map('trim', explode(',', $statusParam)))
    ));
    if ($statuses === []) {
        $statuses = ['PENDING', 'ACCEPTED', 'PREPARING', 'READY'];
    }

    $allowedModes = ['A_EMPORTER', 'SUR_PLACE', 'LIVRAISON_BIENTOT'];
    $modes = array_values(array_intersect(
        $allowedModes,
        array_filter(array_map('trim', explode(',', $modeParam)))
    ));

    $stmtResto = $pdo->prepare('SELECT id, prep_minutes_default FROM restaurants WHERE slug = :slug LIMIT 1');
    $stmtResto->execute(['slug' => $slug]);
    $resto = $stmtResto->fetch();
    if (!$resto) {
        json_error(404, 'Restaurant introuvable');
    }
    if (!$isSuperAdmin && (int) $resto['id'] !== $user['restaurant_id']) {
        json_error(403, 'Accès interdit à ce restaurant.');
    }
    $restaurantId = (int) $resto['id'];

    $params = [$restaurantId];
    $statusPlaceholders = implode(',', array_fill(0, count($statuses), '?'));
    array_push($params, ...$statuses);

    $sql = "
        SELECT
            o.id,
            o.order_number,
            o.customer_first_name,
            o.customer_phone_masked,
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
            (
                SELECT COALESCE(SUM(ota.delta_minutes), 0)
                FROM order_time_adjustments ota
                WHERE ota.order_id = o.id
            ) AS total_adjustment_minutes,
            (
                CASE
                    WHEN o.promised_at IS NOT NULL
                     AND o.status IN ('ACCEPTED', 'PREPARING')
                     AND o.promised_at < NOW()
                    THEN 1 ELSE 0
                END
            ) AS is_late
        FROM orders o
        LEFT JOIN tables_qr t ON t.id = o.table_qr_id
        WHERE o.restaurant_id = ?
          AND o.status IN ({$statusPlaceholders})
    ";

    if ($modes !== []) {
        $modePlaceholders = implode(',', array_fill(0, count($modes), '?'));
        $sql .= " AND o.fulfillment_type IN ({$modePlaceholders})";
        array_push($params, ...$modes);
    }

    $sql .= ' ORDER BY (o.promised_at IS NULL) ASC, o.promised_at ASC, o.created_at ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll();

    if ($orders !== []) {
        $orderIds = array_map(static fn(array $r): int => (int) $r['id'], $orders);
        $in = implode(',', array_fill(0, count($orderIds), '?'));

        $stmtItems = $pdo->prepare("
            SELECT id, order_id, product_name_snapshot, unit_price_cents, quantity
            FROM order_items
            WHERE order_id IN ({$in})
            ORDER BY id ASC
        ");
        $stmtItems->execute($orderIds);
        $items = $stmtItems->fetchAll();

        $optsByItem = [];
        if ($items !== []) {
            $itemIds = array_map(static fn(array $i): int => (int) $i['id'], $items);
            $itemIn = implode(',', array_fill(0, count($itemIds), '?'));
            $stmtOpts = $pdo->prepare("
                SELECT order_item_id, option_name_snapshot, price_delta_cents
                FROM order_item_options
                WHERE order_item_id IN ({$itemIn})
                ORDER BY id ASC
            ");
            $stmtOpts->execute($itemIds);
            foreach ($stmtOpts->fetchAll() as $opt) {
                $optsByItem[(int) $opt['order_item_id']][] = [
                    'name' => $opt['option_name_snapshot'],
                    'price_delta_cents' => (int) $opt['price_delta_cents'],
                ];
            }
        }

        $itemsByOrder = [];
        foreach ($items as $item) {
            $oid = (int) $item['order_id'];
            $iid = (int) $item['id'];
            $itemsByOrder[$oid][] = [
                'id' => $iid,
                'name' => $item['product_name_snapshot'],
                'unit_price_cents' => (int) $item['unit_price_cents'],
                'quantity' => (int) $item['quantity'],
                'options' => $optsByItem[$iid] ?? [],
            ];
        }

        foreach ($orders as &$order) {
            $oid = (int) $order['id'];
            $order['id'] = $oid;
            $order['eta_version'] = (int) $order['eta_version'];
            $order['customer_eta_dirty'] = (bool) $order['customer_eta_dirty'];
            $order['total_adjustment_minutes'] = (int) $order['total_adjustment_minutes'];
            $order['is_late'] = (bool) $order['is_late'];
            $order['items'] = $itemsByOrder[$oid] ?? [];
        }
        unset($order);
    }

    echo json_encode(['orders' => $orders], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method !== 'POST') {
    json_error(405, 'Méthode non autorisée');
}

auth_require_csrf();
$action = (string) ($_GET['action'] ?? '');
$payload = read_json_body();
$restaurantId = $user['restaurant_id'];
if ($isSuperAdmin) {
    $slug = trim(is_string($payload['restaurant_slug'] ?? null) ? $payload['restaurant_slug'] : '');
    if ($slug === '') {
        json_error(422, 'Sélectionnez un restaurant.');
    }
    $restaurantQuery = $pdo->prepare('SELECT id FROM restaurants WHERE slug = :slug LIMIT 1');
    $restaurantQuery->execute(['slug' => $slug]);
    $restaurantId = $restaurantQuery->fetchColumn();
    if ($restaurantId === false) {
        json_error(404, 'Restaurant introuvable.');
    }
    $restaurantId = (int) $restaurantId;
}
$orderId = (int) ($payload['order_id'] ?? 0);
$actor = 'user:' . $user['id'];

if ($orderId <= 0) {
    json_error(422, 'order_id invalide');
}

if ($action === 'status') {
    $nextStatus = (string) ($payload['status'] ?? '');
    $allowedTransitions = [
        'PENDING'   => ['ACCEPTED', 'CANCELLED'],
        'ACCEPTED'  => ['PREPARING', 'CANCELLED'],
        'PREPARING' => ['READY', 'CANCELLED'],
        'READY'     => ['COMPLETED'],
        'COMPLETED' => [],
        'CANCELLED' => [],
    ];

    if (!isset($allowedTransitions[$nextStatus]) && !in_array($nextStatus, ['ACCEPTED', 'PREPARING', 'READY', 'COMPLETED', 'CANCELLED'], true)) {
        json_error(422, 'Statut cible invalide');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('
            SELECT o.id, o.status, o.customer_id, o.accepted_at, o.promised_at, o.scheduled_for, r.prep_minutes_default
            FROM orders o
            JOIN restaurants r ON r.id = o.restaurant_id
            WHERE o.id = :id AND o.restaurant_id = :restaurant_id
            FOR UPDATE
        ');
        $stmt->execute(['id' => $orderId, 'restaurant_id' => $restaurantId]);
        $order = $stmt->fetch();

        if (!$order) {
            $pdo->rollBack();
            json_error(404, 'Commande introuvable');
        }

        $currentStatus = (string) $order['status'];
        if (!in_array($nextStatus, $allowedTransitions[$currentStatus] ?? [], true)) {
            $pdo->rollBack();
            json_error(409, "Transition interdite : {$currentStatus} -> {$nextStatus}");
        }

        $acceptedAt = $order['accepted_at'];
        $promisedAt = $order['promised_at'];
        $dirtyFlag = 0;

        if ($nextStatus === 'ACCEPTED') {
            $now = new DateTimeImmutable('now');
            $acceptedAt = $acceptedAt ?: $now->format('Y-m-d H:i:s');
            if ($promisedAt === null) {
                $base = !empty($order['scheduled_for'])
                    ? new DateTimeImmutable((string) $order['scheduled_for'])
                    : $now;
                $prepMin = max(1, (int) $order['prep_minutes_default']);
                $promisedAt = $base->modify("+{$prepMin} minutes")->format('Y-m-d H:i:s');
                $dirtyFlag = 1;
            }
        }

        $upd = $pdo->prepare('
            UPDATE orders
            SET status = :status,
                accepted_at = :accepted_at,
                promised_at = :promised_at,
                eta_version = eta_version + :eta_inc,
                customer_eta_dirty = CASE WHEN :dirty = 1 THEN 1 ELSE customer_eta_dirty END
            WHERE id = :id
        ');
        $upd->execute([
            'status' => $nextStatus,
            'accepted_at' => $acceptedAt,
            'promised_at' => $promisedAt,
            'eta_inc' => $dirtyFlag,
            'dirty' => $dirtyFlag,
            'id' => $orderId,
        ]);

        $log = $pdo->prepare('
            INSERT INTO order_status_logs (order_id, from_status, to_status, actor)
            VALUES (:order_id, :from_status, :to_status, :actor)
        ');
        $log->execute([
            'order_id' => $orderId,
            'from_status' => $currentStatus,
            'to_status' => $nextStatus,
            'actor' => $actor,
        ]);

        if ($nextStatus === 'COMPLETED' && $order['customer_id'] !== null) {
            $memberQuery = $pdo->prepare(
                'SELECT id FROM auth_users
                 WHERE customer_id = :customer_id
                   AND role = \'CUSTOMER\'
                   AND is_active = 1
                   AND loyalty_terms_accepted_at IS NOT NULL
                 LIMIT 1'
            );
            $memberQuery->execute(['customer_id' => $order['customer_id']]);
            if ($memberQuery->fetchColumn()) {
                $loyaltyQuery = $pdo->prepare(
                    'SELECT enabled, earning_basis, threshold, reward_label, eligible_product_ids
                     FROM restaurant_loyalty_settings
                     WHERE restaurant_id = :restaurant_id
                     LIMIT 1'
                );
                $loyaltyQuery->execute(['restaurant_id' => $restaurantId]);
                $loyalty = $loyaltyQuery->fetch();
                if ($loyalty && (bool) $loyalty['enabled'] && trim((string) $loyalty['reward_label']) !== '') {
                    $basis = (string) $loyalty['earning_basis'];
                    $units = 0;
                    if ($basis === 'ORDER') {
                        $units = 1;
                    } elseif ($basis === 'ITEM') {
                        $eligibleProductIds = json_decode((string) $loyalty['eligible_product_ids'], true);
                        if (!is_array($eligibleProductIds)) {
                            throw new RuntimeException('Invalid loyalty product selection.');
                        }
                        $eligibleProductIds = array_values(array_filter(
                            array_map('intval', $eligibleProductIds),
                            static fn(int $id): bool => $id > 0
                        ));
                        if ($eligibleProductIds !== []) {
                            $placeholders = implode(',', array_fill(0, count($eligibleProductIds), '?'));
                            $unitsQuery = $pdo->prepare(
                                "SELECT COALESCE(SUM(quantity), 0)
                                 FROM order_items
                                 WHERE order_id = ? AND product_id IN ({$placeholders})"
                            );
                            $unitsQuery->execute(array_merge([$orderId], $eligibleProductIds));
                            $units = (int) $unitsQuery->fetchColumn();
                        }
                    } else {
                        throw new RuntimeException('Invalid loyalty earning basis.');
                    }

                    if ($units > 0) {
                        $alreadyEarned = $pdo->prepare(
                            'SELECT id FROM loyalty_transactions
                             WHERE order_id = :order_id AND transaction_type = \'EARN\'
                             LIMIT 1'
                        );
                        $alreadyEarned->execute(['order_id' => $orderId]);
                        if (!$alreadyEarned->fetchColumn()) {
                            $earn = $pdo->prepare(
                                'INSERT INTO loyalty_transactions
                                    (restaurant_id, customer_id, order_id, transaction_type, earning_basis, units, reward_label)
                                 VALUES
                                    (:restaurant_id, :customer_id, :order_id, \'EARN\', :earning_basis, :units, :reward_label)'
                            );
                            $earn->execute([
                                'restaurant_id' => $restaurantId,
                                'customer_id' => $order['customer_id'],
                                'order_id' => $orderId,
                                'earning_basis' => $basis,
                                'units' => $units,
                                'reward_label' => $loyalty['reward_label'],
                            ]);
                        }
                    }
                }
            }
        }

        $pdo->commit();

        echo json_encode([
            'order_id' => $orderId,
            'from_status' => $currentStatus,
            'status' => $nextStatus,
            'accepted_at' => $acceptedAt,
            'promised_at' => $promisedAt,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'Erreur lors de la mise à jour du statut');
    }
    exit;
}

if ($action === 'adjust-time') {
    $reasonCode = strtoupper(trim((string) ($payload['reason_code'] ?? 'RUSH')));
    $note = isset($payload['note']) && trim((string) $payload['note']) !== '' ? trim((string) $payload['note']) : null;

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('
            SELECT id, status, promised_at
            FROM orders
            WHERE id = :id AND restaurant_id = :restaurant_id
            FOR UPDATE
        ');
        $stmt->execute(['id' => $orderId, 'restaurant_id' => $restaurantId]);
        $order = $stmt->fetch();

        if (!$order) {
            $pdo->rollBack();
            json_error(404, 'Commande introuvable');
        }

        if (!in_array($order['status'], ['ACCEPTED', 'PREPARING'], true)) {
            $pdo->rollBack();
            json_error(409, 'Ajustement autorisé uniquement sur une commande ACCEPTED ou PREPARING');
        }

        $now = new DateTimeImmutable('now');
        $prevPromised = new DateTimeImmutable((string) ($order['promised_at'] ?: $now->format('Y-m-d H:i:s')));

        if (!empty($payload['new_promised_at'])) {
            try {
                $newPromised = new DateTimeImmutable((string) $payload['new_promised_at']);
            } catch (Throwable) {
                $pdo->rollBack();
                json_error(422, 'Format new_promised_at invalide');
            }
            $deltaMinutes = (int) round(($newPromised->getTimestamp() - $prevPromised->getTimestamp()) / 60);
        } else {
            $deltaMinutes = (int) ($payload['delta_minutes'] ?? 0);
            $newPromised = $prevPromised->modify(($deltaMinutes >= 0 ? '+' : '') . $deltaMinutes . ' minutes');
        }

        if ($deltaMinutes === 0 || $deltaMinutes < -15 || $deltaMinutes > 60) {
            $pdo->rollBack();
            json_error(422, 'Décalage hors limites (-15 à +60 min, non nul)');
        }

        if ($newPromised < $now) {
            $newPromised = $now;
            $deltaMinutes = (int) round(($newPromised->getTimestamp() - $prevPromised->getTimestamp()) / 60);
        }

        $upd = $pdo->prepare('
            UPDATE orders
            SET promised_at = :promised_at,
                eta_version = eta_version + 1,
                customer_eta_dirty = 1
            WHERE id = :id
        ');
        $upd->execute([
            'promised_at' => $newPromised->format('Y-m-d H:i:s'),
            'id' => $orderId,
        ]);

        $audit = $pdo->prepare('
            INSERT INTO order_time_adjustments (
                order_id, previous_promised_at, new_promised_at, delta_minutes, reason_code, note, created_by
            ) VALUES (
                :order_id, :prev_at, :new_at, :delta, :reason, :note, :actor
            )
        ');
        $audit->execute([
            'order_id' => $orderId,
            'prev_at' => $prevPromised->format('Y-m-d H:i:s'),
            'new_at' => $newPromised->format('Y-m-d H:i:s'),
            'delta' => $deltaMinutes,
            'reason' => $reasonCode,
            'note' => $note,
            'actor' => $actor,
        ]);

        $pdo->commit();

        echo json_encode([
            'order_id' => $orderId,
            'previous_promised_at' => $prevPromised->format('Y-m-d H:i:s'),
            'promised_at' => $newPromised->format('Y-m-d H:i:s'),
            'delta_minutes' => $deltaMinutes,
            'customer_eta_dirty' => true,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error(500, 'Erreur lors de l’ajustement de l’heure');
    }
    exit;
}

json_error(400, 'Action inconnue (attendu: status ou adjust-time)');
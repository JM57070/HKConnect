<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_common.php';

header('Content-Type: application/json; charset=utf-8');
$user = auth_require_role($pdo, 'SUPER_ADMIN');
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $employeeQuery = $pdo->query(
        "SELECT r.id, r.email, r.first_name, r.employee_type, r.created_at,
                requester.first_name AS requested_by
         FROM employee_account_requests r
         LEFT JOIN auth_users requester ON requester.id = r.requested_by
         WHERE r.status = 'PENDING'
         ORDER BY r.created_at, r.id"
    );
    $productQuery = $pdo->query(
        "SELECT r.id, r.request_type, r.details_json, r.created_at,
                u.first_name AS requested_by
         FROM admin_product_change_requests r
         JOIN auth_users u ON u.id = r.requested_by
         WHERE r.status = 'PENDING'
         ORDER BY r.created_at, r.id"
    );
    $restaurantQuery = $pdo->query('SELECT id, name FROM restaurants ORDER BY name, id');

    $productRequests = [];
    foreach ($productQuery->fetchAll() as $request) {
        $details = json_decode((string) $request['details_json'], true);
        if (!is_array($details)) {
            error_log('HKconnect admin request contains invalid product details JSON.');
            auth_json_error(500, 'Une demande produit contient des données invalides.');
        }
        $productRequests[] = [
            'id' => (int) $request['id'],
            'request_type' => (string) $request['request_type'],
            'details' => $details,
            'created_at' => (string) $request['created_at'],
            'requested_by' => (string) $request['requested_by'],
        ];
    }

    echo json_encode([
        'restaurants' => array_map(static fn(array $restaurant): array => [
            'id' => (int) $restaurant['id'],
            'name' => (string) $restaurant['name'],
        ], $restaurantQuery->fetchAll()),
        'employee_requests' => array_map(static fn(array $request): array => [
            'id' => (int) $request['id'],
            'email' => (string) $request['email'],
            'first_name' => (string) $request['first_name'],
            'employee_type' => (string) $request['employee_type'],
            'created_at' => (string) $request['created_at'],
            'requested_by' => $request['requested_by'] === null ? 'Ancien compte' : (string) $request['requested_by'],
        ], $employeeQuery->fetchAll()),
        'product_change_requests' => $productRequests,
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

$action = (string) ($payload['action'] ?? '');
if ($action === 'create-account') {
    $email = strtolower(trim(is_string($payload['email'] ?? null) ? $payload['email'] : ''));
    $firstName = trim(is_string($payload['first_name'] ?? null) ? $payload['first_name'] : '');
    $employeeType = is_string($payload['employee_type'] ?? null) ? $payload['employee_type'] : '';
    $accountRole = is_string($payload['role'] ?? null) ? $payload['role'] : '';
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';
    $restaurantId = filter_var($payload['restaurant_id'] ?? null, FILTER_VALIDATE_INT);
    if (
        !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254
        || $firstName === '' || strlen($firstName) > 80
        || strlen($password) < 10 || strlen($password) > 1024
        || !in_array($accountRole, ['RESTAURANT', 'EMPLOYEE'], true)
        || ($accountRole === 'EMPLOYEE' && !in_array($employeeType, ['MANAGER', 'SERVER', 'DELIVERY'], true))
        || $restaurantId === false || $restaurantId === null || $restaurantId <= 0
    ) {
        auth_json_error(422, 'Vérifiez les informations du compte et choisissez un mot de passe d’au moins 10 caractères.');
    }

    $restaurantQuery = $pdo->prepare('SELECT id FROM restaurants WHERE id = :id LIMIT 1');
    $restaurantQuery->execute(['id' => $restaurantId]);
    if (!$restaurantQuery->fetchColumn()) {
        auth_json_error(404, 'Restaurant introuvable.');
    }

    try {
        $insert = $pdo->prepare(
            'INSERT INTO auth_users
                (role, email, password_hash, first_name, restaurant_id, employee_type, is_active)
             VALUES
                (:role, :email, :password_hash, :first_name, :restaurant_id, :employee_type, 1)'
        );
        $insert->execute([
            'role' => $accountRole,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'first_name' => $firstName,
            'restaurant_id' => (int) $restaurantId,
            'employee_type' => $accountRole === 'EMPLOYEE' ? $employeeType : null,
        ]);
    } catch (PDOException $error) {
        if ((string) $error->getCode() === '23000') {
            auth_json_error(409, 'Un compte existe déjà pour cette adresse e-mail.');
        }
        error_log('HKconnect employee account creation failed with SQLSTATE ' . (string) $error->getCode());
        auth_json_error(500, 'Impossible de créer le compte pour le moment.');
    }

    echo json_encode(['created' => true, 'role' => $accountRole], JSON_UNESCAPED_UNICODE);
    exit;
}

$requestId = filter_var($payload['request_id'] ?? null, FILTER_VALIDATE_INT);
if ($requestId === false || $requestId === null || $requestId <= 0) {
    auth_json_error(422, 'Identifiant de demande invalide.');
}

$employeeActions = ['approve-employee', 'reject-employee'];
$productActions = ['approve-product-change', 'reject-product-change'];
if (!in_array($action, array_merge($employeeActions, $productActions), true)) {
    auth_json_error(400, 'Action d’administration inconnue.');
}

$pdo->beginTransaction();
try {
    if (in_array($action, $employeeActions, true)) {
        $requestQuery = $pdo->prepare(
            'SELECT id, email, password_hash, first_name, employee_type, restaurant_id, status
             FROM employee_account_requests
             WHERE id = :id
             FOR UPDATE'
        );
        $requestQuery->execute(['id' => $requestId]);
        $request = $requestQuery->fetch();
        if (!$request) {
            $pdo->rollBack();
            auth_json_error(404, 'Demande de compte introuvable.');
        }
        if ($request['status'] !== 'PENDING') {
            $pdo->rollBack();
            auth_json_error(409, 'Cette demande a déjà été traitée.');
        }

        if ($action === 'approve-employee') {
            $existing = $pdo->prepare('SELECT id FROM auth_users WHERE email = :email LIMIT 1');
            $existing->execute(['email' => $request['email']]);
            if ($existing->fetchColumn()) {
                $pdo->rollBack();
                auth_json_error(409, 'Un compte existe déjà pour cette adresse e-mail.');
            }

            $insert = $pdo->prepare(
                'INSERT INTO auth_users
                    (role, email, password_hash, first_name, restaurant_id, employee_type, is_active)
                 VALUES
                    (\'EMPLOYEE\', :email, :password_hash, :first_name, :restaurant_id, :employee_type, 1)'
            );
            $insert->execute([
                'email' => $request['email'],
                'password_hash' => $request['password_hash'],
                'first_name' => $request['first_name'],
                'restaurant_id' => $request['restaurant_id'],
                'employee_type' => $request['employee_type'],
            ]);
        }

        $update = $pdo->prepare(
            'UPDATE employee_account_requests
             SET status = :status, reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE id = :id'
        );
        $update->execute([
            'status' => $action === 'approve-employee' ? 'APPROVED' : 'REJECTED',
            'reviewed_by' => $user['id'],
            'id' => $requestId,
        ]);
    } else {
        $requestQuery = $pdo->prepare(
            'SELECT id, request_type, restaurant_id, product_id, details_json, status
             FROM admin_product_change_requests
             WHERE id = :id
             FOR UPDATE'
        );
        $requestQuery->execute(['id' => $requestId]);
        $request = $requestQuery->fetch();
        if (!$request) {
            $pdo->rollBack();
            auth_json_error(404, 'Demande produit introuvable.');
        }
        if ($request['status'] !== 'PENDING') {
            $pdo->rollBack();
            auth_json_error(409, 'Cette demande a déjà été traitée.');
        }

        if ($action === 'approve-product-change') {
            $details = json_decode((string) $request['details_json'], true);
            if (!is_array($details)) {
                $pdo->rollBack();
                error_log('HKconnect admin approval rejected invalid product details JSON.');
                auth_json_error(500, 'Les détails de la demande produit sont invalides.');
            }

            if ($request['request_type'] === 'CREATE_PRODUCT') {
                $categoryId = filter_var($details['category_id'] ?? null, FILTER_VALIDATE_INT);
                $priceCents = filter_var($details['price_cents'] ?? null, FILTER_VALIDATE_INT);
                $name = trim(is_string($details['name'] ?? null) ? $details['name'] : '');
                $description = trim(is_string($details['description'] ?? null) ? $details['description'] : '');
                if (
                    $categoryId === false || $categoryId === null || $categoryId <= 0
                    || $priceCents === false || $priceCents === null || $priceCents < 0 || $priceCents > 999999
                    || $name === '' || strlen($name) > 140 || strlen($description) > 255
                ) {
                    $pdo->rollBack();
                    auth_json_error(422, 'Les données du nouveau produit ne sont plus valides.');
                }

                $categoryQuery = $pdo->prepare(
                    'SELECT id FROM categories
                     WHERE id = :id AND restaurant_id = :restaurant_id
                     LIMIT 1'
                );
                $categoryQuery->execute([
                    'id' => $categoryId,
                    'restaurant_id' => $request['restaurant_id'],
                ]);
                if (!$categoryQuery->fetchColumn()) {
                    $pdo->rollBack();
                    auth_json_error(409, 'La catégorie du nouveau produit n’existe plus.');
                }

                $duplicate = $pdo->prepare(
                    'SELECT id FROM products
                     WHERE restaurant_id = :restaurant_id AND category_id = :category_id AND name = :name
                     LIMIT 1'
                );
                $duplicate->execute([
                    'restaurant_id' => $request['restaurant_id'],
                    'category_id' => $categoryId,
                    'name' => $name,
                ]);
                if ($duplicate->fetchColumn()) {
                    $pdo->rollBack();
                    auth_json_error(409, 'Un produit de même nom existe déjà dans cette catégorie.');
                }

                $sortQuery = $pdo->prepare(
                    'SELECT COALESCE(MAX(sort_order), 0) + 10
                     FROM products
                     WHERE restaurant_id = :restaurant_id AND category_id = :category_id'
                );
                $sortQuery->execute([
                    'restaurant_id' => $request['restaurant_id'],
                    'category_id' => $categoryId,
                ]);
                $insert = $pdo->prepare(
                    'INSERT INTO products
                        (restaurant_id, category_id, name, description, price_cents, badge, sort_order)
                     VALUES
                        (:restaurant_id, :category_id, :name, :description, :price_cents, \'NOUVEAU\', :sort_order)'
                );
                $insert->execute([
                    'restaurant_id' => $request['restaurant_id'],
                    'category_id' => $categoryId,
                    'name' => $name,
                    'description' => $description === '' ? null : $description,
                    'price_cents' => $priceCents,
                    'sort_order' => (int) $sortQuery->fetchColumn(),
                ]);
            } elseif ($request['request_type'] === 'UPDATE_PRODUCT') {
                $productId = filter_var($request['product_id'], FILTER_VALIDATE_INT);
                $priceCents = filter_var($details['price_cents'] ?? null, FILTER_VALIDATE_INT);
                $available = $details['is_available'] ?? null;
                if (
                    $productId === false || $productId === null || $productId <= 0
                    || $priceCents === false || $priceCents === null || $priceCents < 0 || $priceCents > 999999
                    || !is_bool($available)
                ) {
                    $pdo->rollBack();
                    auth_json_error(422, 'Les données de la modification produit sont invalides.');
                }

                $productQuery = $pdo->prepare(
                    'SELECT id FROM products
                     WHERE id = :id AND restaurant_id = :restaurant_id
                     FOR UPDATE'
                );
                $productQuery->execute([
                    'id' => $productId,
                    'restaurant_id' => $request['restaurant_id'],
                ]);
                if (!$productQuery->fetchColumn()) {
                    $pdo->rollBack();
                    auth_json_error(409, 'Le produit à modifier n’existe plus.');
                }

                $updateProduct = $pdo->prepare(
                    'UPDATE products
                     SET price_cents = :price_cents, is_available = :is_available
                     WHERE id = :id AND restaurant_id = :restaurant_id'
                );
                $updateProduct->execute([
                    'price_cents' => $priceCents,
                    'is_available' => $available ? 1 : 0,
                    'id' => $productId,
                    'restaurant_id' => $request['restaurant_id'],
                ]);
            } else {
                $pdo->rollBack();
                auth_json_error(500, 'Type de demande produit inconnu.');
            }
        }

        $update = $pdo->prepare(
            'UPDATE admin_product_change_requests
             SET status = :status, reviewed_by = :reviewed_by, reviewed_at = NOW()
             WHERE id = :id'
        );
        $update->execute([
            'status' => $action === 'approve-product-change' ? 'APPROVED' : 'REJECTED',
            'reviewed_by' => $user['id'],
            'id' => $requestId,
        ]);
    }

    $pdo->commit();
} catch (PDOException $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ((string) $error->getCode() === '23000') {
        auth_json_error(409, 'Cette demande ne peut pas être validée en raison de données déjà présentes.');
    }
    error_log('HKconnect admin approval failed with SQLSTATE ' . (string) $error->getCode());
    auth_json_error(500, 'Impossible de traiter cette demande pour le moment.');
}

echo json_encode(['decided' => true], JSON_UNESCAPED_UNICODE);

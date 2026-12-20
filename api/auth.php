<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_common.php';

header('Content-Type: application/json; charset=utf-8');
auth_start_session();

$method = $_SERVER['REQUEST_METHOD'];
$action = (string) ($_GET['action'] ?? '');

if ($method === 'GET' && $action === 'me') {
    $user = auth_current_user($pdo);
    echo json_encode([
        'user' => $user ? auth_public_user($user) : null,
        'csrf_token' => $_SESSION['csrf_token'],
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

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax',
        ]);
    }
    session_destroy();
    echo json_encode(['logged_out' => true]);
    exit;
}

$email = strtolower(trim((string) ($payload['email'] ?? '')));
$password = (string) ($payload['password'] ?? '');
$requestedRole = (string) ($payload['role'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || strlen($password) > 1024) {
    auth_json_error(422, 'Adresse e-mail ou mot de passe invalide.');
}

if ($action === 'request-employee') {
    $requester = auth_require_user($pdo);
    if (!in_array($requester['role'], ['RESTAURANT', 'EMPLOYEE'], true)) {
        auth_json_error(403, 'Seuls les comptes de gestion peuvent demander un nouveau compte équipe.');
    }
    if ($requester['restaurant_id'] === null) {
        auth_json_error(403, 'Aucun restaurant n’est associé à ce compte.');
    }

    $firstName = trim(is_string($payload['first_name'] ?? null) ? $payload['first_name'] : '');
    $employeeType = is_string($payload['employee_type'] ?? null) ? $payload['employee_type'] : '';
    if (
        $firstName === ''
        || strlen($firstName) > 80
        || strlen($password) < 10
        || !in_array($employeeType, ['MANAGER', 'SERVER', 'DELIVERY'], true)
    ) {
        auth_json_error(422, 'Indiquez un prénom, un rôle et un mot de passe d’au moins 10 caractères.');
    }

    $existingAccount = $pdo->prepare('SELECT id FROM auth_users WHERE email = :email LIMIT 1');
    $existingAccount->execute(['email' => $email]);
    if ($existingAccount->fetchColumn()) {
        auth_json_error(409, 'Un compte existe déjà pour cette adresse e-mail.');
    }

    $existingRequest = $pdo->prepare(
        'SELECT id
         FROM employee_account_requests
         WHERE email = :email AND status = \'PENDING\'
         LIMIT 1'
    );
    $existingRequest->execute(['email' => $email]);
    if ($existingRequest->fetchColumn()) {
        auth_json_error(409, 'Une demande est déjà en attente pour cette adresse e-mail.');
    }

    $insert = $pdo->prepare(
        'INSERT INTO employee_account_requests
            (email, password_hash, first_name, employee_type, restaurant_id, requested_by)
         VALUES
            (:email, :password_hash, :first_name, :employee_type, :restaurant_id, :requested_by)'
    );
    $insert->execute([
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'first_name' => $firstName,
        'employee_type' => $employeeType,
        'restaurant_id' => $requester['restaurant_id'],
        'requested_by' => $requester['id'],
    ]);

    echo json_encode(['request_submitted' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'register') {
    $firstName = trim((string) ($payload['first_name'] ?? ''));
    if (
        $requestedRole !== 'CUSTOMER'
        || $firstName === ''
        || strlen($firstName) > 80
        || strlen($password) < 10
        || ($payload['loyalty_terms_accepted'] ?? null) !== true
    ) {
        auth_json_error(422, 'Indiquez un prénom, un mot de passe d’au moins 10 caractères et acceptez le programme de fidélité.');
    }

    try {
        $pdo->beginTransaction();
        $customer = $pdo->prepare('INSERT INTO customers (first_name) VALUES (:first_name)');
        $customer->execute(['first_name' => $firstName]);
        $customerId = (int) $pdo->lastInsertId();

        $userInsert = $pdo->prepare(
            'INSERT INTO auth_users (role, email, password_hash, first_name, customer_id, loyalty_terms_accepted_at)
             VALUES (\'CUSTOMER\', :email, :password_hash, :first_name, :customer_id, NOW())'
        );
        $userInsert->execute([
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'first_name' => $firstName,
            'customer_id' => $customerId,
        ]);
        $userId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ((string) $error->getCode() === '23000') {
            auth_json_error(409, 'Un compte existe déjà pour cette adresse e-mail.');
        }
        error_log('HKconnect account registration failed with SQLSTATE ' . (string) $error->getCode());
        auth_json_error(500, 'Impossible de créer le compte pour le moment.');
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('HKconnect account registration failed: ' . get_class($error));
        auth_json_error(500, 'Impossible de créer le compte pour le moment.');
    }
} elseif ($action === 'login') {
    $stmt = $pdo->prepare(
        'SELECT id, role, password_hash, is_active
         FROM auth_users
         WHERE email = :email
         LIMIT 1'
    );
    $stmt->execute(['email' => $email]);
    $account = $stmt->fetch();
    if (
        !$account
        || !(bool) $account['is_active']
        || !password_verify($password, $account['password_hash'])
        || ($requestedRole !== '' && $account['role'] !== $requestedRole)
    ) {
        $pendingRequest = $pdo->prepare(
            'SELECT password_hash
             FROM employee_account_requests
             WHERE email = :email AND status = \'PENDING\'
             ORDER BY created_at DESC
             LIMIT 1'
        );
        $pendingRequest->execute(['email' => $email]);
        $pendingPasswordHash = $pendingRequest->fetchColumn();
        if ($pendingPasswordHash && password_verify($password, (string) $pendingPasswordHash)) {
            auth_json_error(403, 'Votre demande de compte équipe est en attente de validation.');
        }
        auth_json_error(401, 'Adresse e-mail ou mot de passe incorrect.');
    }
    $userId = (int) $account['id'];
} else {
    auth_json_error(400, 'Action inconnue.');
}

session_regenerate_id(true);
$_SESSION['auth_user_id'] = $userId;
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$user = auth_current_user($pdo);
echo json_encode([
    'user' => $user ? auth_public_user($user) : null,
    'csrf_token' => $_SESSION['csrf_token'],
], JSON_UNESCAPED_UNICODE);

<?php
declare(strict_types=1);

function auth_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    session_name('HKCONNECTSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function auth_current_user(PDO $pdo): ?array
{
    auth_start_session();
    $userId = (int) ($_SESSION['auth_user_id'] ?? 0);
    if ($userId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT id, role, email, first_name, customer_id, restaurant_id, employee_type
         FROM auth_users
         WHERE id = :id AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch();
    if (!$user) {
        unset($_SESSION['auth_user_id']);
        session_regenerate_id(true);
        return null;
    }

    return [
        'id' => (int) $user['id'],
        'role' => (string) $user['role'],
        'email' => (string) $user['email'],
        'first_name' => (string) $user['first_name'],
        'customer_id' => $user['customer_id'] === null ? null : (int) $user['customer_id'],
        'restaurant_id' => $user['restaurant_id'] === null ? null : (int) $user['restaurant_id'],
        'employee_type' => $user['employee_type'] === null ? null : (string) $user['employee_type'],
    ];
}

function auth_require_user(PDO $pdo): array
{
    $user = auth_current_user($pdo);
    if ($user === null) {
        auth_json_error(401, 'Veuillez vous connecter pour continuer.');
    }
    return $user;
}

function auth_require_role(PDO $pdo, string $role): array
{
    $user = auth_require_user($pdo);
    if ($user['role'] !== $role) {
        auth_json_error(403, 'Accès interdit.');
    }
    return $user;
}

function auth_require_csrf(): void
{
    auth_start_session();
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    $provided = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        auth_json_error(403, 'Jeton de sécurité invalide. Actualisez la page et réessayez.');
    }
}

function auth_json_error(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function auth_public_user(array $user): array
{
    return [
        'id' => $user['id'],
        'role' => $user['role'],
        'email' => $user['email'],
        'first_name' => $user['first_name'],
        'employee_type' => $user['employee_type'] ?? null,
    ];
}

<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/db.php';

$email = strtolower(trim((string) ($argv[1] ?? '')));
$restaurantSlug = trim((string) ($argv[2] ?? ''));
$password = getenv('HKCONNECT_SETUP_PASSWORD') ?: '';

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || $restaurantSlug === '' || strlen($password) < 10) {
    fwrite(STDERR, "Usage: HKCONNECT_SETUP_PASSWORD=<mot-de-passe> php scripts/create_restaurant_user.php <email> <restaurant-slug>\nMot de passe requis : 10 caractères minimum.\n");
    exit(2);
}

$restaurantQuery = $pdo->prepare('SELECT id FROM restaurants WHERE slug = :slug LIMIT 1');
$restaurantQuery->execute(['slug' => $restaurantSlug]);
$restaurantId = $restaurantQuery->fetchColumn();
if ($restaurantId === false) {
    fwrite(STDERR, "Restaurant introuvable.\n");
    exit(1);
}

try {
    $insert = $pdo->prepare(
        'INSERT INTO auth_users (role, email, password_hash, first_name, restaurant_id)
         VALUES (\'RESTAURANT\', :email, :password_hash, :first_name, :restaurant_id)'
    );
    $insert->execute([
        'email' => $email,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'first_name' => 'Équipe',
        'restaurant_id' => (int) $restaurantId,
    ]);
    echo "Compte restaurateur créé.\n";
} catch (PDOException $error) {
    if ((string) $error->getCode() === '23000') {
        fwrite(STDERR, "Cette adresse e-mail possède déjà un compte.\n");
        exit(1);
    }
    throw $error;
} finally {
    putenv('HKCONNECT_SETUP_PASSWORD');
}

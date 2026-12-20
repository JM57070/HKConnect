<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/db.php';

$accounts = [
    ['email' => strtolower(trim((string) ($argv[1] ?? ''))), 'password' => getenv('HKCONNECT_SUPERADMIN_1_PASSWORD') ?: ''],
    ['email' => strtolower(trim((string) ($argv[2] ?? ''))), 'password' => getenv('HKCONNECT_SUPERADMIN_2_PASSWORD') ?: ''],
];

foreach ($accounts as $account) {
    if (
        !filter_var($account['email'], FILTER_VALIDATE_EMAIL)
        || strlen($account['email']) > 254
        || strlen($account['password']) < 10
        || strlen($account['password']) > 1024
    ) {
        fwrite(STDERR, "Usage: HKCONNECT_SUPERADMIN_1_PASSWORD=... HKCONNECT_SUPERADMIN_2_PASSWORD=... php scripts/create_super_admins.php <email1> <email2>\nLes e-mails doivent être valides et les mots de passe contenir entre 10 et 1024 caractères.\n");
        exit(2);
    }
}

$upsert = $pdo->prepare(
    'INSERT INTO auth_users
        (role, email, password_hash, first_name, customer_id, restaurant_id, employee_type, is_active)
     VALUES
        (\'SUPER_ADMIN\', :email, :password_hash, :first_name, NULL, NULL, NULL, 1)
     ON DUPLICATE KEY UPDATE
        role = \'SUPER_ADMIN\',
        password_hash = VALUES(password_hash),
        first_name = VALUES(first_name),
        customer_id = NULL,
        restaurant_id = NULL,
        employee_type = NULL,
        is_active = 1'
);

foreach ($accounts as $index => $account) {
    $upsert->execute([
        'email' => $account['email'],
        'password_hash' => password_hash($account['password'], PASSWORD_DEFAULT),
        'first_name' => 'Administration ' . ($index + 1),
    ]);
}

putenv('HKCONNECT_SUPERADMIN_1_PASSWORD');
putenv('HKCONNECT_SUPERADMIN_2_PASSWORD');
echo "Les deux comptes superadministrateur sont prêts.\n";

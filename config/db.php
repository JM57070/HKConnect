<?php
declare(strict_types=1);

$host = getenv('HKCONNECT_DB_HOST') ?: '127.0.0.1';
$dbName = getenv('HKCONNECT_DB_NAME') ?: 'hkconnect';
$user = getenv('HKCONNECT_DB_USER') ?: 'root';
$password = getenv('HKCONNECT_DB_PASSWORD');
$pass = $password === false ? '' : $password;
$charset = 'utf8mb4';

$dsn = "mysql:host={$host};dbname={$dbName};charset={$charset}";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
} catch (PDOException $e) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'error' => 'Connexion base de données impossible',
    ]);
    exit;
}
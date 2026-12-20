<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/../config/db.php';

$batchSize = 1000;
$lastId = 0;
$totalUpdated = 0;

$selectStmt = $pdo->prepare('
    SELECT id
    FROM orders
    WHERE id > :last_id
    ORDER BY id ASC
    LIMIT :limit
');
$selectStmt->bindValue(':limit', $batchSize, PDO::PARAM_INT);



while (true) {
    $selectStmt->bindValue(':last_id', $lastId, PDO::PARAM_INT);
    $selectStmt->execute();
    $ids = $selectStmt->fetchAll(PDO::FETCH_COLUMN);

    if ($ids === []) {
        break;
    }

    $ids = array_map('intval', $ids);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $sql = sprintf(
        'UPDATE orders
         SET
             accepted_at = COALESCE(
                 accepted_at,
                 CASE
                     WHEN status IN (\'ACCEPTED\', \'PREPARING\', \'READY\', \'COMPLETED\')
                     THEN created_at
                     ELSE NULL
                 END
             ),
             promised_at = COALESCE(
                 promised_at,
                 CASE
                     WHEN status IN (\'ACCEPTED\', \'PREPARING\')
                     THEN DATE_ADD(created_at, INTERVAL 10 MINUTE)
                     ELSE NULL
                 END
             ),
             eta_version = COALESCE(eta_version, 1),
             customer_eta_dirty = CASE
                 WHEN status IN (\'ACCEPTED\', \'PREPARING\') THEN 1
                 ELSE customer_eta_dirty
             END
         WHERE id IN (%s)',
        $placeholders
    );

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        $affected = $stmt->rowCount();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $totalUpdated += $affected;
    $lastId = (int) end($ids);

    echo sprintf("Lot traité jusqu'à id=%d (lignes touchées : %d)\n", $lastId, $affected);
    usleep(50000); // 50 ms de pause pour ménager MariaDB/MySQL
}

echo "Terminé. Total lignes touchées : {$totalUpdated}\n";
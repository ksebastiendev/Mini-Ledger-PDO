<?php
declare(strict_types=1);

// Insère des transactions de test, puis compare EXPLAIN sans et avec l'index de l'historique.
// Usage : php scripts/seed.php [nombre]   (20000 par défaut)
// En dessous de 15000 lignes environ, MySQL juge la table assez petite pour ignorer l'index.

require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/TransactionRepository.php';

const INDEX_NAME = 'idx_transactions_created_at';

$count = max(1, (int) ($argv[1] ?? 20000));
$pdo = Database::connect();

// --- 1. Jeu de test -------------------------------------------------------
// On n'appelle pas TransferService : il daterait tout de maintenant.
// Les soldes sont suivis en centimes pour rester cohérents avec les virements insérés.
$pdo->beginTransaction();
$cents = $pdo->query('SELECT id, CAST(balance * 100 AS SIGNED) FROM accounts ORDER BY id FOR UPDATE')
    ->fetchAll(PDO::FETCH_KEY_PAIR);
$insert = $pdo->prepare(
    'INSERT INTO transactions (from_account_id, to_account_id, amount, created_at) VALUES (?, ?, ?, ?)'
);
$format = fn(int $c): string => sprintf('%d.%02d', intdiv($c, 100), $c % 100);

$start = time() - 90 * 86400; // dates réparties sur les 90 derniers jours
for ($i = 0; $i < $count; $i++) {
    $from = array_rand(array_filter($cents, fn(int $c): bool => $c > 0));
    $to = array_rand(array_diff_key($cents, [$from => true]));
    $amount = random_int(1, min($cents[$from], 20000));
    $cents[$from] -= $amount;
    $cents[$to] += $amount;
    $date = date('Y-m-d H:i:s', $start + intdiv($i * 90 * 86400, $count));
    $insert->execute([$from, $to, $format($amount), $date]);
}
$update = $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?');
foreach ($cents as $id => $c) {
    $update->execute([$format($c), $id]);
}
$pdo->commit();
echo "$count transactions insérées.\n";

// --- 2. EXPLAIN sans puis avec l'index ------------------------------------
$explain = function (string $title) use ($pdo): void {
    $pdo->query('ANALYZE TABLE transactions, accounts')->fetchAll(); // statistiques à jour
    $stmt = $pdo->prepare('EXPLAIN ' . TransactionRepository::HISTORY_SQL);
    $stmt->bindValue(1, 50, PDO::PARAM_INT);
    $stmt->execute();
    echo "\n$title\n";
    foreach ($stmt->fetchAll() as $i => $row) {
        $row = array_diff_key($row, ['id' => 1, 'select_type' => 1, 'partitions' => 1]);
        if ($i === 0) {
            echo implode(' | ', array_keys($row)), "\n";
        }
        echo implode(' | ', array_map(fn($v) => $v ?? 'NULL', $row)), "\n";
    }
};

$exists = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?'
);
$exists->execute(['transactions', INDEX_NAME]);
if ($exists->fetchColumn() > 0) {
    $pdo->exec('DROP INDEX ' . INDEX_NAME . ' ON transactions');
}

$explain('EXPLAIN avant index');
$pdo->exec('CREATE INDEX ' . INDEX_NAME . ' ON transactions (created_at)');
$explain('EXPLAIN après index');

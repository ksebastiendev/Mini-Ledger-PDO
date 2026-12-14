<?php
declare(strict_types=1);

require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/TransactionRepository.php';

$error = null;
$rows = [];
try {
    $rows = (new TransactionRepository(Database::connect()))->history();
} catch (Throwable $e) {
    error_log($e->getMessage());
    http_response_code(500);
    $error = "Erreur technique, l'historique est indisponible.";
}

$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><title>Historique</title></head>
<body>
<h1>50 derniers virements</h1>
<?php if ($error): ?><p role="alert"><strong><?= $h($error) ?></strong></p><?php endif ?>
<table>
    <tr><th>Date</th><th>Émetteur</th><th>Destinataire</th><th>Montant</th></tr>
<?php foreach ($rows as $r): /* aucune requête dans cette boucle */ ?>
    <tr>
        <td><?= $h($r['created_at']) ?></td>
        <td><?= $h($r['from_name']) ?></td>
        <td><?= $h($r['to_name']) ?></td>
        <td><?= $h($r['amount']) ?> €</td>
    </tr>
<?php endforeach ?>
</table>
<p><a href="transfer.php">Nouveau virement</a></p>
</body>
</html>

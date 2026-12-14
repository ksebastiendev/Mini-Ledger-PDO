<?php
declare(strict_types=1);

require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/TransferService.php';

$error = null;
$accounts = [];

try {
    $pdo = Database::connect();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            $id = (new TransferService($pdo))->transfer(
                (int) filter_input(INPUT_POST, 'from', FILTER_VALIDATE_INT),
                (int) filter_input(INPUT_POST, 'to', FILTER_VALIDATE_INT),
                str_replace(',', '.', trim((string) filter_input(INPUT_POST, 'amount')))
            );
            // Redirection après succès : recharger la page ne rejoue pas le virement.
            header("Location: transfer.php?ok=$id", true, 303);
            exit;
        } catch (TransferException $e) {
            // Erreur métier : message clair pour l'utilisateur.
            http_response_code(422);
            $error = $e->getMessage();
        }
    }

    $accounts = $pdo->query('SELECT id, owner_name, balance FROM accounts ORDER BY id')->fetchAll();
} catch (Throwable $e) {
    // Erreur technique : le détail va dans le journal, jamais à l'écran.
    error_log($e->getMessage());
    http_response_code(500);
    $error = 'Erreur technique. Vérifiez l\'historique avant de réessayer.';
}

$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$ok = filter_input(INPUT_GET, 'ok', FILTER_VALIDATE_INT);
?>
<!DOCTYPE html>
<html lang="fr">
<head><meta charset="utf-8"><title>Virement</title></head>
<body>
<h1>Virement</h1>
<?php if ($error): ?><p role="alert"><strong><?= $h($error) ?></strong></p>
<?php elseif ($ok): ?><p>Virement n° <?= $ok ?> effectué.</p><?php endif ?>
<form method="post" action="transfer.php">
<?php foreach (['from' => 'De', 'to' => 'Vers'] as $name => $label): ?>
    <p><label><?= $label ?>
        <select name="<?= $name ?>" required>
        <?php foreach ($accounts as $a): ?>
            <option value="<?= $h($a['id']) ?>"><?= $h("{$a['owner_name']} ({$a['balance']} €)") ?></option>
        <?php endforeach ?>
        </select></label></p>
<?php endforeach ?>
    <p><label>Montant <input name="amount" inputmode="decimal" required></label></p>
    <button>Valider</button>
</form>
<p><a href="history.php">Historique</a></p>
</body>
</html>

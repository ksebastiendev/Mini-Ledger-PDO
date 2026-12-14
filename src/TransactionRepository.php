<?php
declare(strict_types=1);

final class TransactionRepository
{
    // Une seule requête : accounts est jointe deux fois, pour l'émetteur (src) et le destinataire (dst).
    // Publique pour que scripts/seed.php lance EXPLAIN sur cette requête exacte, pas sur une copie.
    public const HISTORY_SQL = <<<'SQL'
        SELECT t.created_at, t.amount, src.owner_name AS from_name, dst.owner_name AS to_name
        FROM transactions t
        JOIN accounts src ON src.id = t.from_account_id
        JOIN accounts dst ON dst.id = t.to_account_id
        ORDER BY t.created_at DESC, t.id DESC
        LIMIT ?
        SQL;

    public function __construct(private PDO $pdo) {}

    /** Les derniers virements, du plus récent au plus ancien. */
    public function history(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(self::HISTORY_SQL);
        $stmt->bindValue(1, $limit, PDO::PARAM_INT); // LIMIT exige un entier
        $stmt->execute();
        return $stmt->fetchAll();
    }
}

<?php
declare(strict_types=1);

// Exceptions métier : leur message peut être montré à l'utilisateur.
// Les erreurs techniques (PDOException...) n'en héritent pas et restent distinctes.
abstract class TransferException extends DomainException {}
final class InvalidTransferException extends TransferException {}
final class AccountNotFoundException extends TransferException {}
final class InsufficientFundsException extends TransferException {}

final class TransferService
{
    public function __construct(private PDO $pdo) {}

    /**
     * Virement atomique : tout est enregistré, ou rien ne l'est.
     * Le montant est une chaîne ("12.50") pour ne jamais passer par un flottant.
     *
     * @return int identifiant de la transaction créée
     */
    public function transfer(int $fromId, int $toId, string $amount): int
    {
        // 13 chiffres avant la virgule : la capacité de DECIMAL(15,2).
        if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/D', $amount) || self::toCents($amount) === 0) {
            throw new InvalidTransferException('Le montant doit être positif, avec deux décimales au plus.');
        }
        if ($fromId === $toId) {
            throw new InvalidTransferException("L'émetteur et le destinataire doivent être différents.");
        }

        $this->pdo->beginTransaction();
        try {
            $balances = $this->lockBalances($fromId, $toId);

            if (self::toCents($balances[$fromId]) < self::toCents($amount)) {
                throw new InsufficientFundsException('Solde insuffisant.');
            }

            // CAST : le paramètre est envoyé comme texte, on impose un calcul en décimal exact.
            $this->pdo->prepare('UPDATE accounts SET balance = balance - CAST(? AS DECIMAL(15,2)) WHERE id = ?')
                ->execute([$amount, $fromId]);
            $this->pdo->prepare('UPDATE accounts SET balance = balance + CAST(? AS DECIMAL(15,2)) WHERE id = ?')
                ->execute([$amount, $toId]);
            $this->pdo->prepare('INSERT INTO transactions (from_account_id, to_account_id, amount) VALUES (?, ?, ?)')
                ->execute([$fromId, $toId, $amount]);
            $transactionId = (int) $this->pdo->lastInsertId();

            $this->pdo->commit();
            return $transactionId;
        } catch (Throwable $e) {
            // Throwable : on annule quelle que soit la cause, métier ou technique, puis on relance.
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Verrouille les deux comptes, toujours du plus petit identifiant au plus grand.
     * Deux virements croisés (A vers B et B vers A) demandent donc leurs verrous
     * dans le même ordre : l'un attend l'autre, sans interblocage.
     * Une lecture par clé primaire à la fois garantit cet ordre et ne verrouille que ces lignes.
     *
     * @return array<int, string> solde par identifiant de compte
     */
    private function lockBalances(int $fromId, int $toId): array
    {
        $ids = [$fromId, $toId];
        sort($ids);

        $stmt = $this->pdo->prepare('SELECT balance FROM accounts WHERE id = ? FOR UPDATE');
        $balances = [];
        foreach ($ids as $id) {
            $stmt->execute([$id]);
            $balance = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($balance === false) {
                throw new AccountNotFoundException("Le compte n° $id n'existe pas.");
            }
            $balances[$id] = $balance;
        }
        return $balances;
    }

    /** "12.5" => 1250 : comparer des entiers évite les erreurs d'arrondi des flottants. */
    private static function toCents(string $amount): int
    {
        [$units, $decimals] = explode('.', $amount . '.', 3);
        return (int) $units * 100 + (int) str_pad($decimals, 2, '0');
    }
}

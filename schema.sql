-- Attention : ce script repart de zéro (il supprime les deux tables).
-- Les contraintes CHECK exigent MySQL >= 8.0.16 ou MariaDB >= 10.2.1.

SET NAMES utf8mb4;

DROP TABLE IF EXISTS transactions;
DROP TABLE IF EXISTS accounts;

CREATE TABLE accounts (
    id         INT UNSIGNED   NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_name VARCHAR(100)   NOT NULL,
    balance    DECIMAL(15,2)  NOT NULL DEFAULT 0.00,
    created_at DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_accounts_balance CHECK (balance >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE transactions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    from_account_id INT UNSIGNED    NOT NULL,
    to_account_id   INT UNSIGNED    NOT NULL,
    amount          DECIMAL(15,2)   NOT NULL,
    created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_transactions_amount   CHECK (amount > 0),
    CONSTRAINT chk_transactions_accounts CHECK (from_account_id <> to_account_id),
    -- Sert l'historique : ORDER BY created_at DESC, id DESC LIMIT n, sans tri.
    -- InnoDB ajoute la clé primaire à tout index secondaire : inutile d'y mettre id.
    INDEX idx_transactions_created_at (created_at),
    -- InnoDB crée lui-même un index sur chaque colonne de clé étrangère.
    CONSTRAINT fk_transactions_from FOREIGN KEY (from_account_id) REFERENCES accounts (id),
    CONSTRAINT fk_transactions_to   FOREIGN KEY (to_account_id)   REFERENCES accounts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO accounts (owner_name, balance) VALUES
    ('Alice Martin',  10000.00),
    ('Bruno Lefèvre',  5000.00),
    ('Chloé Dubois',   7500.00),
    ('David Nguyen',   2500.00),
    ('Emma Rossi',        0.00);

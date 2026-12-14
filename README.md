# Mini-Ledger PDO

Virement atomique entre comptes et historique optimisé, en PHP et PDO sur MySQL/MariaDB. Sans framework, sans Composer.

## Installer et lancer

Prérequis : PHP 8.0 ou plus avec `pdo_mysql`, et MySQL 8.0.16+ ou MariaDB 10.2.1+ (les versions plus anciennes ignorent les contraintes `CHECK`). Le projet a été testé avec PHP 8.6 et MySQL 8.4.

1. Créer la base et l'utilisateur, au choix :

   ```bash
   # Avec Docker
   docker run -d --name mini-ledger-mysql -p 127.0.0.1:3306:3306 \
     -e MYSQL_ROOT_PASSWORD=root_local -e MYSQL_DATABASE=mini_ledger \
     -e MYSQL_USER=ledger -e MYSQL_PASSWORD=change_me mysql:8.4
   ```

   ```sql
   -- Ou sur un serveur existant
   CREATE DATABASE mini_ledger CHARACTER SET utf8mb4;
   CREATE USER 'ledger'@'localhost' IDENTIFIED BY 'change_me';
   GRANT ALL ON mini_ledger.* TO 'ledger'@'localhost';
   ```

2. Configurer la connexion, puis adapter `.env` si besoin :

   ```bash
   cp .env.example .env
   ```

3. Créer les tables et les comptes de départ. **Ce script supprime les tables existantes.**

   ```bash
   mysql -h 127.0.0.1 -u ledger -p mini_ledger < schema.sql
   # ou, avec Docker :
   docker exec -i mini-ledger-mysql mysql -uledger -pchange_me mini_ledger < schema.sql
   ```

4. Insérer 20 000 transactions de test et afficher les deux `EXPLAIN` :

   ```bash
   php scripts/seed.php
   ```

5. Lancer le site :

   ```bash
   php -S localhost:8000 -t public
   ```

   - Virement : <http://localhost:8000/transfer.php>
   - Historique : <http://localhost:8000/history.php>

## Organisation

| Fichier | Rôle |
|---|---|
| `schema.sql` | Tables, contraintes, index, comptes de départ |
| `src/Database.php` | Connexion PDO, configurée par l'environnement |
| `src/TransferService.php` | Virement atomique et exceptions métier |
| `src/TransactionRepository.php` | Requête d'historique |
| `public/` | Pages de virement et d'historique |
| `scripts/seed.php` | Jeu de test et comparaison des `EXPLAIN` |

## Choix techniques et justifications

### Pourquoi `DECIMAL(15,2)` et pas un flottant ?

Un flottant est stocké en binaire et ne peut pas représenter exactement 0,10 : `0.1 + 0.2` donne `0.30000000000000004`. Sur des milliers d'opérations, ces écarts s'accumulent. `DECIMAL(15,2)` stocke la valeur décimale exacte, jusqu'à 9 999 999 999 999,99.

Le code PHP respecte la même règle. Les montants restent des chaînes, et le solde est comparé en centimes entiers. Dans les `UPDATE`, `CAST(? AS DECIMAL(15,2))` impose un calcul décimal, car le paramètre est envoyé comme du texte.

### Pourquoi des contraintes SQL, et pas seulement une vérification en PHP ?

Le PHP vérifie d'abord, pour donner un message clair à l'utilisateur. Mais il ne protège que les écritures qui passent par lui. Les contraintes s'appliquent aussi à un autre script, à une requête manuelle ou à un bug du service :

- `CHECK (balance >= 0)` : pas de découvert ;
- `CHECK (amount > 0)` : un montant négatif inverserait le sens du virement ;
- `CHECK (from_account_id <> to_account_id)` : pas de virement vers soi-même ;
- clés étrangères : pas de transaction vers un compte inexistant, ni de suppression d'un compte qui a un historique.

### Quelles options PDO, et pourquoi ?

- **`ERRMODE_EXCEPTION`** : toute erreur SQL lève une exception, ce qui déclenche le `rollBack`. C'est le défaut depuis PHP 8, mais l'écrire rend ce choix visible.
- **`FETCH_ASSOC`** : chaque ligne est un tableau indexé par nom de colonne, sans les doublons numériques du mode par défaut.
- **`ATTR_EMULATE_PREPARES => false`** : par défaut, PDO MySQL insère lui-même les valeurs échappées dans le texte SQL. Sans émulation, le serveur reçoit le SQL d'un côté et les valeurs de l'autre : une valeur ne peut jamais être interprétée comme du SQL. Contrepartie : un aller-retour de plus pour préparer la requête.
- **`charset=utf8mb4` dans le DSN** : les accents et tout l'Unicode passent correctement, et PDO connaît l'encodage réel de la connexion.

Les paramètres de connexion viennent de l'environnement, ou de `.env`, qui est exclu de Git.

### Que se passe-t-il si une erreur survient au milieu du virement ?

Le débit, le crédit et l'insertion sont dans une même transaction SQL. Si une étape échoue, le `catch (Throwable)` appelle `rollBack()` et les soldes reviennent à leur état initial. Si PHP s'arrête ou si la connexion tombe avant le `commit`, MySQL annule lui-même la transaction.

L'exception est ensuite relancée, et la page distingue deux cas :

- **erreur métier** (`TransferException` : solde insuffisant, compte inexistant, saisie invalide) : code 422 et message précis ;
- **erreur technique** (`PDOException`, etc.) : code 500 et message générique. Le détail va dans le journal.

Vérifié en provoquant une erreur avec un trigger sur l'insertion, donc après le débit et le crédit : aucun solde n'a changé.

### Pourquoi `FOR UPDATE`, et pourquoi cet ordre de verrouillage ?

**`FOR UPDATE`** : sans verrou, deux virements simultanés pourraient lire le même solde de 100 €, l'estimer suffisant tous les deux et débiter chacun 80 €. Avec le verrou, le second attend la fin du premier et lit le solde à jour.

**L'ordre croissant des identifiants** : supposons un virement de 1 vers 2 et un autre de 2 vers 1 en même temps. Si chacun verrouille d'abord son émetteur, chacun attend ensuite le compte tenu par l'autre : c'est un interblocage. En verrouillant toujours le plus petit identifiant d'abord, l'un des deux attend simplement son tour.

Les lignes sont verrouillées par deux lectures successives sur la clé primaire. L'ordre est ainsi garanti par le code, sans dépendre du plan choisi par MySQL.

Vérifié avec 6 processus concurrents et 1 800 virements croisés entre deux comptes : aucun interblocage, et une somme des soldes inchangée.

### Comment le N+1 est-il évité ?

La version naïve lit N transactions, puis cherche les noms ligne par ligne : jusqu'à 2N requêtes de plus, soit 101 requêtes pour 50 lignes. Ici, une seule requête joint `accounts` deux fois, avec l'alias `src` pour l'émetteur et `dst` pour le destinataire :

```sql
SELECT t.created_at, t.amount, src.owner_name AS from_name, dst.owner_name AS to_name
FROM transactions t
JOIN accounts src ON src.id = t.from_account_id
JOIN accounts dst ON dst.id = t.to_account_id
ORDER BY t.created_at DESC, t.id DESC
LIMIT ?
```

### Pourquoi cet index précis ?

```sql
INDEX idx_transactions_created_at (created_at)
```

La requête veut les 50 transactions les plus récentes. Sorties réelles de `php scripts/seed.php`, sur MySQL 8.4 avec 20 000 transactions et `LIMIT 50` :

**Avant l'index**

```
table | type | possible_keys | key | key_len | ref | rows | filtered | Extra
t | ALL | fk_transactions_from,fk_transactions_to | NULL | NULL | NULL | 19871 | 100 | Using filesort
src | eq_ref | PRIMARY | PRIMARY | 4 | mini_ledger.t.from_account_id | 1 | 100 | NULL
dst | eq_ref | PRIMARY | PRIMARY | 4 | mini_ledger.t.to_account_id | 1 | 100 | NULL
```

**Après l'index**

```
table | type | possible_keys | key | key_len | ref | rows | filtered | Extra
t | index | fk_transactions_from,fk_transactions_to | idx_transactions_created_at | 5 | NULL | 50 | 100 | Backward index scan
src | eq_ref | PRIMARY | PRIMARY | 4 | mini_ledger.t.from_account_id | 1 | 100 | NULL
dst | eq_ref | PRIMARY | PRIMARY | 4 | mini_ledger.t.to_account_id | 1 | 100 | NULL
```

- **Avant** : MySQL lit toute la table (`ALL`, environ 20 000 lignes estimées), puis la trie (`Using filesort`).
- **Après** : il parcourt l'index depuis la fin (`Backward index scan`) et s'arrête après 50 lignes, sans tri.
- **Mesure** : avec `EXPLAIN ANALYZE`, environ 5,3 ms sans l'index et 0,2 ms avec, sur une exécution locale.

Pourquoi pas une autre solution ?

- **Les index des clés étrangères** (créés par InnoDB) servent à chercher par compte, pas à trier par date.
- **`(created_at, id)`** serait redondant : InnoDB ajoute déjà la clé primaire à la fin de tout index secondaire, ce qui suffit pour le tri sur `id`.
- **Un index couvrant** avec les comptes et le montant éviterait 50 lectures par clé primaire, mais il serait plus gros et ralentirait chaque insertion, pour un gain faible ici.
- **Aucun index** : le coût de l'historique augmenterait avec la taille de la table.

**L'index n'est pas toujours utilisé.** Avec 5 000 transactions, MySQL l'ignorait : la table tenait dans 17 pages, et tout lire lui semblait moins cher. Pour `LIMIT 50`, il ne l'utilisait pas encore à 10 000 lignes, mais l'utilisait à 15 000. C'est pourquoi le jeu de test en contient 20 000.

## Limites connues

Le projet se concentre sur la base de données. Il n'a ni authentification, ni protection CSRF, ni pagination de l'historique : ne pas l'exposer tel quel sur Internet.

<?php
declare(strict_types=1);

final class Database
{
    public static function connect(): PDO
    {
        self::loadEnvFile(__DIR__ . '/../.env');

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            self::env('DB_HOST'),
            self::env('DB_PORT'),
            self::env('DB_NAME')
        );

        return new PDO($dsn, self::env('DB_USER'), self::env('DB_PASSWORD'), [
            // Toute erreur SQL lève une exception : aucun échec silencieux au milieu d'un virement.
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Vraies requêtes préparées : le SQL et les valeurs partent séparément au serveur.
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }

    /** Charge .env s'il existe ; une variable déjà définie dans l'environnement reste prioritaire. */
    private static function loadEnvFile(string $path): void
    {
        if (!is_file($path)) {
            return;
        }
        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = array_map('trim', explode('=', $line, 2));
            if (getenv($name) === false) {
                putenv("$name=$value");
            }
        }
    }

    private static function env(string $name): string
    {
        $value = getenv($name);
        if ($value === false) {
            throw new RuntimeException("Variable d'environnement manquante : $name");
        }
        return $value;
    }
}

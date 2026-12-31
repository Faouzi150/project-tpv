<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;
use Throwable;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        return self::$pdo ??= self::connect();
    }

    private static function connect(): PDO
    {
        $c = (array) (Config::get('database') ?: Config::get('mysql'));
        if ($c['user'] === '' || (Config::get('app.env') === 'production' &&
            (strtolower($c['user']) === 'root' || strlen($c['pass']) < 16))) {
            throw new \RuntimeException('Configuration du compte applicatif MySQL invalide.');
        }

        $dsn = ((string) $c['socket']) !== ''
            ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $c['socket'], $c['name'], $c['charset'])
            : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset']);

        $pdo = new PDO($dsn, (string) $c['user'], (string) $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // vraies requêtes préparées (anti-injection)
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);

        // Dates en UTC, mode SQL strict, collation explicite
        $pdo->exec(sprintf(
            "SET NAMES %s COLLATE %s", $c['charset'], $c['collation']
        ));
        $pdo->exec(sprintf(
            "SET time_zone = '%s', sql_mode = '%s'",
            $c['timezone'], $c['sql_mode']
        ));

        return $pdo;
    }

    /**
     * Requête préparée. Types liés selon la valeur (indispensable pour LIMIT).
     * Avec les vraies requêtes préparées, chaque paramètre nommé ne peut apparaître qu'une fois.
     *
     * @param array<int|string, mixed> $params
     */
    public static function query(string $sql, array $params = []): PDOStatement
    {
        $statement = self::pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $name = is_int($key) ? $key + 1 : ':' . ltrim($key, ':');
            $type = match (true) {
                is_int($value)  => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default         => PDO::PARAM_STR,
            };
            $statement->bindValue($name, $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    /** @return list<array<string, mixed>> */
    public static function select(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public static function selectOne(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** Retourne le nombre de lignes affectées. */
    public static function execute(string $sql, array $params = []): int
    {
        return self::query($sql, $params)->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        self::query($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * Transaction avec reprise automatique en cas de deadlock (erreur MySQL 1213).
     * Si une transaction est déjà ouverte, le code s'y intègre sans en ouvrir une autre.
     */
    public static function transaction(callable $work, int $maxAttempts = 3): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $work($pdo);
        }
        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $work($pdo);
                $pdo->commit();
                return $result;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($attempt < $maxAttempts && self::driverCode($e) === 1213) {
                    usleep(random_int(20_000, 80_000) * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    /** Code d'erreur MySQL (ex. 1213 deadlock, 1062 doublon, 51011 conflit de bus), 0 si inconnu. */
    public static function driverCode(Throwable $e): int
    {
        return $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
    }
}

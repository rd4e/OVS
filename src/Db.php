<?php
declare(strict_types=1);

namespace Ovs;

final class Db
{
    private function __construct(private readonly \PDO $pdo)
    {
    }

    public static function connect(): self
    {
        $pdo = new \PDO(
            Config::dbDsn(),
            Config::dbUser(),
            Config::dbPassword(),
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $pdo->exec("SET NAMES utf8mb4, time_zone = '+00:00'");

        return new self($pdo);
    }

    /**
     * Returns all rows (array of associative arrays).
     */
    public function query(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Returns the first row or null.
     */
    public function record(string $sql, array $params = []): ?array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * For INSERT/UPDATE/DELETE, returns the number of affected rows.
     */
    public function exec(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }
}

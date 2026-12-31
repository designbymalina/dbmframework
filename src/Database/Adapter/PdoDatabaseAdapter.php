<?php

/**
 * Application: DbM Framework
 * A lightweight PHP framework for building web applications.
 *
 * @author Artur Malinowski
 * @copyright Design by Malina (All Rights Reserved)
 * @license MIT
 * @link https://www.dbm.org.pl
 *
 * @TODO! Adapter warto rozszerzyć o __construct() -> $dbCollation
 * Docelowy przykład: "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci"
 *
 * Następnie:
 *
 * $this->pdo->exec(
 *  $dbCollation !== null
 *   ? "SET NAMES {$dbCharset} COLLATE {$dbCollation}"
 *   : "SET NAMES {$dbCharset}"
 * );
 *
 * Ważne: $dbCharset i $dbCollation powinny być walidowane względem dozwolonych wartości,
 * ponieważ nie są parametrami, które można bezpośrednio bindować w SQL.
 *
 * Testowanie po $this->pdo = new PDO();
 * $charset = $this->pdo->query('SELECT @@character_set_client AS client, @@character_set_connection AS connection_charset,
 *  @@character_set_results AS results_charset, @@collation_connection AS collation'
 * )->fetch(PDO::FETCH_ASSOC);
 * dump($charset);
 *
 * Dalsze informacje
 * Szczególnie ważny: import SQL i metoda importSqlFile().
 * SET NAMES ustawione podczas inicjalizacji PDO nie gwarantuje zachowania tych ustawień przez cały import.
 * Plik SQL może zawierać własne instrukcje SET NAMES, które zmienią kodowanie sesji.
 * Dodatkowo PDO::exec() nie jest uniwersalnym mechanizmem importowania wielozapytaniowych plików SQL.
 * Warto potraktować import jako osobny obszar do dopracowania.
 * w przyszłości warto rozważyć, czy inicjalizacja połączenia powinna być wydzielona do prywatnej metody, np. initializeConnection().
 * Gdy dojdzie obsługa MySQL, MariaDB, PostgreSQL i SQLite, łatwiej będzie utrzymać różnice między sterownikami.
 */

declare(strict_types=1);

namespace Dbm\Database\Adapter;

use Dbm\Database\Builder\CrudQueryBuilder;
use Dbm\Database\Builder\PdoSelectQueryBuilder;
use Dbm\Database\Contracts\CrudQueryBuilderInterface;
use Dbm\Database\Exceptions\QueryException;
use Dbm\Database\Hydrator\RowHydrator;
use Dbm\Database\Contracts\DatabaseInterface;
use Dbm\Database\Contracts\ResultInterface;
use Dbm\Database\Contracts\SelectQueryBuilderInterface;
use Dbm\Database\Hydrator\SmartHydrator;
use Dbm\Debug\DebugRegistry;
use Dbm\Infrastructure\Log\Logger;
use PDO;
use PDOException;

final class PdoDatabaseAdapter implements DatabaseInterface
{
    private PDO $pdo;
    private Logger $logger;
    private CrudQueryBuilder $builder;
    private RowHydrator $hydrator;

    public function __construct(
        string $dbHost,
        string $dbUser,
        string $dbPassword,
        string $dbPort = '3306',
        string $dbCharset = 'utf8mb4',
        string $driver = 'mysql',
        ?string $dbName = null,
    ) {
        $this->logger = new Logger();
        $this->builder = new CrudQueryBuilder();

        $this->hydrator = new RowHydrator(
            new SmartHydrator()
        );

        $dsn = match ($driver) {
            'sqlite' => "sqlite::memory:",
            default  => $dbName
                ? "$driver:host=$dbHost;port=$dbPort;dbname=$dbName;charset=$dbCharset"
                : "$driver:host=$dbHost;port=$dbPort;charset=$dbCharset",
        };

        if ($driver === 'sqlite') {
            $this->pdo = new PDO($dsn);
            return;
        }

        try {
            $this->pdo = new PDO(
                $dsn,
                $dbUser,
                $dbPassword,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => true,
                ]
            );

            // @INFO: Można rozszerzyć o COLLATE -> Patrz na opis wyżej.
            $this->validateCharset($dbCharset);

            $this->pdo->exec(
                "SET NAMES {$dbCharset}"
            );
        } catch (PDOException $exception) {
            $this->logger->critical(
                'PDO connection failed',
                ['exception' => $exception]
            );
            throw $exception;
        }
    }

    /* ========================
     * DATABASE CONTROL
     * ======================== */
    public function databaseExists(string $database): bool
    {
        $sql = 'SHOW DATABASES LIKE ' . $this->pdo->quote($database);

        try {
            $stmt = $this->pdo->query($sql);
            return (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            $this->wrapQueryException($e, $sql);
        }
    }

    public function selectDatabase(string $database): void
    {
        $sql = "USE `$database`";

        try {
            $this->pdo->exec($sql);
        } catch (PDOException $e) {
            $this->wrapQueryException($e, $sql);
        }
    }

    /* ========================
     * QUERY BUILDERS
     * ======================== */

    public function builder(): CrudQueryBuilderInterface
    {
        return $this->builder;
    }

    public function createQueryBuilder(): SelectQueryBuilderInterface
    {
        return new PdoSelectQueryBuilder();
    }

    /* ========================
     * QUERY EXECUTION
     * ======================== */

    public function query(string $sql, array $params = [], array $types = []): ResultInterface
    {
        $start = microtime(true);

        try {
            $stmt = $this->pdo->prepare($this->cleanSql($sql));

            $this->bindParameters($stmt, $params, $types);

            $stmt->execute();

            $time = (microtime(true) - $start) * 1000;

            if ($toolbar = DebugRegistry::getToolbar()) {
                $toolbar->collectSQL($sql, $time);
            }

            return new PdoResultAdapter($stmt);
        } catch (PDOException $exception) {
            $this->wrapQueryException($exception, $sql, $params);
        }
    }

    public function fetch(string $sql, array $params = [], array $types = []): ?array
    {
        $stmt = $this->query($sql, $params);
        $row  = $stmt->fetch();
        return $row ?: null;
    }

    public function fetchAll(string $sql, array $params = [], array $types = []): array
    {
        return $this->query($sql, $params)->fetchAll() ?: [];
    }

    public function execute(string $sql, array $params = [], array $types = []): bool
    {
        try {
            $stmt = $this->pdo->prepare($this->cleanSql($sql));

            $this->bindParameters($stmt, $params, $types);

            return $stmt->execute();
        } catch (PDOException $exception) {
            $this->wrapQueryException($exception, $sql, $params);
        }
    }

    /* ========================
     * TRANSACTIONS
     * ======================== */

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollback(): void
    {
        $this->pdo->rollBack();
    }

    /* ========================
     * HYDRATION
     * ======================== */

    /**
     * Hydrate database row into an object.
     *
     * Hydration is provided by DBM Framework and is independent
     * of the underlying database adapter or ORM.
     *
     * Database adapters must support DBM hydration regardless
     * of whether they use PDO, Doctrine or another database layer.
     *
     * @param array<string,mixed>|null $row
     */
    public function hydrate(?array $row, ?string $class = null): ?object
    {
        return $this->hydrator->hydrate($row, $class);
    }

    /**
     * Hydrate multiple database rows into objects.
     *
     * Hydration is provided by DBM Framework and is independent
     * of the underlying database adapter or ORM.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,object|null>
     */
    public function hydrateAll(array $rows, ?string $class = null): array
    {
        return $this->hydrator->hydrateAll($rows, $class);
    }

    /* ========================
     * UTILITIES
     * ======================== */

    public function getLastInsertId(): string
    {
        return $this->pdo->lastInsertId();
    }

    public function importSqlFile(string $filePath): bool
    {
        if (!is_file($filePath)) {
            return false;
        }

        return $this->pdo->exec(file_get_contents($filePath)) !== false;
    }

    public function close(): void
    {
        unset($this->pdo);
    }

    private function cleanSql(string $sql): string
    {
        return preg_replace('/\s+/', ' ', trim($sql));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function wrapQueryException(PDOException $e, string $sql, array $params = []): never
    {
        $this->logger->critical('PDO query failed', [
            'sql' => $sql,
            'params' => $params,
            'exception' => $e,
        ]);

        throw new QueryException($sql, $params, $e);
    }

    /**
     * Bind query parameters using their native PHP types.
     *
     * @param array<string|int, mixed> $params
     * @param array<string|int, int> $types
     */
    private function bindParameters(
        \PDOStatement $stmt,
        array $params,
        array $types = []
    ): void {
        foreach ($params as $key => $value) {
            $type = $types[$key] ?? match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };

            $parameter = is_int($key)
                ? $key + 1
                : (str_starts_with((string) $key, ':')
                    ? (string) $key
                    : ':' . $key);

            $stmt->bindValue($parameter, $value, $type);
        }
    }

    /* ========================
     * VALIDATION
     * ======================== */
    private function validateCharset(string $charset): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $charset)) {
            throw new \InvalidArgumentException(
                'Invalid database character set.'
            );
        }
    }
}

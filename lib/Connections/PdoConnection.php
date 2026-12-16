<?php

namespace PHPNomad\MySql\Integration\Connections;

use PDO;
use PDOException;
use PHPNomad\Di\Interfaces\CanReset;
use PHPNomad\Logger\Interfaces\LoggerStrategy;
use Throwable;

/**
 * Lazily-opened PDO connection for the PDO database strategies.
 *
 * Accepts the same configuration shape consumers passed to SafeMySQL
 * (host / user / pass / db / port / charset), so migrating off the
 * abandoned colshrapnel/safemysql backend is a binding swap. An existing
 * PDO instance can also be wrapped directly via fromPdo() — useful for
 * tests and for applications that manage their own connection.
 */
class PdoConnection implements CanReset
{
    protected ?PDO $pdo = null;

    /** @var array<string, mixed> */
    protected array $config;

    /** True when the connection wraps a PDO the application owns, so there is no config to reopen it with. */
    protected bool $wrapped = false;

    protected ?LoggerStrategy $logger;

    /**
     * @param array{host?: string, user?: string, pass?: string, db?: string, port?: int, charset?: string} $config
     * @param LoggerStrategy|null $logger Receives a warning when reset() rolls back a transaction or reconnects.
     */
    public function __construct(array $config = [], ?LoggerStrategy $logger = null)
    {
        $this->config = $config;
        $this->logger = $logger;
    }

    public static function fromPdo(PDO $pdo): static
    {
        // Late static binding preserves the public factory contract for consumer subclasses.
        // @phpstan-ignore new.static
        $connection = new static();
        $connection->pdo = $pdo;
        $connection->wrapped = true;

        return $connection;
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    /**
     * Prepares the connection for the next request in a long-running worker.
     *
     * A healthy connection stays open. The check is one `SELECT 1`. An open
     * transaction is rolled back and logged, because it belongs to a request
     * that has ended. If the server dropped the connection, this reopens it
     * from the config the connection was built with. A PDO the application
     * passed to fromPdo() cannot be reopened, so it is dropped and the next
     * pdo() call fails with the driver's error.
     */
    public function reset(): void
    {
        if ($this->pdo === null) {
            return;
        }

        if (!$this->isAlive($this->pdo)) {
            $this->warn('Database connection was lost between requests. Reopening it.');
            $this->replace();

            return;
        }

        try {
            if ($this->pdo->inTransaction()) {
                $this->warn('A database transaction was still open when the request ended. Rolling it back.');
                $this->pdo->rollBack();
            }
        } catch (Throwable) {
            // A failed rollback means the connection is unusable. Replace it.
            $this->replace();
        }
    }

    protected function replace(): void
    {
        $this->pdo = null;

        if ($this->wrapped) {
            return;
        }

        try {
            $this->pdo = $this->connect();
        } catch (Throwable $e) {
            // Leave it closed. The next pdo() call retries and reports the failure.
            $this->warn('Could not reopen the database connection: ' . $e->getMessage());
        }
    }

    protected function isAlive(PDO $pdo): bool
    {
        try {
            $statement = $pdo->query('SELECT 1');

            return $statement !== false && $statement->fetchColumn() !== false;
        } catch (PDOException) {
            return false;
        }
    }

    protected function warn(string $message): void
    {
        try {
            $this->logger?->warning($message);
        } catch (Throwable) {
            // Logging must never break the reset.
        }
    }

    protected function connect(): PDO
    {
        $host = $this->config['host'] ?? 'localhost';
        $port = (int) ($this->config['port'] ?? 3306);
        $db = $this->config['db'] ?? '';
        $charset = $this->config['charset'] ?? 'utf8mb4';

        return new PDO(
            "mysql:host={$host};port={$port};dbname={$db};charset={$charset}",
            $this->config['user'] ?? 'root',
            $this->config['pass'] ?? '',
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Parity with the mysqli-based SafeMySQL backend this
                // strategy replaces: all column values arrive as strings.
                // Consumers were written against that typing; native
                // int/float fetches would silently change cache-key
                // hashing and strict comparisons downstream.
                PDO::ATTR_STRINGIFY_FETCHES => true,
            ]
        );
    }
}

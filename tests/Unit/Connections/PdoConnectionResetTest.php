<?php

namespace PHPNomad\MySql\Integration\Tests\Unit\Connections;

use PDO;
use PHPNomad\Di\Interfaces\CanReset;
use PHPNomad\MySql\Integration\Connections\PdoConnection;
use PHPNomad\MySql\Integration\Tests\Integration\Fixtures\RecordingLogger;
use PHPNomad\MySql\Integration\Tests\TestCase;

/**
 * Reset runs between requests in a long-running worker. It needs a live
 * MySQL server to prove reconnection, so those tests skip when TEST_MYSQL_DSN
 * is not set.
 */
class PdoConnectionResetTest extends TestCase
{
    public function testImplementsCanReset(): void
    {
        $this->assertInstanceOf(CanReset::class, new PdoConnection());
    }

    public function testResetBeforeFirstUseDoesNotConnect(): void
    {
        // Host is unreachable on purpose. A reset that connected would throw.
        $connection = new PdoConnection(['host' => '203.0.113.1', 'port' => 1]);
        $connection->reset();
        $this->addToAssertionCount(1);
    }

    public function testResetKeepsAHealthyConnection(): void
    {
        $connection = $this->mysqlConnection();
        $pdo = $connection->pdo();
        $connectionId = $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

        $connection->reset();

        $this->assertSame($pdo, $connection->pdo());
        $this->assertSame($connectionId, $connection->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn());
    }

    public function testResetReopensAConnectionTheServerKilled(): void
    {
        $connection = $this->mysqlConnection();
        $pdo = $connection->pdo();
        $oldId = $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();

        $this->killConnection($oldId);
        $connection->reset();

        $this->assertNotSame($pdo, $connection->pdo());
        $this->assertNotSame($oldId, $connection->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn());
    }

    public function testResetRollsBackAnOpenTransactionAndLogsIt(): void
    {
        $logger = new RecordingLogger();
        $connection = $this->mysqlConnection($logger);
        $pdo = $connection->pdo();
        $pdo->beginTransaction();

        $connection->reset();

        $this->assertSame($pdo, $connection->pdo());
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame('warning', $logger->entries[0]['level']);
    }

    public function testResetLogsWhenItReconnects(): void
    {
        $logger = new RecordingLogger();
        $connection = $this->mysqlConnection($logger);
        $this->killConnection($connection->pdo()->query('SELECT CONNECTION_ID()')->fetchColumn());

        $connection->reset();

        $this->assertSame('warning', $logger->entries[0]['level']);
    }

    private function mysqlConnection(?RecordingLogger $logger = null): PdoConnection
    {
        $config = $this->mysqlConfig();

        return new PdoConnection($config, $logger);
    }

    /** @return array{host: string, port: int, db: string, user: string, pass: string} */
    private function mysqlConfig(): array
    {
        $dsn = getenv('TEST_MYSQL_DSN');
        if (!$dsn) {
            $this->markTestSkipped('TEST_MYSQL_DSN is not set.');
        }

        $parts = [];
        foreach (explode(';', substr($dsn, strlen('mysql:'))) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => ''];
            $parts[$key] = $value;
        }

        $config = [
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 3306),
            'db' => $parts['dbname'] ?? '',
            'user' => getenv('TEST_MYSQL_USER') ?: 'root',
            'pass' => getenv('TEST_MYSQL_PASS') ?: 'root',
        ];

        try {
            (new PdoConnection($config))->pdo();
        } catch (\PDOException) {
            $this->markTestSkipped('The test MySQL server is not reachable.');
        }

        return $config;
    }

    private function killConnection(string|int $id): void
    {
        $admin = (new PdoConnection($this->mysqlConfig()))->pdo();
        $admin->exec('KILL ' . (int) $id);
        usleep(100000);
    }
}

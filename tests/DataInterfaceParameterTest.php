<?php
/*
 * This file is part of POOL (PHP Object-Oriented Library)
 *
 * (c) Alexander Manhart <alexander@manhart-it.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types = 1);

namespace pool\tests;

use PHPUnit\Framework\TestCase;
use pool\classes\Database\Connection;
use pool\classes\Database\DAO;
use pool\classes\Database\DAO\Informix_DAO;
use pool\classes\Database\DAO\MSSQL_DAO;
use pool\classes\Database\DataInterface;
use pool\classes\Database\Driver;
use pool\classes\Database\Driver\MSSQL;
use pool\classes\Database\Operator;

class DataInterfaceParameterTest extends TestCase
{
    public function testFetchRowSetSkipsColumnsWithoutPhpType(): void
    {
        $driver = new CapturingDriver();
        $driver->rows = [[
            'untyped' => '12',
            'typed' => '12',
        ]];
        $interface = DataInterface::createDataInterface([
            'host' => 'fake',
            'database' => ['pool_test_fetch_types' => 'fake_db'],
            'auth' => 'pool_test_no_auth',
        ], $driver);

        try {
            $rowSet = $interface->fetchRowSet((object)[], metaData: [
                'columns' => [
                    'untyped' => ['type' => 'int'],
                    'typed' => ['type' => 'int', 'phpType' => 'int'],
                ],
            ]);

            $this->assertSame([[
                'untyped' => '12',
                'typed' => 12,
            ]], $rowSet);
        }
        finally {
            $interface->unregister();
            $interface->close();
        }
    }

    public function testQueryWithoutParamsPassesEmptyParams(): void
    {
        $driver = new CapturingDriver();
        $interface = DataInterface::createDataInterface([
            'host' => 'fake',
            'database' => ['pool_test_params_empty' => 'fake_db'],
            'auth' => 'pool_test_no_auth',
        ], $driver);

        try {
            DataInterface::query('SELECT 1', 'pool_test_params_empty');

            $this->assertSame([], $driver->queries[0]['params']);
        }
        finally {
            $interface->unregister();
            $interface->close();
        }
    }

    public function testQueryWithParamsPassesStatementParams(): void
    {
        $driver = new CapturingDriver();
        $interface = DataInterface::createDataInterface([
            'host' => 'fake',
            'database' => ['pool_test_params_values' => 'fake_db'],
            'auth' => 'pool_test_no_auth',
        ], $driver);

        try {
            DataInterface::query('SELECT * FROM test WHERE id = ? AND name = ?', 'pool_test_params_values', [5, 'name']);

            $this->assertSame([5, 'name'], $driver->queries[0]['params']);
        }
        finally {
            $interface->unregister();
            $interface->close();
        }
    }

    public function testCreateDaoUsesInformixFallbackForInformixDriver(): void
    {
        $driver = new CapturingInformixDriver();
        $interface = DataInterface::createDataInterface([
            'host' => 'fake',
            'database' => ['pool_test_informix_dao' => 'fake_db'],
            'auth' => 'pool_test_no_auth',
        ], $driver);

        try {
            $dao = DAO::createDAO('RemoteTable', 'pool_test_informix_dao');

            $this->assertInstanceOf(Informix_DAO::class, $dao);
        }
        finally {
            $interface->unregister();
            $interface->close();
        }
    }

    public function testMssqlFallbackDaoQuotesFilterStringsAsUnicodeLiterals(): void
    {
        $driver = $this->getStubBuilder(MSSQL::class)->disableOriginalConstructor()
            ->onlyMethods(['connect', 'close', 'getTableColumnsInfo'])->getStub();
        $driver->method('connect')->willReturn(new Connection(null, $driver));
        $driver->method('getTableColumnsInfo')->willReturn([[], [], []]);
        $interface = DataInterface::createDataInterface([
            'host' => 'fake',
            'database' => ['pool_test_mssql_dao' => 'fake_db'],
            'auth' => 'pool_test_no_auth',
        ], $driver);

        try {
            $dao = DAO::createDAO('RemoteTable', 'pool_test_mssql_dao');

            $this->assertInstanceOf(MSSQL_DAO::class, $dao);
            $filter = new \ReflectionMethod(DAO::class, 'buildFilter');
            foreach (["O'Connor" => "N'O''Connor'", '東京' => "N'東京'", '' => "N''"] as $value => $literal) {
                self::assertSame("name = $literal", $filter->invoke($dao, [['name', Operator::equal, $value]], null, true));
            }
        }
        finally {
            $interface->unregister();
            $interface->close();
        }
    }
}

class CapturingDriver extends Driver
{
    protected static int $port = 0;

    protected static string $name = 'capture';

    protected static string $provider = '';

    public array $queries = [];

    public array $rows = [];

    public function __construct()
    {
        parent::__construct();
    }

    public function numRows(mixed $result): int|false
    {
        return 0;
    }

    public function hasRows(mixed $result): bool
    {
        return false;
    }

    public function setCharset(string $charset): static
    {
        return $this;
    }

    public function connect(
        DataInterface $dataInterface,
        string $hostname,
        int $port = 0,
        string $username = '',
        string $password = '',
        string $database = '',
        ...$options
    ): Connection {
        return new Connection((object)['host' => $hostname, 'database' => $database], $this);
    }

    public function query(Connection $connection, string $query, array $statementParams = []): mixed
    {
        $this->queries[] = [
            'query' => $query,
            'params' => $statementParams,
        ];
        return (object)['query' => $query];
    }

    public function fetch(mixed $result): array|null|false
    {
        return array_shift($this->rows) ?? false;
    }

    public function free(mixed $result): void
    {
    }

    public function close(Connection $connection): void
    {
    }

    public function errors(?Connection $connection = null): array
    {
        return [];
    }

    public function getLastId(Connection $connection): int|string
    {
        return 0;
    }

    public function affectedRows(Connection $connection, mixed $result): int|false
    {
        return 0;
    }

    public function getTableColumnsInfo(Connection $connection, string $database, string $table): array
    {
        return [[], [], []];
    }

    public function setTransactionIsolationLevel(Connection $connection, string $level): bool
    {
        return true;
    }

    public function getTransactionIsolationLevel(Connection $connection): string
    {
        return '';
    }

    public function beginTransaction(Connection $connection): bool
    {
        return true;
    }

    public function commit(Connection $connection): bool
    {
        return true;
    }

    public function rollback(Connection $connection): bool
    {
        return true;
    }

    public function autocommit(Connection $connection, bool $enable): bool
    {
        return true;
    }

    public function inTransaction(Connection $connection): bool
    {
        return false;
    }

    public function createSavePoint(Connection $connection, string $savepoint): bool
    {
        return true;
    }

    public function rollbackToSavePoint(Connection $connection, string $savepoint): bool
    {
        return true;
    }

    public function releaseSavePoint(Connection $connection, string $savepoint): bool
    {
        return true;
    }

    public function getServerVersion(Connection $connection): string
    {
        return '';
    }
}

class CapturingInformixDriver extends CapturingDriver
{
    protected static string $name = 'informix';

    public static function getDefaultDAOClass(): string
    {
        return Informix_DAO::class;
    }
}

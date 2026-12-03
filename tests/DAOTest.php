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

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use pool\classes\Core\RecordSet;
use pool\classes\Database\Commands;
use pool\classes\Database\DAO\Informix_DAO;
use pool\classes\Database\DAO\MSSQL_DAO;
use pool\classes\Database\DAO\MySQL_DAO;
use pool\classes\Database\Operator;
use pool\classes\Database\SelectLock;
use pool\classes\Database\SqlStatement;
use pool\classes\Exception\SecurityException;

class DAOTest extends TestCase
{
    public static function binaryEqualFilters(): iterable
    {
        yield 'MariaDB/MySQL' => [MySQL_DAO::class, '(name1 = ? AND name1 = CONVERT(? USING utf8mb4) COLLATE utf8mb4_bin)'];
        yield 'MSSQL' => [MSSQL_DAO::class, 'CONVERT(nvarchar(max), name1) COLLATE Latin1_General_100_BIN2 = CONVERT(nvarchar(max), ?)'];
        yield 'Informix' => [Informix_DAO::class, 'CAST(name1 AS LVARCHAR) = CAST(? AS LVARCHAR)'];
    }

    #[DataProvider('binaryEqualFilters')]
    public function testBinaryEqualBuildsDialectSpecificFilter(string $daoClass, string $expected): void
    {
        $dao = self::getStubBuilder($daoClass)->disableOriginalConstructor()->onlyMethods(['quoteString'])->getStub();
        $prefix = $daoClass === MSSQL_DAO::class ? 'N' : '';
        $dao->method('quoteString')->willReturnCallback(static fn(string $value): string => "$prefix'".str_replace("'", "''", $value)."'");
        $filter = new \ReflectionMethod($dao, 'buildFilter');
        $cases = [
            ["Müller's ", "$prefix'Müller''s '"],
            [0, '0'],
            [false, 'false'],
            [['a'], "($prefix'a')"],
            [['a', 'b'], "($prefix'a', $prefix'b')"],
            [new SqlStatement('other.name1'), 'other.name1'],
            [new SqlStatement("UPPER('abc')"), "UPPER('abc')"],
            [new SqlStatement('(SELECT other.name1 FROM other WHERE other.id = 1)'), '(SELECT other.name1 FROM other WHERE other.id = 1)'],
        ];
        foreach ($cases as [$value, $operand]) {
            $binary = ['name1', Operator::binaryEqual, $value];
            self::assertSame(str_replace('?', $operand, $expected), $filter->invoke($dao, [$binary], null, true));
        }
        $combined = [['name1', Operator::equal, "O'Connor"], ['name1', Operator::binaryEqual, 'Müller']];
        self::assertSame("name1 = $prefix'O''Connor' and ".str_replace('?', "$prefix'Müller'", $expected), $filter->invoke($dao, $combined, null, true));
    }

    public function testInFilterQuotesEachListValue(): void
    {
        $dao = TestUserDao::createWithColumns('emailAddress');
        $result = $dao->getMultiple(filter: [['emailAddress', Operator::in, ['a', 'b']]]);
        self::assertStringEndsWith("WHERE emailAddress in ('a', 'b')", $this->sqlFrom($result));
    }

    public function testBinaryEqualNullUsesTheExistingEqualityAssertion(): void
    {
        $dao = TestUserDao::createWithColumns('emailAddress');
        if ((int)ini_get('zend.assertions') === 1) $this->expectException(\AssertionError::class);
        $result = $dao->getMultiple(filter: [['emailAddress', Operator::binaryEqual, null]]);
        self::assertStringEndsWith(
            'WHERE (emailAddress = NULL AND emailAddress = CONVERT(NULL USING utf8mb4) COLLATE utf8mb4_bin)',
            $this->sqlFrom($result),
        );
    }

    public static function selectLocks(): iterable
    {
        yield 'exclusive' => [[SelectLock::forUpdate], 'FOR UPDATE'];
        yield 'shared, wait' => [[SelectLock::lockInShareMode, SelectLock::wait(5)], 'LOCK IN SHARE MODE WAIT 5'];
        yield 'no wait' => [[SelectLock::forUpdate, SelectLock::nowait], 'FOR UPDATE NOWAIT'];
        yield 'skip locked' => [[SelectLock::forUpdate, SelectLock::skipLocked], 'FOR UPDATE SKIP LOCKED'];
        yield 'explicit SQL clause' => [[new SqlStatement('FOR UPDATE WAIT 10')], 'FOR UPDATE WAIT 10'];
    }

    #[DataProvider('selectLocks')]
    public function testSelectLocksFollowSortingAndLimitWithoutLeakingIntoNextQuery(array $options, string $suffix): void
    {
        $dao = TestUserDao::createWithColumns('emailAddress');
        $sql = $this->sqlFrom($dao->getMultiple(
            7, filter: [['deleted', Operator::equal, false]],
            sorting: ['idUser' => 'ASC'], limit: [1], options: ['DISTINCT', ...$options],
        ));
        $this->assertSame(
            "SELECT DISTINCT `User`.`emailAddress` FROM `testDB`.`User` WHERE idUser=7 AND deleted = false ORDER BY idUser ASC LIMIT 1 $suffix",
            $sql,
        );
        $this->assertSame('SELECT `User`.`emailAddress` FROM `testDB`.`User` WHERE idUser=7', $this->sqlFrom($dao->get(7)));
    }

    public function testSelectFromKeepsJoinAndSelectModifiersWhenAddingLock(): void
    {
        $dao = new class extends TestUserDao {
            public function __construct() { parent::__construct(); }

            public function joined(): RecordSet
            {
                return $this->selectFrom(
                    "$this LEFT JOIN Profile ON Profile.idUser = User.idUser",
                    filter: [['User.idUser', Operator::equal, 7]], options: ['DISTINCT', SelectLock::forUpdate],
                );
            }
        };
        $dao->setColumns('emailAddress');
        $this->assertSame(
            'SELECT DISTINCT `User`.`emailAddress` FROM `testDB`.`User` LEFT JOIN Profile ON Profile.idUser = User.idUser WHERE User.idUser = 7 FOR UPDATE',
            $this->sqlFrom($dao->joined()),
        );
    }

    public function testGetMultipleWithoutConditionsOmitsWhereClause(): void
    {
        $sql = $this->sqlFrom(TestUserDao::create(throws: true)->setColumns('emailAddress')->getMultiple());

        $this->assertSame(
            'SELECT `User`.`emailAddress` FROM `testDB`.`User`',
            $sql,
        );
    }

    public function testGetMultipleWithFilterBuildsWhereClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('emailAddress', 'deleted')
                ->getMultiple(
                    filter: [
                        ['emailAddress', Operator::like, '%@mail.local'],
                        ['deleted', Operator::equal, false],
                    ],
                    sorting: ['emailAddress' => 'ASC'],
                    limit: [0, 10],
                ),
        );

        $this->assertSame(
            "SELECT `User`.`emailAddress`, `User`.`deleted` FROM `testDB`.`User` WHERE emailAddress like '%@mail.local' and deleted = false ORDER BY emailAddress ASC LIMIT 0, 10",
            $sql,
        );
    }

    public function testGetMultipleCombinesIdAndFilterWithAnd(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('emailAddress')
                ->getMultiple(
                    id: 5,
                    filter: [['deleted', Operator::equal, false]],
                ),
        );

        $this->assertSame(
            'SELECT `User`.`emailAddress` FROM `testDB`.`User` WHERE idUser=5 AND deleted = false',
            $sql,
        );
    }

    public function testGetMultipleWithParenthesizedFilterDoesNotInjectLeadingAnd(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('deleted')
                ->getMultiple(filter: [
                    '(',
                    ['deleted', Operator::equal, false],
                    ')',
                ]),
        );

        $this->assertSame(
            'SELECT `User`.`deleted` FROM `testDB`.`User` WHERE ( deleted = false )',
            $sql,
        );
    }

    public function testGetCountWithoutConditionsOmitsWhereClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->getCount(),
        );

        $this->assertSame(
            'SELECT COUNT(*) AS `count` FROM `testDB`.`User`',
            $sql,
        );
    }

    public function testGetCountWithGroupedCollisionFilterBuildsWhereClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->getCount(filter: [
                '(',
                ['emailAddress', Operator::like, '%@mail.local'],
                Operator::or,
                ['deleted', Operator::equal, false],
                ') and',
                ['idUser', Operator::notEqual, 5],
            ]),
        );

        $this->assertSame(
            "SELECT COUNT(*) AS `count` FROM `testDB`.`User` WHERE ( emailAddress like '%@mail.local' or deleted = false ) and idUser != 5",
            $sql,
        );
    }

    public function testGetCountWithNestedGroupFilterBuildsWhereClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->getCount(filter: [
                [
                    [
                        ['emailAddress', Operator::equal, 'user@mail.local'],
                        ['deleted', Operator::equal, false],
                    ],
                    Operator::or,
                ],
                ['idUser', Operator::notEqual, 5],
            ]),
        );

        $this->assertSame(
            "SELECT COUNT(*) AS `count` FROM `testDB`.`User` WHERE (emailAddress = 'user@mail.local' or deleted = false) and idUser != 5",
            $sql,
        );
    }

    public function testGetMultipleWithHavingBuildsHavingClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('deleted')
                ->getMultiple(
                    groupBy: ['deleted' => 'ASC'],
                    having: [
                        '(',
                        ['deleted', Operator::equal, false],
                        ')',
                    ],
                ),
        );

        $this->assertSame(
            'SELECT `User`.`deleted` FROM `testDB`.`User` GROUP BY deleted ASC HAVING ( deleted = false )',
            $sql,
        );
    }

    public function testDeleteMultipleWithoutFilterOmitsWhereClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->deleteMultiple(),
        );

        $this->assertSame(
            'DELETE FROM `testDB`.`User`',
            $sql,
        );
    }

    public function testDeleteBuildsWhereClauseFromPrimaryKey(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->delete(5),
        );

        $this->assertSame(
            'DELETE FROM `testDB`.`User` WHERE idUser=5',
            $sql,
        );
    }

    public function testUpdateBuildsWhereClauseFromPrimaryKey(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->update([
                'idUser' => 5,
                'deleted' => true,
            ]),
        );

        $this->assertSame(
            'UPDATE `testDB`.`User` SET `deleted`=true WHERE idUser=5',
            $sql,
        );
    }

    public function testUpdateMultipleWithoutFilterThrowsSecurityException(): void
    {
        $this->expectException(SecurityException::class);

        TestUserDao::create(throws: true)->updateMultiple(
            data: ['deleted' => true],
            filter_rules: [],
        );
    }

    public function testUpdateMultipleWithFilterBuildsWhereClause(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->updateMultiple(
                data: ['deleted' => true],
                filter_rules: [['idUser', Operator::notEqual, 5]],
            ),
        );

        $this->assertSame(
            'UPDATE `testDB`.`User` SET `deleted`=true WHERE idUser != 5',
            $sql,
        );
    }

    public function testUpdateWithCommandUsesRawSqlExpression(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->update([
                'idUser' => 5,
                'deleted' => Commands::Reset,
            ]),
        );

        $this->assertSame(
            'UPDATE `testDB`.`User` SET `deleted`=DEFAULT(deleted) WHERE idUser=5',
            $sql,
        );
    }

    public function testUpdateWithSqlStatementKeepsStatementUnquoted(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->update([
                'idUser' => 5,
                'created' => new SqlStatement('CURRENT_TIMESTAMP()'),
            ]),
        );

        $this->assertSame(
            'UPDATE `testDB`.`User` SET `created`=CURRENT_TIMESTAMP() WHERE idUser=5',
            $sql,
        );
    }

    public function testUpdateWithDateTimeFormatsAssignmentValue(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->update([
                'idUser' => 5,
                'created' => new DateTimeImmutable('2024-02-03 04:05:06'),
            ]),
        );

        $this->assertSame(
            "UPDATE `testDB`.`User` SET `created`='2024-02-03 04:05:06' WHERE idUser=5",
            $sql,
        );
    }

    public function testUpdateWithArrayKeepsLegacyFirstElementBehavior(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)->update([
                'idUser' => 5,
                'user' => ['first', 'second'],
            ]),
        );

        $this->assertSame(
            "UPDATE `testDB`.`User` SET `user`='first' WHERE idUser=5",
            $sql,
        );
    }

    public function testGetMultipleWithSqlStatementFilterKeepsStatementUnquoted(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('created')
                ->getMultiple(filter: [
                    ['created', Operator::greaterEqual, new SqlStatement('CURRENT_DATE()')],
                ]),
        );

        $this->assertSame(
            'SELECT `User`.`created` FROM `testDB`.`User` WHERE created >= CURRENT_DATE()',
            $sql,
        );
    }

    public function testGetMultipleWithDateTimeFilterFormatsDateValue(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('created')
                ->getMultiple(filter: [
                    ['created', Operator::equal, new DateTimeImmutable('2024-02-03 04:05:06')],
                ]),
        );

        $this->assertSame(
            "SELECT `User`.`created` FROM `testDB`.`User` WHERE created = '2024-02-03 04:05:06'",
            $sql,
        );
    }

    public function testGetMultipleWithDateTimeFilterSupportsCustomFormatString(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('created')
                ->getMultiple(filter: [
                    ['created', Operator::equal, new DateTimeImmutable('2024-02-03 04:05:06'), 'Y-m-d'],
                ]),
        );

        $this->assertSame(
            "SELECT `User`.`created` FROM `testDB`.`User` WHERE created = '2024-02-03'",
            $sql,
        );
    }

    public function testGetMultipleComparesColumnsWithSqlStatement(): void
    {
        $sql = $this->sqlFrom(
            TestUserDao::create(throws: true)
                ->setColumns('emailAddress')
                ->getMultiple(filter: [
                    ['emailAddress', Operator::equal, new SqlStatement('User.emailAddress')],
                ]),
        );

        $this->assertSame(
            'SELECT `User`.`emailAddress` FROM `testDB`.`User` WHERE emailAddress = User.emailAddress',
            $sql,
        );
    }

    private function sqlFrom(RecordSet $recordSet): string
    {
        $sql = $recordSet->getRaw()[0] ?? '';
        return preg_replace('/\s+/', ' ', trim((string)$sql)) ?? '';
    }
}

class SqlCapturingMySqlDao extends MySQL_DAO
{
    public function quoteString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    protected function execute(string $sql, ?callable $customCallback = null): RecordSet
    {
        return new RecordSet([trim($sql)]);
    }
}

class TestUserDao extends SqlCapturingMySqlDao
{
    protected static ?string $databaseName = 'testDB';

    protected static ?string $tableName = 'User';

    protected array $pk = [
        'idUser',
    ];

    protected array $columns = [
        'idUser',
        'emailAddress',
        'user',
        'password',
        'deleted',
        'deactivated',
        'creator',
        'created',
    ];
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\Service\ListRelationHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Schema\TcaSchema;
use TYPO3\CMS\Core\Schema\TcaSchemaFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Core's purging needs a database; the integration suite covers it. The related tables here have no versions. */
#[CoversClass(ListRelationHandler::class)]
final class ListRelationHandlerTest extends TestCase
{
    private const array CONFIG = ['type' => 'group', 'allowed' => 'tx_a,tx_b', 'MM' => 'tx_mm'];

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        GeneralUtility::resetSingletonInstances([]);
    }

    public function testGroupsTheRelationsByRecordInTheOrderRead(): void
    {
        $handler = $this->createHandler([
            ['uid_local' => 2, 'uid_foreign' => 21, 'tablenames' => 'tx_b'],
            ['uid_local' => '1', 'uid_foreign' => '20', 'tablenames' => 'tx_a'],
            ['uid_local' => 2, 'uid_foreign' => 20],
            ['uid_local' => 2, 'uid_foreign' => 0],
        ]);

        self::assertSame(
            [
                1 => [['id' => 20, 'table' => 'tx_a']],
                2 => [['id' => 21, 'table' => 'tx_b'], ['id' => 20, 'table' => 'tx_a']],
                3 => [],
            ],
            $handler->readMany('tx_a,tx_b', 'tx_mm', [1, 2, 3], 'tx_team', self::CONFIG),
        );
    }

    public function testReadsAReverseRelationFromTheOtherSide(): void
    {
        $handler = $this->createHandler([['uid_local' => 20, 'uid_foreign' => 1, 'tablenames' => 'tx_team']]);
        $config = ['type' => 'select', 'foreign_table' => 'tx_a', 'MM' => 'tx_mm', 'MM_opposite_field' => 'teams'];

        self::assertSame([1 => [['id' => 20, 'table' => 'tx_a']]], $handler->readMany('tx_a', 'tx_mm', [1], 'tx_team', $config));
    }

    /** TYPO3 v13 and v14 treat such a row differently, so core has to answer for that record. */
    public function testLeavesARecordWithAnUnexpectedTableNameToCore(): void
    {
        $handler = $this->createHandler([
            ['uid_local' => 1, 'uid_foreign' => 20, 'tablenames' => 'tx_other'],
            ['uid_local' => 1, 'uid_foreign' => 21, 'tablenames' => 'tx_a'],
            ['uid_local' => 2, 'uid_foreign' => 20, 'tablenames' => 'tx_a'],
        ]);

        self::assertSame(
            [1 => null, 2 => [['id' => 20, 'table' => 'tx_a']]],
            $handler->readMany('tx_a,tx_b', 'tx_mm', [1, 2], 'tx_team', self::CONFIG),
        );
    }

    public function testLeavesEveryRecordToCoreWhenTheConfigurationAddsSql(): void
    {
        $config = [...self::CONFIG, 'MM_table_where' => 'AND tx_mm.uid_local = ###THIS_UID###'];

        self::assertSame(
            [1 => null, 2 => null],
            $this->createHandler([])->readMany('tx_a,tx_b', 'tx_mm', [1, 2], 'tx_team', $config),
        );
    }

    /** @param list<array<string, int|string>> $rows */
    private function createHandler(array $rows): ListRelationHandler
    {
        $schema = $this->createStub(TcaSchema::class);
        $schema->method('hasCapability')->willReturn(false);
        $schema->method('hasField')->willReturn(false);
        $schemaFactory = $this->createStub(TcaSchemaFactory::class);
        $schemaFactory->method('has')->willReturnCallback(static fn(string $name): bool => in_array($name, ['tx_a', 'tx_b'], true));
        $schemaFactory->method('get')->willReturn($schema);
        GeneralUtility::addInstance(TcaSchemaFactory::class, $schemaFactory);

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(...[...$rows, false]);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        foreach (['select', 'from', 'where', 'andWhere', 'orderBy', 'addOrderBy'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('executeQuery')->willReturn($result);
        $connection = $this->createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);
        GeneralUtility::addInstance(ConnectionPool::class, $connectionPool);

        $handler = new ListRelationHandler();
        $handler->setWorkspaceId(0);

        return $handler;
    }
}

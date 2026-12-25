<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\Service\MmRelationResolver;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Service\WorkspaceContextService;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Context\UserAspect;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\PagePermissionRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[CoversClass(RecordService::class)]
final class RecordServiceTest extends TestCase
{
    protected function setUp(): void
    {
        for ($i = 0; $i < 10; $i++) {
            GeneralUtility::addInstance(DeletedRestriction::class, $this->createStub(DeletedRestriction::class));
        }
    }

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
    }

    /** No TCA is set up in these tests, so the resolver has no MM fields and rows pass through unchanged. */
    private function createMmRelationResolver(): MmRelationResolver
    {
        return new MmRelationResolver(new TcaSchemaService(), new WorkspaceContextService());
    }

    public function testFindByUidReturnsRecordWhenFound(): void
    {
        $expectedRecord = ['uid' => 1, 'title' => 'Test Page'];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($expectedRecord);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $record = $service->findByUid('pages', 1, ['uid', 'title']);

        self::assertSame($expectedRecord, $record);
    }

    public function testFindByUidReturnsNullWhenNotFound(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $record = $service->findByUid('pages', 999, ['uid', 'title']);

        self::assertNull($record);
    }

    public function testFindByUidAppliesDeletedRestriction(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(['uid' => 1, 'title' => 'Test']);

        $restrictions = $this->createMock(QueryRestrictionContainerInterface::class);
        $restrictions->expects(self::atLeastOnce())->method('add');

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'0'");
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $service->findByUid('pages', 1, ['uid', 'title']);
    }

    public function testFindExistingUidsReturnsOnlyExistingUids(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([['uid' => 1], ['uid' => 3]]);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $existing = $service->findExistingUids('pages', [1, 2, 3]);

        self::assertSame([1, 3], $existing);
    }

    public function testFindExistingUidsKeepsTheGivenOrder(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([['uid' => 1], ['uid' => 3], ['uid' => 7]]);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());

        self::assertSame([7, 1, 3], $service->findExistingUids('pages', [7, 2, 1, 7, 3]));
    }

    public function testFindExistingUidsReturnsEmptyArrayForEmptyInput(): void
    {
        $connectionPool = $this->createStub(ConnectionPool::class);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $existing = $service->findExistingUids('pages', []);

        self::assertSame([], $existing);
    }

    public function testFindByPidReturnsRecordsAndTotal(): void
    {
        $expectedRecords = [
            ['uid' => 1, 'title' => 'Page 1'],
            ['uid' => 2, 'title' => 'Page 2'],
        ];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(5);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($expectedRecords);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('where')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('where')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->findByPid('pages', 0, 2, 0, ['uid', 'title']);

        self::assertSame($expectedRecords, $result['records']);
        self::assertSame(5, $result['total']);
    }

    /** A page shorter than its limit is the last one, so its size already tells the total. */
    public function testCountsOnlyWhenThePageDoesNotTellTheTotal(): void
    {
        $rows = [['uid' => 1], ['uid' => 2]];

        self::assertSame(['records' => $rows, 'total' => 2], $this->createPagingService($rows, 0)->findByPid('pages', 0, 3, 0, ['uid']));
        self::assertSame(['records' => $rows, 'total' => 6], $this->createPagingService($rows, 0)->search('pages', [], 3, 4, ['uid']));
        self::assertSame(['records' => [], 'total' => 0], $this->createPagingService([], 0)->findByPid('pages', 0, 3, 0, ['uid']));
        // A full page may have successors, and an empty one past the start may be past the end.
        self::assertSame(['records' => $rows, 'total' => 9], $this->createPagingService($rows, 1)->search('pages', [], 2, 0, ['uid']));
        self::assertSame(['records' => [], 'total' => 9], $this->createPagingService([], 1)->findByPid('pages', 0, 3, 50, ['uid']));
    }

    public function testReportsHasMoreInsteadOfCountingWhenNoTotalIsWanted(): void
    {
        $rows = [['uid' => 1], ['uid' => 2], ['uid' => 3]];

        self::assertSame(
            ['records' => [['uid' => 1], ['uid' => 2]], 'hasMore' => true],
            $this->createPagingService($rows, 0)->search('pages', [], 2, 0, ['uid'], includeTotal: false),
        );
        self::assertSame(
            ['records' => $rows, 'hasMore' => false],
            $this->createPagingService($rows, 0)->findByPid('pages', 0, 3, 0, ['uid'], includeTotal: false),
        );
    }

    /** @param list<array<string, int>> $rows */
    private function createPagingService(array $rows, int $expectedCounts): RecordService
    {
        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($rows);
        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(9);
        $countQueryBuilder = $this->createMock(QueryBuilder::class);
        $countQueryBuilder->method('expr')->willReturn($this->createStub(ExpressionBuilder::class));
        $countQueryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));
        $countQueryBuilder->expects(self::exactly($expectedCounts))->method('executeQuery')->willReturn($countResult);
        foreach (['select', 'count', 'from', 'where', 'andWhere', 'setMaxResults', 'setFirstResult', 'orderBy', 'addOrderBy'] as $method) {
            $listQueryBuilder->method($method)->willReturnSelf();
            $countQueryBuilder->method($method)->willReturnSelf();
        }

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($listQueryBuilder, $countQueryBuilder);

        return new RecordService(
            $connectionPool,
            new WorkspaceContextService(),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );
    }

    public function testFindByPidAcceptsOptionalLanguageFilter(): void
    {
        $expectedRecords = [['uid' => 1, 'title' => 'Page 1']];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(1);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($expectedRecords);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('where')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('where')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->findByPid('pages', 0, 20, 0, ['uid', 'title'], 0, 'sys_language_uid');

        self::assertSame($expectedRecords, $result['records']);
        self::assertSame(1, $result['total']);
    }

    public function testSearchReturnsRecordsAndTotal(): void
    {
        $expectedRecords = [
            ['uid' => 1, 'title' => 'Hello World'],
        ];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(1);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($expectedRecords);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search('pages', ['title' => ['operator' => 'like', 'value' => 'Hello']], 20, 0, ['uid', 'title']);

        self::assertSame($expectedRecords, $result['records']);
        self::assertSame(1, $result['total']);
    }

    public function testSearchWithPidFilter(): void
    {
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search('pages', ['title' => ['operator' => 'like', 'value' => 'Test']], 20, 0, ['uid', 'title'], 5);

        self::assertSame([], $result['records']);
        self::assertSame(0, $result['total']);
    }

    public function testSearchEscapesLikeWildcards(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn(0);
        $result->method('fetchAllAssociative')->willReturn([]);

        $captured = [];

        $expr = $this->createStub(ExpressionBuilder::class);
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expr);
        $queryBuilder->method('escapeLikeWildcards')
            ->willReturnCallback(static fn(string $v): string => str_replace(['%', '_'], ['\\%', '\\_'], $v));
        $queryBuilder->method('createNamedParameter')
            ->willReturnCallback(function (mixed $value) use (&$captured): string {
                $captured[] = $value;

                return "'p'";
            });
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('setFirstResult')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $service->search('pages', ['title' => ['operator' => 'like', 'value' => '50%_x']], 20, 0, ['uid', 'title']);

        self::assertContains('%50\\%\\_x%', $captured);
    }

    public function testFindByPidClampsNegativeOffsetToZero(): void
    {
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);
        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);

        $capturedOffsets = [];

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('setFirstResult')
            ->willReturnCallback(function (int $offset) use (&$capturedOffsets, $queryBuilder): QueryBuilder {
                $capturedOffsets[] = $offset;

                return $queryBuilder;
            });
        $callCount = 0;
        $queryBuilder->method('executeQuery')
            ->willReturnCallback(function () use (&$callCount, $listResult, $countResult): Result {
                $callCount++;

                return $callCount === 1 ? $countResult : $listResult;
            });

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $service->findByPid('pages', 1, 20, -50, ['uid', 'title']);

        self::assertSame([0], $capturedOffsets);
    }

    public function testSearchWithEqOperator(): void
    {
        $expectedRecords = [['uid' => 1, 'title' => 'Home']];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(1);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($expectedRecords);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search('pages', ['title' => ['operator' => 'eq', 'value' => 'Home']], 20, 0, ['uid', 'title']);

        self::assertSame($expectedRecords, $result['records']);
        self::assertSame(1, $result['total']);
    }

    public function testSearchWithNullOperator(): void
    {
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search('pages', ['title' => ['operator' => 'null', 'value' => '']], 20, 0, ['uid', 'title']);

        self::assertSame([], $result['records']);
        self::assertSame(0, $result['total']);
    }

    public function testSearchWithInOperator(): void
    {
        $expectedRecords = [['uid' => 1, 'title' => 'Page 1'], ['uid' => 3, 'title' => 'Page 3']];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(2);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($expectedRecords);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search('pages', ['uid' => ['operator' => 'in', 'value' => '1,3']], 20, 0, ['uid', 'title']);

        self::assertSame($expectedRecords, $result['records']);
        self::assertSame(2, $result['total']);
    }

    public function testSearchWithCustomOrderBy(): void
    {
        $expectedRecords = [['uid' => 2, 'title' => 'Alpha'], ['uid' => 1, 'title' => 'Beta']];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(2);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($expectedRecords);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search(
            'pages',
            ['title' => ['operator' => 'like', 'value' => '']],
            20,
            0,
            ['uid', 'title'],
            null,
            'title',
            'DESC',
        );

        self::assertSame($expectedRecords, $result['records']);
        self::assertSame(2, $result['total']);
    }

    /** @param list<array{string, string}> $expected */
    #[DataProvider('searchOrderProvider')]
    public function testSearchBreaksTiesByUid(?string $orderBy, string $direction, array $expected): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn(0);
        $result->method('fetchAllAssociative')->willReturn([]);

        $orders = [];
        $queryBuilder = $this->createQueryBuilderStub();
        foreach (['select', 'count', 'from', 'andWhere', 'setMaxResults', 'setFirstResult'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        foreach (['orderBy', 'addOrderBy'] as $method) {
            $queryBuilder->method($method)->willReturnCallback(
                static function (string $field, ?string $order = null) use (&$orders, $queryBuilder): QueryBuilder {
                    $orders[] = [$field, (string) $order];

                    return $queryBuilder;
                },
            );
        }
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $service->search('pages', [], 20, 0, ['uid', 'title'], null, $orderBy, $direction);

        self::assertSame($expected, $orders);
    }

    /** @return iterable<string, array{string|null, string, list<array{string, string}>}> */
    public static function searchOrderProvider(): iterable
    {
        yield 'a field that can repeat' => ['title', 'DESC', [['title', 'DESC'], ['uid', 'DESC']]];
        yield 'uid itself' => ['uid', 'DESC', [['uid', 'DESC']]];
        yield 'no field given' => [null, 'ASC', [['uid', 'ASC']]];
    }

    public function testSearchWithInvalidOrderDirectionDefaultsToAsc(): void
    {
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $result = $service->search(
            'pages',
            ['title' => ['operator' => 'like', 'value' => 'Test']],
            20,
            0,
            ['uid', 'title'],
            null,
            null,
            'INVALID',
        );

        self::assertSame([], $result['records']);
        self::assertSame(0, $result['total']);
    }

    public function testFindFileReferencesReturnsReferences(): void
    {
        $expectedRows = [
            ['uid' => 201, 'uid_local' => 10, 'title' => 'Logo', 'description' => '', 'alternative' => '', 'link' => '', 'crop' => '', 'autoplay' => 0, 'sorting_foreign' => 1],
            ['uid' => 202, 'uid_local' => 11, 'title' => '', 'description' => '', 'alternative' => '', 'link' => '', 'crop' => '', 'autoplay' => 0, 'sorting_foreign' => 2],
        ];

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($expectedRows);
        // The parent-record visibility gate loads the record first; the same stub serves both queries.
        $result->method('fetchAssociative')->willReturn(['uid' => 100]);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $references = $service->findFileReferences('tt_content', 100, 'image');

        self::assertCount(2, $references);
        self::assertSame(201, $references[0]['uid']);
        self::assertSame(10, $references[0]['uid_local']);
        self::assertSame('Logo', $references[0]['title']);
    }

    public function testFindFileReferencesReturnsEmptyArrayWhenNoneFound(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);
        $result->method('fetchAssociative')->willReturn(['uid' => 999]);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $references = $service->findFileReferences('tt_content', 999, 'image');

        self::assertSame([], $references);
    }

    public function testFindFileReferencesReturnsEmptyArrayWhenParentRecordIsNotVisible(): void
    {
        // Parent record lookup yields nothing (e.g. hidden by the page-permission constraint):
        // reference metadata must not leak.
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);
        $result->method('fetchAllAssociative')->willReturn([['uid' => 201]]);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $references = $service->findFileReferences('tt_content', 100, 'image');

        self::assertSame([], $references);
    }

    public function testFindTranslationsReturnsTranslationRecords(): void
    {
        $expectedRows = [
            ['uid' => 87, 'sys_language_uid' => 1],
            ['uid' => 88, 'sys_language_uid' => 2],
        ];

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($expectedRows);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $translations = $service->findTranslations('pages', 42, 'sys_language_uid', 'l10n_parent');

        self::assertCount(2, $translations);
        self::assertSame(87, $translations[0]['uid']);
        self::assertSame(1, $translations[0]['sys_language_uid']);
        self::assertSame(88, $translations[1]['uid']);
        self::assertSame(2, $translations[1]['sys_language_uid']);
    }

    public function testFindTranslationsShowsWhatTheWorkspaceShows(): void
    {
        $service = new RecordService(
            $this->createOverlayConnectionPool([
                ['uid' => 87, 'language' => 1, 't3ver_oid' => 0],
                ['uid' => 88, 'language' => 2, 't3ver_oid' => 0],
                // The version of 88, which was moved in the workspace.
                ['uid' => 95, 'language' => 2, 't3ver_oid' => 88],
                ['uid' => 96, 'language' => 3, 't3ver_oid' => 0],
            ]),
            $this->createWorkspaceContext([87]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        self::assertSame(
            [['uid' => 88, 'sys_language_uid' => 2], ['uid' => 96, 'sys_language_uid' => 3]],
            $service->findTranslations('tx_test_team', 42, 'language', 'l10n_parent'),
        );
    }

    public function testSearchAppliesPagePermissionRestrictionForNonAdminOnPagesTable(): void
    {
        $addedToListRestrictions = [];

        $listRestrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $listRestrictions->method('add')
            ->willReturnCallback(function (object $restriction) use (&$addedToListRestrictions, $listRestrictions) {
                $addedToListRestrictions[] = $restriction;

                return $listRestrictions;
            });

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $listQueryBuilder = $this->createStub(QueryBuilder::class);
        $listQueryBuilder->method('getRestrictions')->willReturn($listRestrictions);
        $listQueryBuilder->method('expr')->willReturn($this->createStub(ExpressionBuilder::class));
        $listQueryBuilder->method('createNamedParameter')->willReturn("'0'");
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createEditorPermissionService(), $this->createMmRelationResolver());
        $service->search('pages', ['title' => ['operator' => 'eq', 'value' => 'x']], 20, 0, ['uid', 'title']);

        $pagePermissionRestrictions = array_filter(
            $addedToListRestrictions,
            static fn(object $restriction): bool => $restriction instanceof PagePermissionRestriction,
        );
        self::assertNotEmpty($pagePermissionRestrictions);
    }

    public function testSearchConstrainsNonPageTableToAccessiblePagesForNonAdmin(): void
    {
        $quoted = [];
        $listAndWhereCalled = false;

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);
        $listQueryBuilder->method('quoteIdentifier')->willReturnCallback(static function (string $identifier) use (&$quoted): string {
            $quoted[] = $identifier;

            return $identifier;
        });
        $listQueryBuilder->method('andWhere')
            ->willReturnCallback(function () use (&$listAndWhereCalled, $listQueryBuilder): QueryBuilder {
                $listAndWhereCalled = true;

                return $listQueryBuilder;
            });

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createEditorPermissionService(), $this->createMmRelationResolver());
        $service->search('tt_content', ['header' => ['operator' => 'eq', 'value' => 'x']], 20, 0, ['uid', 'header']);

        // The non-page table read must build a `pages` subquery and constrain the main query by it.
        self::assertContains('pages', $quoted);
        self::assertTrue($listAndWhereCalled);
    }

    public function testSearchKeepsRootLevelRecordsVisibleForNonAdminOnNonPageTable(): void
    {
        $capturedOrParts = null;

        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('eq')
            ->willReturnCallback(static fn(string $field, mixed $value): string => $field . ' = ' . $value);
        $expressionBuilder->method('in')
            ->willReturnCallback(
                static fn(string $field, string|array $value): string => $field . ' IN (' . (is_array($value) ? implode(',', $value) : $value) . ')',
            );
        $expressionBuilder->method('and')
            ->willReturnCallback(static fn(...$parts): CompositeExpression => CompositeExpression::and(...$parts));
        $expressionBuilder->method('or')
            ->willReturnCallback(static function (...$parts) use (&$capturedOrParts): CompositeExpression {
                $capturedOrParts = $parts;

                return CompositeExpression::or(...$parts);
            });

        $listQueryBuilder = $this->createStub(QueryBuilder::class);
        $listQueryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));
        $listQueryBuilder->method('quoteIdentifier')->willReturnArgument(0);
        $listQueryBuilder->method('expr')->willReturn($expressionBuilder);
        $listQueryBuilder->method('createNamedParameter')
            ->willReturnCallback(static fn(mixed $value): string => is_array($value) ? implode(',', $value) : (string) $value);
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('andWhere')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('andWhere')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (
                &$callCount,
                $listQueryBuilder,
                $countQueryBuilder,
            ): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createEditorPermissionService(), $this->createMmRelationResolver());
        $service->search('sys_redirect', [], 20, 0, ['uid', 'source_path']);

        // Root-level records (rootLevel tables like sys_redirect live at pid 0) must stay readable:
        // the constraint has to be `pid = 0 OR (pid in accessible pages within the webmounts)`,
        // not the page subquery alone.
        self::assertIsArray($capturedOrParts);
        self::assertSame('pid = 0', $capturedOrParts[0]);
        $accessible = (string) $capturedOrParts[1];
        self::assertStringContainsString('(pid IN (SELECT readable.uid FROM pages readable WHERE ', $accessible);
        self::assertStringContainsString(' AND (pid IN (WITH RECURSIVE mounted (uid) AS (', $accessible);
        self::assertStringContainsString('WHERE subpage.uid IN (1,2) UNION SELECT', $accessible);
    }

    public function testFindExistingUidsConstrainsNonPageTableToAccessiblePagesForNonAdmin(): void
    {
        [$quoted, $andWhereCalled] = $this->runNonAdminHelperQuery(
            static fn(RecordService $service) => $service->findExistingUids('tt_content', [1, 2, 3]),
        );

        // UID probing must honour the page-permission constraint, otherwise batch-tool "skipped"
        // responses become an existence oracle for records on restricted pages.
        self::assertContains('pages', $quoted);
        self::assertTrue($andWhereCalled);
    }

    public function testFindTranslationsConstrainsNonPageTableToAccessiblePagesForNonAdmin(): void
    {
        [$quoted, $andWhereCalled] = $this->runNonAdminHelperQuery(
            static fn(RecordService $service) => $service->findTranslations('tt_content', 42, 'sys_language_uid', 'l18n_parent'),
        );

        self::assertContains('pages', $quoted);
        self::assertTrue($andWhereCalled);
    }

    /**
     * Run a RecordService helper as a non-admin against stubbed query builders and report which
     * tables were queried and whether the main query was constrained via andWhere().
     *
     * @param callable(RecordService): mixed $call
     * @return array{list<string>, bool}
     */
    private function runNonAdminHelperQuery(callable $call): array
    {
        $quoted = [];
        $andWhereCalled = false;

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);
        $result->method('fetchOne')->willReturn(0);

        $mainQueryBuilder = $this->createQueryBuilderStub();
        $mainQueryBuilder->method('select')->willReturnSelf();
        $mainQueryBuilder->method('from')->willReturnSelf();
        $mainQueryBuilder->method('where')->willReturnSelf();
        $mainQueryBuilder->method('orderBy')->willReturnSelf();
        $mainQueryBuilder->method('executeQuery')->willReturn($result);
        $mainQueryBuilder->method('andWhere')
            ->willReturnCallback(function () use (&$andWhereCalled, $mainQueryBuilder): QueryBuilder {
                $andWhereCalled = true;

                return $mainQueryBuilder;
            });

        $mainQueryBuilder->method('quoteIdentifier')->willReturnCallback(static function (string $identifier) use (&$quoted): string {
            $quoted[] = $identifier;

            return $identifier;
        });

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($mainQueryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createEditorPermissionService(), $this->createMmRelationResolver());
        $call($service);

        return [$quoted, $andWhereCalled];
    }

    public function testFindByUidConfinesPagesReadsToWebmountsForNonAdmin(): void
    {
        $andWhereConditions = $this->capturePagesAndWhereConditions([7, 9]);

        // ACL SHOW alone is not enough — the page must also sit inside the user's webmounts.
        self::assertCount(1, $andWhereConditions);
        self::assertStringStartsWith('uid IN (WITH RECURSIVE mounted (uid) AS (', $andWhereConditions[0]);
        self::assertStringContainsString('WHERE subpage.uid IN (7,9) UNION SELECT', $andWhereConditions[0]);
    }

    public function testFindByUidDeniesPagesReadsWithoutWebmountsForNonAdmin(): void
    {
        $andWhereConditions = $this->capturePagesAndWhereConditions([]);

        // A non-admin without any webmount can reach no page at all.
        self::assertContains('1 = 0', $andWhereConditions);
    }

    public function testVersionReadConstraintAcceptsAPageThroughItsLiveUid(): void
    {
        $andWhereConditions = $this->capturePagesAndWhereConditions([7, 9], versions: true);

        // The version of a mount point is not itself among the webmount pages, the live page is.
        self::assertCount(1, $andWhereConditions);
        self::assertStringStartsWith('((uid IN (WITH RECURSIVE ', $andWhereConditions[0]);
        self::assertStringContainsString(') OR (t3ver_oid IN (WITH RECURSIVE ', $andWhereConditions[0]);
    }

    public function testThePageTreeHonoursTheRestrictionsASiteEnforces(): void
    {
        // The container of a real query holds them, a hand-written condition would not.
        self::assertStringContainsString('= mounted.uid WHERE (RESTRICTIONS))', $this->capturePagesAndWhereConditions([7])[0]);
    }

    public function testAMountOnTheRootStartsWithThePagesOnIt(): void
    {
        $andWhereConditions = $this->capturePagesAndWhereConditions([0]);

        self::assertStringContainsString('WHERE (subpage.uid IN (0) OR (subpage.pid = 0 AND (', $andWhereConditions[0]);
    }

    /**
     * Run a non-admin findByUid('pages', …) with the given webmounts and return every
     * condition string passed to andWhere().
     *
     * @param list<int> $webmounts
     * @return list<string>
     */
    private function capturePagesAndWhereConditions(array $webmounts, bool $versions = false): array
    {
        $andWhereConditions = [];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('in')
            ->willReturnCallback(
                static fn(string $field, string|array $value): string => $field . ' IN (' . (is_array($value) ? implode(',', $value) : $value) . ')',
            );
        $expressionBuilder->method('eq')
            ->willReturnCallback(static fn(string $field, mixed $value): string => $field . ' = ' . $value);

        $expressionBuilder->method('or')
            ->willReturnCallback(static fn(string ...$parts): CompositeExpression => CompositeExpression::or(...$parts));

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $restrictions->method('buildExpression')->willReturn(CompositeExpression::and('RESTRICTIONS'));
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('quoteIdentifier')->willReturnArgument(0);
        $queryBuilder->method('createNamedParameter')
            ->willReturnCallback(static fn(mixed $value): string => is_array($value) ? implode(',', $value) : (string) $value);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);
        $queryBuilder->method('andWhere')
            ->willReturnCallback(
                function (string|CompositeExpression ...$conditions) use (&$andWhereConditions, $queryBuilder): QueryBuilder {
                    foreach ($conditions as $condition) {
                        $andWhereConditions[] = (string) $condition;
                    }

                    return $queryBuilder;
                },
            );

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(true);
        $permissionService->method('isAdmin')->willReturn(false);
        $permissionService->method('getUserAspect')->willReturn(new UserAspect());
        $permissionService->method('getWebmounts')->willReturn($webmounts);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $permissionService, $this->createMmRelationResolver());
        if ($versions) {
            $service->applyVersionReadConstraint($queryBuilder, 'pages');
        } else {
            $service->findByUid('pages', 7, ['uid', 'title']);
        }

        return $andWhereConditions;
    }

    public function testCountAppliesPagePermissionRestrictionForNonAdminOnPagesTable(): void
    {
        $addedRestrictions = [];

        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $restrictions->method('add')
            ->willReturnCallback(function (object $restriction) use (&$addedRestrictions, $restrictions) {
                $addedRestrictions[] = $restriction;

                return $restrictions;
            });

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(3);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($this->createStub(ExpressionBuilder::class));
        $queryBuilder->method('createNamedParameter')->willReturn("'0'");
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($countResult);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createEditorPermissionService(), $this->createMmRelationResolver());
        $count = $service->count('pages');

        self::assertSame(['count' => 3, 'exact' => true], $count);
        $pagePermissionRestrictions = array_filter(
            $addedRestrictions,
            static fn(object $restriction): bool => $restriction instanceof PagePermissionRestriction,
        );
        self::assertNotEmpty($pagePermissionRestrictions);
    }

    public function testCountConstrainsNonPageTableToAccessiblePagesForNonAdmin(): void
    {
        $quoted = [];
        $andWhereCalled = false;

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);
        $countQueryBuilder->method('andWhere')
            ->willReturnCallback(function () use (&$andWhereCalled, $countQueryBuilder): QueryBuilder {
                $andWhereCalled = true;

                return $countQueryBuilder;
            });

        $countQueryBuilder->method('quoteIdentifier')->willReturnCallback(static function (string $identifier) use (&$quoted): string {
            $quoted[] = $identifier;

            return $identifier;
        });

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($countQueryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createEditorPermissionService(), $this->createMmRelationResolver());
        $service->count('tt_content', 5);

        // count() must honour the same page-permission constraint as search()/findByPid():
        // a `pages` subquery is built and the count query is constrained by it.
        self::assertContains('pages', $quoted);
        self::assertTrue($andWhereCalled);
    }

    public function testFindByUidThrowsWhenTableNotSelectable(): void
    {
        $connectionPool = $this->createStub(ConnectionPool::class);

        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(false);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $permissionService, $this->createMmRelationResolver());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Access denied: you do not have read permission for table "be_users".');

        $service->findByUid('be_users', 1, ['uid']);
    }

    public function testFindExistingUidsThrowsWhenTableNotSelectable(): void
    {
        $service = new RecordService(
            $this->createStub(ConnectionPool::class),
            new WorkspaceContextService(),
            $this->createDenyingPermissionService(),
            $this->createMmRelationResolver(),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1718100000);

        $service->findExistingUids('be_users', [1, 2]);
    }

    public function testFindFileReferencesThrowsWhenTableNotSelectable(): void
    {
        $service = new RecordService(
            $this->createStub(ConnectionPool::class),
            new WorkspaceContextService(),
            $this->createDenyingPermissionService(),
            $this->createMmRelationResolver(),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1718100000);

        $service->findFileReferences('be_users', 1, 'avatar');
    }

    public function testFindTranslationsThrowsWhenTableNotSelectable(): void
    {
        $service = new RecordService(
            $this->createStub(ConnectionPool::class),
            new WorkspaceContextService(),
            $this->createDenyingPermissionService(),
            $this->createMmRelationResolver(),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1718100000);

        $service->findTranslations('be_users', 1, 'sys_language_uid', 'l10n_parent');
    }

    public function testSearchThrowsOnUnknownOperator(): void
    {
        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());

        // ToolCallException reaches the MCP client verbatim, so the message must name the operator.
        $this->expectException(ToolCallException::class);
        $this->expectExceptionCode(1718100001);
        $this->expectExceptionMessageMatches('/Unsupported search operator "regexp"\. Supported operators: eq, /');

        $service->search('pages', ['title' => ['operator' => 'regexp', 'value' => 'x']], 20, 0, ['uid', 'title']);
    }

    /**
     * A workspace context standing in a non-live workspace on a workspace-aware table, whose
     * overlay drops the rows in $hiddenUids — what a DELETE_PLACEHOLDER does in a real workspace.
     *
     * @param list<int> $hiddenUids
     */
    /**
     * setMaxResults() used to be applied *before* the overlay, so a page came back short while
     * later records still existed, and the separate COUNT was never overlaid — `total` claimed 5
     * where only 3 rows are visible.
     */
    public function testSearchPaginatesOverTheOverlaidSetInAWorkspace(): void
    {
        $rows = [
            ['uid' => 1, 'title' => 'One'],
            ['uid' => 2, 'title' => 'Two'],
            ['uid' => 3, 'title' => 'Three'],
            ['uid' => 4, 'title' => 'Four'],
            ['uid' => 5, 'title' => 'Five'],
        ];

        $service = new RecordService(
            $this->createOverlayConnectionPool($rows),
            $this->createWorkspaceContext([2, 4]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        $result = $service->search('tt_content', [], 2, 0, ['uid', 'title']);

        self::assertSame([$rows[0], $rows[2]], $result['records']);
        self::assertTrue($result['hasMore']);
        self::assertArrayNotHasKey('total', $result);
        self::assertArrayHasKey('workspaceOverlay', $result);
    }

    /**
     * The second page must continue where the overlaid first page ended. Paging over the raw
     * ordering used to step past visible records, silently skipping them.
     */
    public function testSearchSecondPageDoesNotSkipOverlaidRecords(): void
    {
        $rows = [
            ['uid' => 1, 'title' => 'One'],
            ['uid' => 2, 'title' => 'Two'],
            ['uid' => 3, 'title' => 'Three'],
            ['uid' => 4, 'title' => 'Four'],
            ['uid' => 5, 'title' => 'Five'],
        ];

        $service = new RecordService(
            $this->createOverlayConnectionPool($rows),
            $this->createWorkspaceContext([2, 4]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        $result = $service->search('tt_content', [], 2, 2, ['uid', 'title']);

        self::assertSame([$rows[4]], $result['records']);
        self::assertFalse($result['hasMore']);
    }

    public function testFindByPidPaginatesOverTheOverlaidSetInAWorkspace(): void
    {
        $rows = [
            ['uid' => 1, 'title' => 'One'],
            ['uid' => 2, 'title' => 'Two'],
            ['uid' => 3, 'title' => 'Three'],
        ];

        $service = new RecordService(
            $this->createOverlayConnectionPool($rows),
            $this->createWorkspaceContext([2]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        $result = $service->findByPid('tt_content', 10, 20, 0, ['uid', 'title']);

        self::assertSame([$rows[0], $rows[2]], $result['records']);
        self::assertFalse($result['hasMore']);
        self::assertArrayNotHasKey('total', $result);
    }

    /** A SQL COUNT cannot be overlaid, so it used to disagree with what search() returned. */
    public function testCountCountsOverlaidRowsInAWorkspace(): void
    {
        $rows = [
            ['uid' => 1, 'title' => 'One'],
            ['uid' => 2, 'title' => 'Two'],
            ['uid' => 3, 'title' => 'Three'],
        ];

        $service = new RecordService(
            $this->createOverlayConnectionPool($rows),
            $this->createWorkspaceContext([2]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        self::assertSame(['count' => 2, 'exact' => true], $service->count('tt_content'));
    }

    /**
     * @param list<array<string, mixed>> $rows every query returns these rows
     */
    private function createOverlayConnectionPool(array $rows): ConnectionPool
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($rows);
        $result->method('fetchOne')->willReturn(count($rows));

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('setFirstResult')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        return $connectionPool;
    }

    private function createWorkspaceContext(array $hiddenUids): WorkspaceContextService
    {
        $context = $this->createStub(WorkspaceContextService::class);
        $context->method('isLive')->willReturn(false);
        $context->method('isTableWorkspaceAware')->willReturn(true);
        $context->method('getCurrentWorkspaceId')->willReturn(1);
        $visible = static fn(string $table, array $rows): array => array_values(array_filter(
            $rows,
            static fn(array $row): bool => !in_array($row['uid'], $hiddenUids, true),
        ));
        $context->method('overlayMany')->willReturnCallback($visible);
        $context->method('overlayList')->willReturnCallback(static function (string $table, array $rows) use ($visible): array {
            $moved = array_filter(array_column($rows, 't3ver_oid'));
            $listed = [];
            foreach ($visible($table, $rows) as $row) {
                if (!in_array($row['uid'], $moved, true)) {
                    $listed[] = ['uid' => ($row['t3ver_oid'] ?? 0) ?: $row['uid']] + $row;
                }
            }

            return $listed;
        });

        return $context;
    }

    /**
     * The MM field's column only stores the relation count, so a condition on it would match on
     * that count. The service has to refuse it before any SQL is built.
     */
    public function testSearchRejectsConditionOnMMField(): void
    {
        $GLOBALS['TCA']['tx_test_team'] = [
            'ctrl' => [],
            'columns' => [
                'groups' => ['config' => ['type' => 'select', 'foreign_table' => 'tx_test_group', 'MM' => 'tx_test_team_group_mm']],
            ],
        ];

        try {
            $queryBuilder = $this->createQueryBuilderStub();
            $queryBuilder->method('select')->willReturnSelf();
            $queryBuilder->method('count')->willReturnSelf();
            $queryBuilder->method('from')->willReturnSelf();
            $queryBuilder->method('andWhere')->willReturnSelf();

            $connectionPool = $this->createStub(ConnectionPool::class);
            $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

            $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());

            $this->expectException(ToolCallException::class);
            $this->expectExceptionCode(1725900002);
            $this->expectExceptionMessage('Field "groups" is a many-to-many relation and cannot be used as a search condition');

            $service->search('tx_test_team', ['groups' => ['operator' => 'eq', 'value' => '20']], 10, 0, ['uid', 'groups']);
        } finally {
            unset($GLOBALS['TCA']);
        }
    }

    public function testCountRejectsConditionOnMMField(): void
    {
        $GLOBALS['TCA']['tx_test_team'] = [
            'ctrl' => [],
            'columns' => [
                'groups' => ['config' => ['type' => 'group', 'allowed' => 'tx_test_group', 'MM' => 'tx_test_team_group_mm']],
            ],
        ];

        try {
            $queryBuilder = $this->createQueryBuilderStub();
            $queryBuilder->method('count')->willReturnSelf();
            $queryBuilder->method('from')->willReturnSelf();
            $queryBuilder->method('andWhere')->willReturnSelf();

            $connectionPool = $this->createStub(ConnectionPool::class);
            $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

            $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());

            $this->expectException(ToolCallException::class);
            $this->expectExceptionCode(1725900002);

            $service->count('tx_test_team', null, ['groups' => ['operator' => 'in', 'value' => '20,21']]);
        } finally {
            unset($GLOBALS['TCA']);
        }
    }

    /** The row that leaves findByUid is the resolver's, so an MM field arrives as a UID list rather than a count. */
    public function testFindByUidReturnsMMFieldsResolvedToUidLists(): void
    {
        $rawRow = ['uid' => 5, 'title' => 'Team', 'groups' => 2];
        $resolvedRow = ['uid' => 5, 'title' => 'Team', 'groups' => [20, 21]];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($rawRow);

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $resolver = $this->createMock(MmRelationResolver::class);
        $resolver->expects(self::once())
            ->method('resolve')
            ->with('tx_test_team', $rawRow, ['uid', 'title', 'groups'])
            ->willReturn($resolvedRow);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $resolver);

        self::assertSame($resolvedRow, $service->findByUid('tx_test_team', 5, ['uid', 'title', 'groups']));
    }

    /** An EXTCONF readFields override may omit uid; the resolver needs it, so the query must fetch it anyway. */
    public function testFindByUidSelectsUidWhenAnMMFieldIsSelectedWithoutIt(): void
    {
        $GLOBALS['TCA']['tx_test_team'] = [
            'ctrl' => [],
            'columns' => [
                'groups' => ['config' => ['type' => 'select', 'foreign_table' => 'tx_test_group', 'MM' => 'tx_test_team_group_mm']],
            ],
        ];

        try {
            $result = $this->createStub(Result::class);
            $result->method('fetchAssociative')->willReturn(false);

            $selected = null;
            $queryBuilder = $this->createQueryBuilderStub();
            $queryBuilder->method('select')->willReturnCallback(static function (string ...$fields) use (&$selected, $queryBuilder): QueryBuilder {
                $selected = $fields;

                return $queryBuilder;
            });
            $queryBuilder->method('from')->willReturnSelf();
            $queryBuilder->method('where')->willReturnSelf();
            $queryBuilder->method('executeQuery')->willReturn($result);

            $connectionPool = $this->createStub(ConnectionPool::class);
            $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

            $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
            $service->findByUid('tx_test_team', 5, ['title', 'groups']);

            self::assertSame(['title', 'groups', 'uid'], $selected);
        } finally {
            unset($GLOBALS['TCA']);
        }
    }

    public function testFindByPidPassesThePageAndSelectedFieldsToTheResolver(): void
    {
        $rows = [['uid' => 1, 'groups' => 1], ['uid' => 2, 'groups' => 0]];
        $resolved = [['uid' => 1, 'groups' => [20]], ['uid' => 2, 'groups' => []]];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(2);
        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn($rows);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('where')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('where')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnSelf();
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(static function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                return ++$callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $resolver = $this->createMock(MmRelationResolver::class);
        $resolver->expects(self::once())
            ->method('resolveMany')
            ->with('tx_test_team', $rows, ['uid', 'groups'])
            ->willReturn($resolved);

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $resolver);
        $result = $service->findByPid('tx_test_team', 1, 20, 0, ['uid', 'groups']);

        self::assertSame($resolved, $result['records']);
        self::assertSame(2, $result['total']);
    }

    public function testFindByPidOrdersByTheTableSortFieldThenUid(): void
    {
        // #38: pages_list/content_list must show the order of the page tree and the page module, not uid order.
        $GLOBALS['TCA']['pages'] = ['ctrl' => ['sortby' => 'sorting'], 'columns' => []];

        try {
            $ordering = $this->captureFindByPidOrdering();
        } finally {
            unset($GLOBALS['TCA']);
        }

        self::assertSame([['sorting', 'ASC'], ['uid', 'ASC']], $ordering);
    }

    public function testFindByPidOrdersByUidWhenTheTableIsNotManuallySorted(): void
    {
        $GLOBALS['TCA']['pages'] = ['ctrl' => [], 'columns' => []];

        try {
            $ordering = $this->captureFindByPidOrdering();
        } finally {
            unset($GLOBALS['TCA']);
        }

        self::assertSame([['uid', 'ASC']], $ordering);
    }

    public function testFindLastSortedUidReturnsTheLastDefaultLanguageRecordInSortOrder(): void
    {
        $GLOBALS['TCA']['tt_content'] = ['ctrl' => ['sortby' => 'sorting', 'languageField' => 'sys_language_uid'], 'columns' => []];

        $ordering = [];
        $languageConstraint = false;
        $result = $this->createStub(Result::class);
        $result->method('fetchOne')->willReturn('57');

        $queryBuilder = $this->createQueryBuilderStub();
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnCallback(
            static function (string $field, string $direction) use (&$ordering, $queryBuilder): QueryBuilder {
                $ordering[] = [$field, $direction];

                return $queryBuilder;
            },
        );
        $queryBuilder->method('addOrderBy')->willReturnCallback(
            static function (string $field, string $direction) use (&$ordering, $queryBuilder): QueryBuilder {
                $ordering[] = [$field, $direction];

                return $queryBuilder;
            },
        );
        $queryBuilder->method('andWhere')->willReturnCallback(
            static function () use (&$languageConstraint, $queryBuilder): QueryBuilder {
                $languageConstraint = true;

                return $queryBuilder;
            },
        );
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        try {
            $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
            $uid = $service->findLastSortedUid('tt_content', 10);
        } finally {
            unset($GLOBALS['TCA']);
        }

        self::assertSame(57, $uid);
        self::assertSame([['sorting', 'DESC'], ['uid', 'DESC']], $ordering);
        self::assertTrue($languageConstraint, 'translations must not count as a position of their own');
    }

    public function testFindByPidsOrdersByTheGivenPages(): void
    {
        $GLOBALS['TCA']['tt_content'] = ['ctrl' => ['sortby' => 'sorting'], 'columns' => []];

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([['uid' => 1, 'pid' => 9, 'mcp_pid_position' => 0]]);

        $orders = [];
        $queryBuilder = $this->createMock(QueryBuilder::class);
        foreach (['select', 'from', 'where'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        foreach (['orderBy', 'addOrderBy'] as $method) {
            $queryBuilder->method($method)->willReturnCallback(static function (string $field) use (&$orders, $queryBuilder): QueryBuilder {
                $orders[] = $field;

                return $queryBuilder;
            });
        }
        $queryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));
        $queryBuilder->method('expr')->willReturn($this->createStub(ExpressionBuilder::class));
        $queryBuilder->method('quoteIdentifier')->willReturnArgument(0);
        $queryBuilder->method('executeQuery')->willReturn($result);
        $queryBuilder->expects(self::once())->method('addSelectLiteral')
            ->with('CASE pid WHEN 9 THEN 0 WHEN 4 THEN 1 END AS mcp_pid_position')->willReturnSelf();
        $queryBuilder->expects(self::once())->method('setMaxResults')->with(50)->willReturnSelf();

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        try {
            $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());

            self::assertSame([9 => [['uid' => 1, 'pid' => 9]]], $service->findByPids('tt_content', [9, 4], 50, ['uid', 'pid']));
            self::assertSame([], $service->findByPids('tt_content', [], 50, ['uid', 'pid']));
        } finally {
            unset($GLOBALS['TCA']);
        }

        self::assertSame(['mcp_pid_position', 'sorting', 'uid'], $orders);
    }

    public function testFindExistingUidsAcceptsAMovedRecordByItsLiveUid(): void
    {
        $service = new RecordService(
            // Only the move pointer is on a readable page.
            $this->createOverlayConnectionPool([['uid' => 95, 't3ver_oid' => 88], ['uid' => 12, 't3ver_oid' => 0]]),
            $this->createWorkspaceContext([]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        self::assertSame([88, 12], $service->findExistingUids('tt_content', [88, 12, 40]));
        self::assertSame([95], $service->findExistingUids('tt_content', [95]));
    }

    public function testFindByUidFallsBackToTheMovePointerInAWorkspace(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);
        $result->method('fetchAllAssociative')->willReturn([['uid' => 95, 'title' => 'Moved', 't3ver_oid' => 88]]);

        $queryBuilder = $this->createQueryBuilderStub();
        foreach (['select', 'addSelect', 'from', 'where'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('executeQuery')->willReturn($result);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $service = new RecordService(
            $connectionPool,
            $this->createWorkspaceContext([]),
            $this->createAllowingPermissionService(),
            $this->createMmRelationResolver(),
        );

        self::assertSame('Moved', $service->findByUid('tt_content', 88, ['uid', 'title'])['title'] ?? null);
    }

    public function testFindLastSortedUidSkipsARecordMovedAwayInTheWorkspace(): void
    {
        $GLOBALS['TCA']['tt_content'] = ['ctrl' => ['sortby' => 'sorting'], 'columns' => []];

        try {
            $service = new RecordService(
                $this->createOverlayConnectionPool([['uid' => 57], ['uid' => 31]]),
                $this->createWorkspaceContext([57]),
                $this->createAllowingPermissionService(),
                $this->createMmRelationResolver(),
            );

            self::assertSame(31, $service->findLastSortedUid('tt_content', 10));
        } finally {
            unset($GLOBALS['TCA']);
        }
    }

    public function testFindLastSortedUidIsNullForATableWithoutSortField(): void
    {
        $GLOBALS['TCA']['sys_redirect'] = ['ctrl' => [], 'columns' => []];

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::never())->method('getQueryBuilderForTable');

        try {
            $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
            self::assertNull($service->findLastSortedUid('sys_redirect', 0));
        } finally {
            unset($GLOBALS['TCA']);
        }
    }

    /** @return list<array{string, string}> the orderBy/addOrderBy calls of findByPid's list query */
    private function captureFindByPidOrdering(): array
    {
        $ordering = [];

        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn(0);
        $listResult = $this->createStub(Result::class);
        $listResult->method('fetchAllAssociative')->willReturn([]);

        $countQueryBuilder = $this->createQueryBuilderStub();
        $countQueryBuilder->method('count')->willReturnSelf();
        $countQueryBuilder->method('from')->willReturnSelf();
        $countQueryBuilder->method('where')->willReturnSelf();
        $countQueryBuilder->method('executeQuery')->willReturn($countResult);

        $listQueryBuilder = $this->createQueryBuilderStub();
        $listQueryBuilder->method('select')->willReturnSelf();
        $listQueryBuilder->method('from')->willReturnSelf();
        $listQueryBuilder->method('where')->willReturnSelf();
        $listQueryBuilder->method('setMaxResults')->willReturnSelf();
        $listQueryBuilder->method('setFirstResult')->willReturnSelf();
        $listQueryBuilder->method('orderBy')->willReturnCallback(
            static function (string $field, string $direction) use (&$ordering, $listQueryBuilder): QueryBuilder {
                $ordering[] = [$field, $direction];

                return $listQueryBuilder;
            },
        );
        $listQueryBuilder->method('addOrderBy')->willReturnCallback(
            static function (string $field, string $direction) use (&$ordering, $listQueryBuilder): QueryBuilder {
                $ordering[] = [$field, $direction];

                return $listQueryBuilder;
            },
        );
        $listQueryBuilder->method('executeQuery')->willReturn($listResult);

        $callCount = 0;
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function () use (&$callCount, $listQueryBuilder, $countQueryBuilder): QueryBuilder {
                $callCount++;

                return $callCount === 1 ? $listQueryBuilder : $countQueryBuilder;
            });

        $service = new RecordService($connectionPool, new WorkspaceContextService(), $this->createAllowingPermissionService(), $this->createMmRelationResolver());
        $service->findByPid('pages', 0, 20, 0, ['uid', 'title']);

        return $ordering;
    }

    private function createAllowingPermissionService(): PermissionService
    {
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(true);
        // Admin path: no page-permission constraint is added, so the query expectations in these
        // tests reflect the unrestricted query. Non-admin behaviour is covered separately below.
        $permissionService->method('isAdmin')->willReturn(true);

        return $permissionService;
    }

    private function createDenyingPermissionService(): PermissionService
    {
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(false);

        return $permissionService;
    }

    private function createEditorPermissionService(): PermissionService
    {
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(true);
        $permissionService->method('isAdmin')->willReturn(false);
        $permissionService->method('getUserAspect')->willReturn(new UserAspect());
        $permissionService->method('getWebmounts')->willReturn([1, 2]);

        return $permissionService;
    }

    /** @return QueryBuilder&Stub */
    private function createQueryBuilderStub(): QueryBuilder
    {
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $expressionBuilder = $this->createStub(ExpressionBuilder::class);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'0'");

        return $queryBuilder;
    }
}

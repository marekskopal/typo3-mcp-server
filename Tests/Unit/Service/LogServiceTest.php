<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\Service\LogFilter;
use MarekSkopal\MsMcpServer\Service\LogService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;

#[CoversClass(LogService::class)]
final class LogServiceTest extends TestCase
{
    public function testSearchReturnsRowsAndTotalNewestFirst(): void
    {
        $rows = [['uid' => 2, 'tstamp' => 200], ['uid' => 1, 'tstamp' => 100]];

        $selectResult = $this->createStub(Result::class);
        $selectResult->method('fetchAllAssociative')->willReturn($rows);
        $countResult = $this->createStub(Result::class);
        $countResult->method('fetchOne')->willReturn('42');

        $selectQueryBuilder = $this->createQueryBuilder($selectResult);
        $selectQueryBuilder->expects(self::once())->method('orderBy')->with('tstamp', 'DESC')->willReturnSelf();
        $selectQueryBuilder->expects(self::once())->method('addOrderBy')->with('uid', 'DESC')->willReturnSelf();
        $selectQueryBuilder->expects(self::once())->method('setMaxResults')->with(500)->willReturnSelf();
        $selectQueryBuilder->expects(self::once())->method('setFirstResult')->with(0)->willReturnSelf();

        $countQueryBuilder = $this->createQueryBuilderStub($countResult);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturnOnConsecutiveCalls($selectQueryBuilder, $countQueryBuilder);

        $service = new LogService($connectionPool);
        $result = $service->search(new LogFilter(), 10000, -5);

        self::assertSame(['records' => $rows, 'total' => 42], $result);
    }

    public function testSearchAppliesTheSameConstraintsToRowsAndCount(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);
        $result->method('fetchOne')->willReturn(0);

        $filter = new LogFilter(
            userId: 3,
            type: 255,
            errorsOnly: true,
            level: 'error',
            channel: 'default',
            tableName: 'pages',
            recordUid: 7,
            since: 100,
            until: 200,
            search: 'login',
        );

        $selectQueryBuilder = $this->createQueryBuilder($result);
        $selectQueryBuilder->expects(self::exactly(10))->method('andWhere')->willReturnSelf();
        $countQueryBuilder = $this->createQueryBuilder($result);
        $countQueryBuilder->expects(self::exactly(10))->method('andWhere')->willReturnSelf();

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturnOnConsecutiveCalls($selectQueryBuilder, $countQueryBuilder);

        (new LogService($connectionPool))->search($filter, 20, 0);
    }

    public function testSearchAlsoMatchesTheJsonEncodedTermWithEscapedBackslashes(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);
        $result->method('fetchOne')->willReturn(0);

        $patterns = [];
        $selectQueryBuilder = $this->createQueryBuilderStub($result);
        $selectQueryBuilder->method('createNamedParameter')->willReturnCallback(
            static function (mixed $value) use (&$patterns): string {
                $patterns[] = $value;

                return ':param';
            },
        );

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturnOnConsecutiveCalls(
            $selectQueryBuilder,
            $this->createQueryBuilderStub($result),
        );

        (new LogService($connectionPool))->search(new LogFilter(search: 'Über/uns'), 20, 0);

        // Plain, then as json_encode() stores it (`\/`, `\u00dc`) with the backslash doubled for LIKE.
        self::assertSame(['%Über/uns%', '%\\\\u00dcber\\\\/uns%'], $patterns);
    }

    public function testEmptyFilterAddsNoConstraints(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);
        $result->method('fetchOne')->willReturn(0);

        $selectQueryBuilder = $this->createQueryBuilder($result);
        $selectQueryBuilder->expects(self::never())->method('andWhere');
        $countQueryBuilder = $this->createQueryBuilder($result);
        $countQueryBuilder->expects(self::never())->method('andWhere');

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturnOnConsecutiveCalls($selectQueryBuilder, $countQueryBuilder);

        (new LogService($connectionPool))->search(new LogFilter(), 20, 0);
    }

    public function testFindUsernamesSkipsQueryWithoutUsers(): void
    {
        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::never())->method('getQueryBuilderForTable');

        self::assertSame([], (new LogService($connectionPool))->findUsernames([0, 0]));
    }

    public function testFindUsernamesMapsUidToUsername(): void
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([
            ['uid' => 1, 'username' => 'admin'],
            ['uid' => '4', 'username' => 'editor'],
        ]);

        $queryBuilder = $this->createQueryBuilderStub($result);
        $queryBuilder->method('where')->willReturnSelf();

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::once())->method('getQueryBuilderForTable')->with('be_users')->willReturn($queryBuilder);

        self::assertSame([1 => 'admin', 4 => 'editor'], (new LogService($connectionPool))->findUsernames([1, 4, 1, 0]));
    }

    private function createQueryBuilder(Result $result): QueryBuilder&MockObject
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $this->configureQueryBuilder($queryBuilder, $result);

        return $queryBuilder;
    }

    private function createQueryBuilderStub(Result $result): QueryBuilder&Stub
    {
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $this->configureQueryBuilder($queryBuilder, $result);

        return $queryBuilder;
    }

    private function configureQueryBuilder(QueryBuilder&Stub $queryBuilder, Result $result): void
    {
        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('or')->willReturn($this->createStub(CompositeExpression::class));

        $queryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn(':param');
        $queryBuilder->method('escapeLikeWildcards')->willReturnArgument(0);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('count')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('addOrderBy')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('setFirstResult')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\Service\WorkspaceContextService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[CoversClass(WorkspaceContextService::class)]
final class WorkspaceContextServiceTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $tcaBackup = [];

    /** @var array<string, mixed> */
    private array $beUserBackup = [];

    protected function setUp(): void
    {
        $this->tcaBackup = $GLOBALS['TCA'] ?? [];
        $this->beUserBackup = isset($GLOBALS['BE_USER']) ? ['BE_USER' => $GLOBALS['BE_USER']] : [];
        unset($GLOBALS['BE_USER']);
        $GLOBALS['TCA'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['TCA'] = $this->tcaBackup;
        if ($this->beUserBackup !== []) {
            $GLOBALS['BE_USER'] = $this->beUserBackup['BE_USER'];
        } else {
            unset($GLOBALS['BE_USER']);
        }
    }

    public function testGetCurrentWorkspaceIdReturnsZeroWithoutBackendUser(): void
    {
        $service = new WorkspaceContextService();

        self::assertSame(0, $service->getCurrentWorkspaceId());
        self::assertTrue($service->isLive());
    }

    public function testGetCurrentWorkspaceIdReadsBackendUserWorkspace(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = 5;
        $GLOBALS['BE_USER'] = $beUser;

        $service = new WorkspaceContextService();

        self::assertSame(5, $service->getCurrentWorkspaceId());
        self::assertFalse($service->isLive());
    }

    /**
     * -99 is core's "no workspace access" sentinel, not a workspace. A non-admin without the
     * live-workspace permission bit is parked there, and treating it as a workspace put every
     * such editor on the overlay path.
     */
    public function testNoWorkspaceAccessSentinelCountsAsLive(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = -99;
        $GLOBALS['BE_USER'] = $beUser;

        $service = new WorkspaceContextService();

        self::assertSame(-99, $service->getCurrentWorkspaceId());
        self::assertTrue($service->isLive());
    }

    public function testIsTableWorkspaceAwareReadsTcaCtrl(): void
    {
        $GLOBALS['TCA'] = [
            'pages' => ['ctrl' => ['versioningWS' => true]],
            'sys_workspace' => ['ctrl' => []],
            'tx_other' => [],
        ];

        $service = new WorkspaceContextService();

        self::assertTrue($service->isTableWorkspaceAware('pages'));
        self::assertFalse($service->isTableWorkspaceAware('sys_workspace'));
        self::assertFalse($service->isTableWorkspaceAware('tx_other'));
        self::assertFalse($service->isTableWorkspaceAware('unknown_table'));
    }

    public function testApplyRestrictionAddsOnlyDeletedRestrictionForNonWorkspaceTable(): void
    {
        $GLOBALS['TCA'] = ['tx_other' => ['ctrl' => []]];

        $deletedStub = $this->createStub(DeletedRestriction::class);
        GeneralUtility::addInstance(DeletedRestriction::class, $deletedStub);

        $added = [];
        $restrictions = $this->createMock(QueryRestrictionContainerInterface::class);
        $restrictions->expects(self::once())
            ->method('add')
            ->willReturnCallback(function (object $restriction) use (&$added, $restrictions) {
                $added[] = $restriction;

                return $restrictions;
            });

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);

        $service = new WorkspaceContextService();
        $service->applyRestriction($queryBuilder, 'tx_other');

        self::assertCount(1, $added);
        self::assertSame($deletedStub, $added[0]);
    }

    public function testApplyRestrictionAddsDeletedAndWorkspaceForWorkspaceAwareTable(): void
    {
        $GLOBALS['TCA'] = ['pages' => ['ctrl' => ['versioningWS' => true]]];

        $deletedStub = $this->createStub(DeletedRestriction::class);
        $workspaceStub = $this->createStub(WorkspaceRestriction::class);
        GeneralUtility::addInstance(DeletedRestriction::class, $deletedStub);
        GeneralUtility::addInstance(WorkspaceRestriction::class, $workspaceStub);

        $added = [];
        $restrictions = $this->createMock(QueryRestrictionContainerInterface::class);
        $restrictions->expects(self::exactly(2))
            ->method('add')
            ->willReturnCallback(function (object $restriction) use (&$added, $restrictions) {
                $added[] = $restriction;

                return $restrictions;
            });

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);

        $service = new WorkspaceContextService();
        $service->applyRestriction($queryBuilder, 'pages');

        self::assertCount(2, $added);
        self::assertSame($deletedStub, $added[0]);
        self::assertSame($workspaceStub, $added[1]);
    }

    public function testOverlayReturnsRowUnchangedInLiveContext(): void
    {
        $GLOBALS['TCA'] = ['pages' => ['ctrl' => ['versioningWS' => true]]];

        $service = new WorkspaceContextService();
        $row = ['uid' => 42, 'title' => 'live'];

        self::assertSame($row, $service->overlay('pages', $row));
    }

    public function testOverlayReturnsRowUnchangedWhenTableNotWorkspaceAware(): void
    {
        $GLOBALS['TCA'] = ['tx_other' => ['ctrl' => []]];

        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = 5;
        $GLOBALS['BE_USER'] = $beUser;

        $service = new WorkspaceContextService();
        $row = ['uid' => 42, 'title' => 'live'];

        self::assertSame($row, $service->overlay('tx_other', $row));
    }

    public function testOverlayManyReturnsRowsUnchangedInLiveContext(): void
    {
        $GLOBALS['TCA'] = ['pages' => ['ctrl' => ['versioningWS' => true]]];

        $service = new WorkspaceContextService();
        $rows = [['uid' => 1], ['uid' => 2]];

        self::assertSame($rows, $service->overlayMany('pages', $rows));
    }

    public function testOverlayListReturnsRowsUnchangedInLiveContext(): void
    {
        $GLOBALS['TCA'] = ['pages' => ['ctrl' => ['versioningWS' => true]]];

        $rows = [['uid' => 1], ['uid' => 2]];

        self::assertSame($rows, (new WorkspaceContextService())->overlayList('pages', $rows));
    }

    public function testOverlayListReturnsAMovePointerUnderTheLiveUid(): void
    {
        $GLOBALS['TCA'] = ['pages' => ['ctrl' => ['versioningWS' => true]]];

        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = 5;
        $GLOBALS['BE_USER'] = $beUser;

        // Dropping the live row of the same record goes through core and is covered by the integration suite.
        $rows = (new WorkspaceContextService())->overlayList('pages', [['uid' => 95, 'title' => 'moved', 't3ver_oid' => 88]]);

        self::assertSame([['uid' => 88, '_ORIG_uid' => 95, 'title' => 'moved']], $rows);
    }

    public function testOverlayListAsksOnceForTheVersionsOfAllRows(): void
    {
        $GLOBALS['TCA'] = ['pages' => ['ctrl' => ['versioningWS' => true]]];

        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = 5;
        $GLOBALS['BE_USER'] = $beUser;

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn([]);

        $asked = [];
        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('in')->willReturnCallback(static function (string $field, array $uids) use (&$asked): string {
            $asked[$field] = $uids;

            return '';
        });

        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $restrictions->method('removeAll')->willReturnSelf();
        $queryBuilder = $this->createMock(QueryBuilder::class);
        foreach (['select', 'from', 'where'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->expects(self::once())->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);
        GeneralUtility::addInstance(ConnectionPool::class, $connectionPool);
        GeneralUtility::addInstance(DeletedRestriction::class, $this->createStub(DeletedRestriction::class));

        // None has a version, so no row needs a look at the database of its own.
        $rows = (new WorkspaceContextService())->overlayList('pages', [
            ['uid' => 1, 't3ver_oid' => 0],
            ['uid' => 95, 't3ver_oid' => 88],
            ['uid' => 2, 't3ver_oid' => 0],
        ]);

        self::assertSame([['uid' => 1], ['uid' => 88, '_ORIG_uid' => 95], ['uid' => 2]], $rows);
        self::assertSame(['t3ver_oid' => [1, 2], 'uid' => [1, 2]], $asked);
    }
}

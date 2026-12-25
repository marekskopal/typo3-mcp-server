<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Tool\Workspace;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\Logging\AuditLogger;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Tests\Unit\Support\JsonResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordDeletedResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordUpdatedResult;
use MarekSkopal\MsMcpServer\Tool\Workspace\WorkspaceToolRegistrar;
use Mcp\Exception\ToolCallException;
use Mcp\Server;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

#[CoversClass(WorkspaceToolRegistrar::class)]
final class WorkspaceToolRegistrarTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $tcaBackup = [];

    /** @var array<string, mixed> */
    private array $beUserBackup = [];

    protected function setUp(): void
    {
        $packageManager = $this->createStub(PackageManager::class);
        $packageManager->method('isPackageActive')
            ->willReturnCallback(static fn(string $key): bool => $key === 'workspaces');
        ExtensionManagementUtility::setPackageManager($packageManager);

        $this->tcaBackup = $GLOBALS['TCA'] ?? [];
        $this->beUserBackup = isset($GLOBALS['BE_USER']) ? ['BE_USER' => $GLOBALS['BE_USER']] : [];
        $GLOBALS['TCA'] = [];
        unset($GLOBALS['BE_USER']);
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

    public function testRegisterAddsToolsWhenExtensionLoaded(): void
    {
        $registrar = $this->createRegistrar();

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        $toolNames = array_column($tools, 'name');

        self::assertContains('workspace_list', $toolNames);
        self::assertContains('workspace_get', $toolNames);
        self::assertContains('workspace_switch', $toolNames);
        self::assertContains('workspace_changes_list', $toolNames);
        self::assertContains('workspace_publish', $toolNames);
        self::assertContains('workspace_discard', $toolNames);
        self::assertContains('workspace_stage_set', $toolNames);
        self::assertCount(7, $tools);
    }

    public function testRegisterSkipsWhenExtensionNotLoaded(): void
    {
        $packageManager = $this->createStub(PackageManager::class);
        $packageManager->method('isPackageActive')->willReturn(false);
        ExtensionManagementUtility::setPackageManager($packageManager);

        $registrar = $this->createRegistrar();

        $builder = Server::builder();
        $registrar->register($builder);

        self::assertSame([], $this->getRegisteredTools($builder));
    }

    public function testListToolIncludesLiveAndAccessibleWorkspaces(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->method('checkWorkspace')
            ->willReturnCallback(static fn(array $workspace): array|false => match ($workspace['uid']) {
                0 => ['uid' => 0, '_ACCESS' => 'online'],
                1 => ['uid' => 1, '_ACCESS' => 'admin'],
                2 => ['uid' => 2, '_ACCESS' => 'member'],
                default => false,
            });
        $GLOBALS['BE_USER'] = $beUser;

        $closure = $this->workspaceClosure('workspace_list', [
            ['uid' => 1, 'title' => 'Marketing'],
            ['uid' => 2, 'title' => 'Editorial'],
            ['uid' => 99, 'title' => 'No Access'],
        ]);
        /** @var list<array{uid: int, title: string, access: string}> $result */
        $result = JsonResult::of($closure());

        self::assertSame(0, $result[0]['uid']);
        self::assertSame('Live workspace', $result[0]['title']);
        self::assertSame(1, $result[1]['uid']);
        self::assertSame('admin', $result[1]['access']);
        self::assertSame(2, $result[2]['uid']);
        self::assertSame('member', $result[2]['access']);
        self::assertCount(3, $result, 'Workspaces 99 should be filtered out as inaccessible');
    }

    public function testListToolLeavesOutALiveWorkspaceTheUserMayNotWorkIn(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->method('checkWorkspace')
            ->willReturnCallback(static fn(array $workspace): array|false => $workspace['uid'] === 2 ? ['_ACCESS' => 'member'] : false);
        $GLOBALS['BE_USER'] = $beUser;

        self::assertSame(
            [['uid' => 2, 'title' => 'Editorial', 'access' => 'member']],
            JsonResult::of($this->workspaceClosure('workspace_list', [['uid' => 2, 'title' => 'Editorial']])()),
        );
    }

    public function testGetToolReturnsTheStagesAndKeepsThePeopleToAdmins(): void
    {
        $row = ['uid' => 5, 'title' => 'Editorial', 'adminusers' => 'be_users_1', 'members' => 'be_users_2', 'db_mountpoints' => '7',
            'file_mountpoints' => '', 'live_edit' => 0, 'custom_stages' => 0, 'publish_access' => 0];
        $results = [];
        foreach (['member', 'admin'] as $access) {
            $beUser = $this->createStub(BackendUserAuthentication::class);
            $beUser->method('isAdmin')->willReturn($access === 'admin');
            $beUser->method('checkWorkspace')->willReturn(['_ACCESS' => $access]);
            $GLOBALS['BE_USER'] = $beUser;
            $results[$access] = JsonResult::of($this->workspaceClosure('workspace_get', [$row], [['uid' => 3, 'title' => 'Review']])(5));
        }

        $stages = [['uid' => 0, 'title' => 'editing'], ['uid' => 3, 'title' => 'Review'], ['uid' => -10, 'title' => 'ready to publish']];
        self::assertSame([...$row, 'access' => 'admin', 'stages' => $stages], $results['admin']);
        self::assertSame(
            ['uid' => 5, 'title' => 'Editorial', 'live_edit' => 0, 'custom_stages' => 0, 'publish_access' => 0,
                'access' => 'member', 'stages' => $stages],
            $results['member'],
        );
    }

    public function testGetToolAnswersANonAdminAlikeForAMissingWorkspace(): void
    {
        $GLOBALS['BE_USER'] = $this->createStub(BackendUserAuthentication::class);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Workspace not accessible to current user');

        $this->workspaceClosure('workspace_get', [])(99);
    }

    public function testListToolThrowsWhenBackendUserMissing(): void
    {
        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            null,
            'workspace_list',
        );

        $this->expectException(ToolCallException::class);
        $closure();
    }

    public function testGetToolReturnsLiveWorkspace(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->method('checkWorkspace')->willReturn(['uid' => 0, '_ACCESS' => 'online']);
        $GLOBALS['BE_USER'] = $beUser;

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            null,
            'workspace_get',
        );
        /** @var array{uid: int, title: string, access: string} $result */
        $result = JsonResult::of($closure(0));

        self::assertSame(0, $result['uid']);
        self::assertSame('Live workspace', $result['title']);
    }

    public function testGetToolReturnsErrorWhenAccessDenied(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->method('checkWorkspace')->willReturn(false);
        $GLOBALS['BE_USER'] = $beUser;

        $closure = $this->workspaceClosure('workspace_get', [['uid' => 99, 'title' => 'No Access']]);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Workspace not accessible to current user');

        $closure(99);
    }

    public function testGetToolReturnsErrorWhenWorkspaceNotFound(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $beUser;

        $result = JsonResult::of($this->workspaceClosure('workspace_get', [])(5));

        self::assertFalse($result['found']);
        self::assertSame('sys_workspace', $result['table']);
        self::assertSame(5, $result['uid']);
        self::assertSame('Workspace not found', $result['message']);
    }

    public function testSwitchToolPersistsWorkspace(): void
    {
        $beUser = $this->createMock(BackendUserAuthentication::class);
        $beUser->method('checkWorkspace')->willReturn(['uid' => 5, '_ACCESS' => 'admin']);
        $beUser->expects(self::once())->method('setWorkspace')->with(5);
        $beUser->user = ['uid' => 1];
        $GLOBALS['BE_USER'] = $beUser;

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            null,
            'workspace_switch',
        );
        $result = $closure(5);

        self::assertInstanceOf(RecordUpdatedResult::class, $result);
        self::assertSame(1, $result->uid);
        self::assertSame(['workspace_id'], $result->updated);
    }

    public function testSwitchToolReturnsErrorWhenAccessDenied(): void
    {
        $beUser = $this->createMock(BackendUserAuthentication::class);
        $beUser->method('checkWorkspace')->willReturn(false);
        $beUser->expects(self::never())->method('setWorkspace');
        $GLOBALS['BE_USER'] = $beUser;

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            null,
            'workspace_switch',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Workspace 99 is not accessible to the current user');

        $closure(99);
    }

    public function testChangesListInLiveReturnsEmpty(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = 0;
        $GLOBALS['BE_USER'] = $beUser;

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $this->createStub(ConnectionPool::class),
            'workspace_changes_list',
        );
        /** @var array{workspaceId: int, tables: array<string, mixed>} $result */
        $result = JsonResult::of($closure());

        self::assertSame(0, $result['workspaceId']);
        self::assertSame([], $result['tables']);
    }

    public function testChangesListReturnsWorkspaceVersionsGroupedByTable(): void
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = 5;
        $GLOBALS['BE_USER'] = $beUser;

        $GLOBALS['TCA'] = [
            'pages' => ['ctrl' => ['versioningWS' => true]],
            'tt_content' => ['ctrl' => ['versioningWS' => true]],
            'tx_other' => ['ctrl' => []],
        ];

        $pagesResult = $this->createStub(Result::class);
        $pagesResult->method('fetchAllAssociative')->willReturn([
            ['uid' => 100, 'pid' => 1, 't3ver_oid' => 42, 't3ver_state' => 0, 't3ver_stage' => -10, 't3ver_wsid' => 5],
        ]);

        $contentResult = $this->createStub(Result::class);
        $contentResult->method('fetchAllAssociative')->willReturn([]);

        $pagesQb = $this->createWorkspaceQueryBuilder($pagesResult);
        $contentQb = $this->createWorkspaceQueryBuilder($contentResult);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(static fn(string $table): QueryBuilder => match ($table) {
                'pages' => $pagesQb,
                'tt_content' => $contentQb,
                default => throw new \RuntimeException('Unexpected table: ' . $table),
            });

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $connectionPool,
            'workspace_changes_list',
        );
        /** @var array{workspaceId: int, tables: array<string, list<array<string, mixed>>>} $result */
        $result = JsonResult::of($closure());

        self::assertSame(5, $result['workspaceId']);
        self::assertArrayHasKey('pages', $result['tables']);
        self::assertArrayNotHasKey('tt_content', $result['tables']);
        self::assertSame(100, $result['tables']['pages'][0]['uid']);
        self::assertSame(42, $result['tables']['pages'][0]['liveUid']);
        self::assertSame('default', $result['tables']['pages'][0]['state']);
        self::assertSame(-10, $result['tables']['pages'][0]['stage']);
    }

    /**
     * `table` is a free-form parameter and the lookup ran with every restriction removed, so a
     * "found" / "not found" difference told the caller which uids exist in a table they may not
     * read. The refusal has to be indistinguishable from a missing version, and must not query.
     */
    public function testPublishToolRefusesTableOutsideTheReadGrant(): void
    {
        $this->givenWorkspaceUser();

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::never())->method('getQueryBuilderForTable');

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::never())->method('processCommand');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $connectionPool,
            'workspace_publish',
            $this->permissionServiceAllowing(['tt_content']),
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not found in workspace 5');

        $closure('pages', 100);
    }

    public function testStageSetToolRefusesTableOutsideTheReadGrant(): void
    {
        $this->givenWorkspaceUser();

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::never())->method('updateRecord');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $this->createStub(ConnectionPool::class),
            'workspace_stage_set',
            $this->permissionServiceAllowing([]),
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not found in workspace 5');

        $closure('pages', 100, -10);
    }

    /** A table that carries no t3ver_* columns reached the query and failed as an opaque error. */
    public function testPublishToolRefusesTableThatIsNotWorkspaceAware(): void
    {
        $this->givenWorkspaceUser();
        $GLOBALS['TCA']['sys_log'] = ['ctrl' => []];

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->expects(self::never())->method('getQueryBuilderForTable');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $connectionPool,
            'workspace_publish',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not found in workspace 5');

        $closure('sys_log', 100);
    }

    /** The lookup is bound to the caller's own workspace, so one member cannot act on another's. */
    public function testPublishToolConstrainsTheLookupToTheCurrentWorkspace(): void
    {
        $this->givenWorkspaceUser(7);

        $conditions = [];
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);

        $queryBuilder = $this->createWorkspaceQueryBuilder($result, $conditions);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $connectionPool,
            'workspace_publish',
        );

        // The refusal is the point of the other tests; here only the WHERE it was built from matters.
        try {
            $closure('pages', 100);
        } catch (ToolCallException) {
        }

        self::assertContains('uid = 100', $conditions);
        self::assertContains('t3ver_wsid = 7', $conditions);
    }

    public function testChangesListOmitsTablesTheUserMayNotSelect(): void
    {
        $this->givenWorkspaceUser();

        $pagesResult = $this->createStub(Result::class);
        $pagesResult->method('fetchAllAssociative')->willReturn([
            ['uid' => 100, 'pid' => 1, 't3ver_oid' => 42, 't3ver_state' => 0, 't3ver_stage' => 0, 't3ver_wsid' => 5],
        ]);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')
            ->willReturnCallback(function (string $table) use ($pagesResult): QueryBuilder {
                // tt_content is workspace-aware but outside the grant, so it must never be queried.
                self::assertSame('pages', $table);

                return $this->createWorkspaceQueryBuilder($pagesResult);
            });

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $connectionPool,
            'workspace_changes_list',
            $this->permissionServiceAllowing(['pages']),
        );
        /** @var array{tables: array<string, list<array<string, mixed>>>} $result */
        $result = JsonResult::of($closure());

        self::assertSame(['pages'], array_keys($result['tables']));
    }

    public function testPublishToolBuildsSwapCommand(): void
    {
        $this->givenWorkspaceUser();

        $row = ['uid' => 100, 'pid' => 1, 't3ver_oid' => 42, 't3ver_state' => 0, 't3ver_stage' => 0, 't3ver_wsid' => 5];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);

        $queryBuilder = $this->createWorkspaceQueryBuilder($result);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::once())
            ->method('processCommand')
            ->with([
                'pages' => [
                    42 => [
                        'version' => ['action' => 'swap', 'swapWith' => 100],
                    ],
                ],
            ]);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $connectionPool,
            'workspace_publish',
        );
        $publishResult = $closure('pages', 100);

        self::assertInstanceOf(RecordUpdatedResult::class, $publishResult);
        self::assertSame(42, $publishResult->uid);
    }

    public function testPublishToolUsesWorkspaceUidForNewPlaceholders(): void
    {
        $this->givenWorkspaceUser();

        $row = ['uid' => 100, 'pid' => 1, 't3ver_oid' => 0, 't3ver_state' => 1, 't3ver_stage' => 0, 't3ver_wsid' => 5];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);

        $queryBuilder = $this->createWorkspaceQueryBuilder($result);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::once())
            ->method('processCommand')
            ->with([
                'pages' => [
                    100 => [
                        'version' => ['action' => 'swap', 'swapWith' => 100],
                    ],
                ],
            ]);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $connectionPool,
            'workspace_publish',
        );
        $closure('pages', 100);
    }

    public function testPublishToolReturnsErrorWhenVersionNotFound(): void
    {
        $this->givenWorkspaceUser();

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);

        $queryBuilder = $this->createWorkspaceQueryBuilder($result);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $connectionPool,
            'workspace_publish',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('not found in workspace 5');

        $closure('pages', 999);
    }

    public function testDiscardToolBuildsClearWsidCommand(): void
    {
        $this->givenWorkspaceUser();

        $row = ['uid' => 100, 'pid' => 1, 't3ver_oid' => 42, 't3ver_state' => 0, 't3ver_stage' => 0, 't3ver_wsid' => 5];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);

        $queryBuilder = $this->createWorkspaceQueryBuilder($result);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::once())
            ->method('processCommand')
            ->with([
                'pages' => [
                    100 => ['version' => ['action' => 'clearWSID']],
                ],
            ]);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $connectionPool,
            'workspace_discard',
        );
        $discardResult = $closure('pages', 100);

        self::assertInstanceOf(RecordDeletedResult::class, $discardResult);
        self::assertSame(100, $discardResult->uid);
    }

    public function testStageSetToolRunsSetStageCommand(): void
    {
        $this->givenWorkspaceUser();

        $row = ['uid' => 100, 'pid' => 1, 't3ver_oid' => 42, 't3ver_state' => 0, 't3ver_stage' => 0, 't3ver_wsid' => 5];

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);

        $queryBuilder = $this->createWorkspaceQueryBuilder($result);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::once())
            ->method('processCommand')
            ->with(['pages' => [100 => ['version' => ['action' => 'setStage', 'stageId' => -10, 'comment' => '']]]]);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $connectionPool,
            'workspace_stage_set',
        );
        $stageResult = $closure('pages', 100, -10);

        self::assertInstanceOf(RecordUpdatedResult::class, $stageResult);
        self::assertSame(100, $stageResult->uid);
    }

    public function testStageSetToolRefusesTheStageThatStandsForPublishing(): void
    {
        $this->givenWorkspaceUser();

        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::never())->method('processCommand');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $this->createStub(ConnectionPool::class),
            'workspace_stage_set',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Stage -20 cannot be set');

        $closure('pages', 100, -20);
    }

    /** The refusal tells a member the uids of the stages, which they cannot look up. */
    public function testStageSetToolLetsAMemberSendAVersionBackOrToTheNextStageOnly(): void
    {
        $targets = [];
        foreach ([0, 3, 4, -10] as $target) {
            $dataHandlerService = $this->createStub(DataHandlerService::class);
            $closure = $this->stageSetClosure('member', [3], $dataHandlerService);
            try {
                $closure('pages', 100, $target);
                $targets[$target] = 'sent';
            } catch (ToolCallException $e) {
                $targets[$target] = $e->getMessage();
            }
        }

        $stages = ' Stages of this workspace in order: 0 (editing), 3 (Review), 4 (Legal), -10 (ready to publish).';
        self::assertSame([
            0 => 'sent',
            3 => 'sent',
            4 => 'sent',
            -10 => 'You cannot send this version from stage 3 to stage -10.' . $stages,
        ], $targets);
    }

    public function testStageSetToolLetsAnOwnerSkipAStage(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->expects(self::once())->method('processCommand');

        ($this->stageSetClosure('owner', [0], $dataHandlerService))('pages', 100, -10);
    }

    public function testStageSetToolRelaysCoresRefusal(): void
    {
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $dataHandlerService->method('processCommand')->willThrowException(new ToolCallException('Not allowed.', 1712000021));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionCode(1712000021);
        $this->expectExceptionMessage('Not allowed. Stages of this workspace in order: 0 (editing), 3 (Review)');

        ($this->stageSetClosure('member', [3, 3], $dataHandlerService))('pages', 100, 0);
    }

    public function testStageSetToolSaysSoWhenOnlyDependentRecordsWereRefused(): void
    {
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $dataHandlerService->method('processCommand')->willThrowException(new ToolCallException('Not allowed.', 1712000021));

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('The version is now in stage 3, but');

        ($this->stageSetClosure('member', [0, 3], $dataHandlerService))('pages', 100, 3);
    }

    /** @param non-empty-list<int> $versionStages the stage of the version on each read */
    private function stageSetClosure(string $access, array $versionStages, DataHandlerService $dataHandlerService): \Closure
    {
        $this->givenWorkspaceUser()->method('checkWorkspace')->willReturn(['uid' => 5, '_ACCESS' => $access]);
        $row = ['uid' => 100, 'pid' => 1, 't3ver_oid' => 42, 't3ver_state' => 0, 't3ver_wsid' => 5];
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturnOnConsecutiveCalls(
            ...array_map(static fn (int $stage): array => [...$row, 't3ver_stage' => $stage], $versionStages),
        );
        $result->method('fetchAllAssociative')->willReturn([['uid' => 3, 'title' => 'Review'], ['uid' => 4, 'title' => 'Legal']]);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($this->createWorkspaceQueryBuilder($result));

        return $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $connectionPool,
            'workspace_stage_set',
        );
    }

    /**
     * @param list<array<string, mixed>> $workspaces
     * @param list<array<string, mixed>> $stages
     */
    private function workspaceClosure(string $tool, array $workspaces, array $stages = []): \Closure
    {
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturnCallback(
            function (string $table) use ($workspaces, $stages): QueryBuilder {
                $result = $this->createStub(Result::class);
                $result->method('fetchAllAssociative')->willReturn($table === 'sys_workspace' ? $workspaces : $stages);

                return $this->createWorkspaceQueryBuilder($result);
            },
        );
        // Refuses sys_workspace to a non-admin, so the tools must not go through it.
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::never())->method(self::logicalOr('search', 'findByUid'));

        return $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class), $connectionPool, $tool);
    }

    private function createRegistrar(
        ?RecordService $recordService = null,
        ?DataHandlerService $dataHandlerService = null,
        ?ConnectionPool $connectionPool = null,
        ?PermissionService $permissionService = null,
    ): WorkspaceToolRegistrar {
        return new WorkspaceToolRegistrar(
            $recordService ?? $this->createStub(RecordService::class),
            $dataHandlerService ?? $this->createStub(DataHandlerService::class),
            $connectionPool ?? $this->createStub(ConnectionPool::class),
            $permissionService ?? $this->permissionServiceAllowing(),
            new NullLogger(),
            $this->createStub(AuditLogger::class),
        );
    }

    /**
     * Read access is now required for the table a workspace tool names. Unless a case says
     * otherwise the caller may read everything, which is what an administrator gets.
     *
     * @param list<string>|null $allowedTables null allows every table
     */
    private function permissionServiceAllowing(?array $allowedTables = null): PermissionService
    {
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturnCallback(
            static fn (string $table): bool => $allowedTables === null || in_array($table, $allowedTables, true),
        );

        return $permissionService;
    }

    /**
     * A backend user standing in a workspace, with `pages` and `tt_content` versioned — the
     * precondition every version-level tool now has.
     */
    private function givenWorkspaceUser(int $workspace = 5): BackendUserAuthentication
    {
        $beUser = $this->createStub(BackendUserAuthentication::class);
        $beUser->workspace = $workspace;
        $GLOBALS['BE_USER'] = $beUser;

        $GLOBALS['TCA'] = [
            'pages' => ['ctrl' => ['versioningWS' => true]],
            'tt_content' => ['ctrl' => ['versioningWS' => true]],
        ];

        return $beUser;
    }

    private function getRegisteredClosure(
        RecordService $recordService,
        DataHandlerService $dataHandlerService,
        ?ConnectionPool $connectionPool,
        string $toolName,
        ?PermissionService $permissionService = null,
    ): \Closure {
        $registrar = $this->createRegistrar($recordService, $dataHandlerService, $connectionPool, $permissionService);

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        foreach ($tools as $tool) {
            if (($tool['name'] ?? null) === $toolName) {
                /** @var \Closure $handler */
                $handler = $tool['handler'];

                return $handler;
            }
        }

        self::fail('Tool "' . $toolName . '" was not registered');
    }

    /** @return list<array{handler: \Closure, name: string}> */
    private function getRegisteredTools(Server\Builder $builder): array
    {
        $reflection = new \ReflectionClass($builder);
        $property = $reflection->getProperty('tools');
        /** @var list<array{handler: \Closure, name: string}> $tools */
        $tools = $property->getValue($builder);

        return $tools;
    }

    /** @return QueryBuilder&\PHPUnit\Framework\MockObject\Stub */
    /**
     * @param list<string> $conditions filled with the rendered WHERE conditions, so a case can
     *                                 assert which columns the lookup was bound to
     */
    private function createWorkspaceQueryBuilder(Result $result, array &$conditions = []): QueryBuilder
    {
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('eq')->willReturnCallback(
            static fn (string $field, mixed $value): string => $field . ' = ' . (string) $value,
        );

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        // The bound value, echoed back so the rendered condition shows what was compared.
        $queryBuilder->method('createNamedParameter')->willReturnCallback(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : "'0'",
        );
        $queryBuilder->method('where')->willReturnCallback(
            static function (string ...$predicates) use ($queryBuilder, &$conditions): QueryBuilder {
                foreach ($predicates as $predicate) {
                    $conditions[] = $predicate;
                }

                return $queryBuilder;
            },
        );
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('addOrderBy')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setMaxResults')->willReturnSelf();
        $queryBuilder->method('orderBy')->willReturnSelf();
        $queryBuilder->method('executeQuery')->willReturn($result);

        return $queryBuilder;
    }
}

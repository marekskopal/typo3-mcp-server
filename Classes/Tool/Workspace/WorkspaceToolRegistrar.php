<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Workspace;

use Doctrine\DBAL\ParameterType;
use MarekSkopal\MsMcpServer\Logging\AuditLogger;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Tool\Helper\RegistrarToolRunner;
use MarekSkopal\MsMcpServer\Tool\Result\RecordDeletedResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordNotFoundResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordUpdatedResult;
use MarekSkopal\MsMcpServer\Tool\Result\WorkspaceChangesResult;
use MarekSkopal\MsMcpServer\Tool\Result\WorkspaceListResult;
use MarekSkopal\MsMcpServer\Tool\Result\WorkspaceResult;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

readonly class WorkspaceToolRegistrar
{
    private const string WORKSPACE_TABLE = 'sys_workspace';

    private const int STAGE_READY_TO_PUBLISH = -10;

    private const array WORKSPACE_FIELDS = [
        'uid',
        'title',
        'adminusers',
        'members',
        'db_mountpoints',
        'file_mountpoints',
        'live_edit',
        'custom_stages',
        'publish_access',
    ];

    /** Who else is in the workspace, and what it is limited to: for admins only, like the table itself. */
    private const array WORKSPACE_ADMIN_FIELDS = ['adminusers', 'members', 'db_mountpoints', 'file_mountpoints'];

    public function __construct(
        private RecordService $recordService,
        private DataHandlerService $dataHandlerService,
        private ConnectionPool $connectionPool,
        private PermissionService $permissionService,
        private LoggerInterface $logger,
        private AuditLogger $auditLogger,
    ) {
    }

    public function register(Builder $builder): void
    {
        if (!ExtensionManagementUtility::isLoaded('workspaces')) {
            return;
        }

        $this->registerListTool($builder);
        $this->registerGetTool($builder);
        $this->registerSwitchTool($builder);
        $this->registerChangesListTool($builder);
        $this->registerPublishTool($builder);
        $this->registerDiscardTool($builder);
        $this->registerStageSetTool($builder);
    }

    private function registerListTool(Builder $builder): void
    {
        $connectionPool = $this->connectionPool;
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function () use ($connectionPool, $logger, $auditLogger): WorkspaceListResult {
                return RegistrarToolRunner::run(
                    'workspace_list',
                    $auditLogger,
                    $logger,
                    static function () use ($connectionPool): WorkspaceListResult {
                        $workspaces = [
                            0 => ['uid' => 0, 'title' => 'Live workspace'],
                        ] + self::findWorkspaces($connectionPool, ['uid', 'title', 'adminusers', 'members']);

                        $accessible = [];
                        foreach ($workspaces as $uid => $workspace) {
                            $access = self::accessTo($workspace);
                            if ($access === null) {
                                continue;
                            }

                            $title = $workspace['title'] ?? '';
                            $accessible[] = [
                                'uid' => $uid,
                                'title' => is_string($title) ? $title : '',
                                'access' => $access,
                            ];
                        }

                        return new WorkspaceListResult($accessible);
                    },
                    tableName: self::WORKSPACE_TABLE,
                );
            },
            name: 'workspace_list',
            description: 'List workspaces accessible to the current backend user, including the live workspace (uid 0) if they may work in it.'
                . ' Returns uid, title, and access level (online, member, reviewer, owner, admin).',
            annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
        );
    }

    private function registerGetTool(Builder $builder): void
    {
        $connectionPool = $this->connectionPool;
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function (
                int $workspaceId,
            ) use (
                $connectionPool,
                $logger,
                $auditLogger
            ): WorkspaceResult|RecordNotFoundResult {
                return RegistrarToolRunner::run(
                    'workspace_get',
                    $auditLogger,
                    $logger,
                    static function () use ($connectionPool, $workspaceId): WorkspaceResult|RecordNotFoundResult {
                        $isAdmin = self::requireBackendUser()->isAdmin();
                        $workspace = $workspaceId === 0
                            ? ['uid' => 0, 'title' => 'Live workspace']
                            : (self::findWorkspaces($connectionPool, self::WORKSPACE_FIELDS, $workspaceId)[$workspaceId] ?? null);
                        if ($workspace === null && $isAdmin) {
                            return new RecordNotFoundResult(self::WORKSPACE_TABLE, $workspaceId, 'Workspace not found');
                        }

                        // One answer for a missing workspace and one the user does not belong to.
                        $access = $workspace === null ? null : self::accessTo($workspace);
                        if ($workspace === null || $access === null) {
                            throw new ToolCallException('Workspace not accessible to current user');
                        }

                        if ($workspaceId === 0) {
                            return new WorkspaceResult($workspace, $access);
                        }

                        $stages = self::findStages($connectionPool, $workspaceId);

                        return new WorkspaceResult(
                            $isAdmin ? $workspace : array_diff_key($workspace, array_flip(self::WORKSPACE_ADMIN_FIELDS)),
                            $access,
                            array_map(
                                static fn (int $uid, string $title): array => ['uid' => $uid, 'title' => $title],
                                array_keys($stages),
                                $stages,
                            ),
                        );
                    },
                    arguments: [$workspaceId],
                    tableName: self::WORKSPACE_TABLE,
                    recordUid: $workspaceId,
                );
            },
            name: 'workspace_get',
            description: 'Get workspace metadata by uid. Returns title, custom_stages flag, current user access level,'
                . ' and the stages in order, whose uids workspace_stage_set takes.'
                . ' Use uid 0 for the live workspace.',
            annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
        );
    }

    private function registerSwitchTool(Builder $builder): void
    {
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function (int $workspaceId) use ($logger, $auditLogger): RecordUpdatedResult {
                return RegistrarToolRunner::run(
                    'workspace_switch',
                    $auditLogger,
                    $logger,
                    static function () use ($workspaceId): RecordUpdatedResult {
                        $beUser = self::requireBackendUser();
                        // @phpstan-ignore method.internal
                        $access = $beUser->checkWorkspace($workspaceId);
                        if ($access === false) {
                            throw new ToolCallException('Workspace ' . $workspaceId . ' is not accessible to the current user');
                        }

                        // setWorkspace persists to be_users.workspace_id and falls back to default if invalid.
                        // @phpstan-ignore method.internal
                        $beUser->setWorkspace($workspaceId);

                        // @phpstan-ignore property.internal
                        $userArr = $beUser->user;
                        $userUid = 0;
                        if (is_array($userArr)) {
                            /** @var int|string $rawUid */
                            $rawUid = $userArr['uid'] ?? 0;
                            $userUid = (int) $rawUid;
                        }

                        return new RecordUpdatedResult($userUid, ['workspace_id']);
                    },
                    arguments: [$workspaceId],
                    tableName: self::WORKSPACE_TABLE,
                    recordUid: $workspaceId,
                );
            },
            name: 'workspace_switch',
            description: 'Switch the active workspace for the current backend user. Persists to be_users.workspace_id.'
                . ' Subsequent record reads/writes will use the new workspace context. Use 0 for the live workspace.',
            annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        );
    }

    private function registerChangesListTool(Builder $builder): void
    {
        $recordService = $this->recordService;
        $connectionPool = $this->connectionPool;
        $permissionService = $this->permissionService;
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function (
                string $table = '',
                int $limit = 100,
            ) use (
                $recordService,
                $connectionPool,
                $permissionService,
                $logger,
                $auditLogger
            ): WorkspaceChangesResult {
                return RegistrarToolRunner::run(
                    'workspace_changes_list',
                    $auditLogger,
                    $logger,
                    static function () use ($recordService, $connectionPool, $permissionService, $table, $limit): WorkspaceChangesResult {
                        $beUser = self::requireBackendUser();
                        $workspaceId = (int) $beUser->workspace;

                        if ($workspaceId === 0) {
                            return new WorkspaceChangesResult(0, []);
                        }

                        // Without the grant check this listed uid, pid and stage of every
                        // workspace-aware table, including those the caller cannot read.
                        $tables = array_values(array_filter(
                            self::workspaceAwareTables(),
                            static fn (string $tableName): bool => $permissionService->canSelectTable($tableName),
                        ));
                        if ($table !== '') {
                            $tables = in_array($table, $tables, true) ? [$table] : [];
                        }

                        $limit = min(max($limit, 1), 500);
                        $changes = [];

                        foreach ($tables as $tableName) {
                            $queryBuilder = $connectionPool->getQueryBuilderForTable($tableName);
                            $queryBuilder->getRestrictions()->removeAll();

                            $queryBuilder
                                ->select('uid', 'pid', 't3ver_oid', 't3ver_state', 't3ver_stage', 't3ver_wsid')
                                ->from($tableName)
                                ->where(
                                    $queryBuilder->expr()->eq(
                                        't3ver_wsid',
                                        $queryBuilder->createNamedParameter($workspaceId, ParameterType::INTEGER),
                                    ),
                                )
                                ->setMaxResults($limit)
                                ->orderBy('uid', 'DESC');
                            $recordService->applyVersionReadConstraint($queryBuilder, $tableName);

                            $rows = $queryBuilder->executeQuery()->fetchAllAssociative();

                            if ($rows === []) {
                                continue;
                            }

                            $changes[$tableName] = array_map(
                                static function (array $row): array {
                                    /** @var int|string $uid */
                                    $uid = $row['uid'] ?? 0;
                                    /** @var int|string $pid */
                                    $pid = $row['pid'] ?? 0;
                                    /** @var int|string $oid */
                                    $oid = $row['t3ver_oid'] ?? 0;
                                    /** @var int|string $state */
                                    $state = $row['t3ver_state'] ?? 0;
                                    /** @var int|string $stage */
                                    $stage = $row['t3ver_stage'] ?? 0;

                                    return [
                                        'uid' => (int) $uid,
                                        'pid' => (int) $pid,
                                        'liveUid' => (int) $oid,
                                        'state' => self::stateLabel((int) $state),
                                        'stage' => (int) $stage,
                                    ];
                                },
                                $rows,
                            );
                        }

                        return new WorkspaceChangesResult($workspaceId, $changes);
                    },
                    arguments: [$table, $limit],
                );
            },
            name: 'workspace_changes_list',
            description: 'List records modified in the current workspace on pages the user may read, grouped by table.'
                . ' Optional table filter restricts to a single workspace-aware table.'
                . ' Each record includes uid (workspace version), liveUid (t3ver_oid, 0 for new placeholders),'
                . ' state (default, new, deletePlaceholder, movePointer), and stage (-10/-20/0/custom).',
            annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
        );
    }

    private function registerPublishTool(Builder $builder): void
    {
        $recordService = $this->recordService;
        $dataHandlerService = $this->dataHandlerService;
        $connectionPool = $this->connectionPool;
        $permissionService = $this->permissionService;
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function (
                string $table,
                int $workspaceVersionUid,
            ) use (
                $recordService,
                $dataHandlerService,
                $connectionPool,
                $permissionService,
                $logger,
                $auditLogger
            ): RecordUpdatedResult {
                return RegistrarToolRunner::run('workspace_publish', $auditLogger, $logger, static function () use (
                    $recordService,
                    $dataHandlerService,
                    $connectionPool,
                    $permissionService,
                    $table,
                    $workspaceVersionUid,
                ): RecordUpdatedResult {
                    $workspaceId = (int) self::requireBackendUser()->workspace;
                    $row = self::loadVersionRow(
                        $recordService,
                        $connectionPool,
                        $permissionService,
                        $table,
                        $workspaceVersionUid,
                        $workspaceId,
                    );
                    if ($row === null) {
                        throw self::versionNotFound($table, $workspaceVersionUid, $workspaceId);
                    }

                    /** @var int|string $rawOid */
                    $rawOid = $row['t3ver_oid'] ?? 0;
                    $liveUid = (int) $rawOid;
                    $cmdKey = $liveUid > 0 ? $liveUid : $workspaceVersionUid;

                    $dataHandlerService->processCommand([
                        $table => [
                            $cmdKey => [
                                'version' => [
                                    'action' => 'swap',
                                    'swapWith' => $workspaceVersionUid,
                                ],
                            ],
                        ],
                    ]);

                    return new RecordUpdatedResult($cmdKey, ['published']);
                }, arguments: [$table, $workspaceVersionUid], tableName: $table, recordUid: $workspaceVersionUid);
            },
            name: 'workspace_publish',
            description: 'Publish a workspace version to live (swap). Pass table and workspaceVersionUid.'
                . ' For new placeholders (t3ver_oid=0) the workspace version becomes the live record.'
                . ' Requires cms-workspaces extension to handle the version=swap cmdmap action.',
            annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
        );
    }

    private function registerDiscardTool(Builder $builder): void
    {
        $recordService = $this->recordService;
        $dataHandlerService = $this->dataHandlerService;
        $connectionPool = $this->connectionPool;
        $permissionService = $this->permissionService;
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function (
                string $table,
                int $workspaceVersionUid,
            ) use (
                $recordService,
                $dataHandlerService,
                $connectionPool,
                $permissionService,
                $logger,
                $auditLogger
            ): RecordDeletedResult {
                return RegistrarToolRunner::run('workspace_discard', $auditLogger, $logger, static function () use (
                    $recordService,
                    $dataHandlerService,
                    $connectionPool,
                    $permissionService,
                    $table,
                    $workspaceVersionUid,
                ): RecordDeletedResult {
                    $workspaceId = (int) self::requireBackendUser()->workspace;
                    $row = self::loadVersionRow(
                        $recordService,
                        $connectionPool,
                        $permissionService,
                        $table,
                        $workspaceVersionUid,
                        $workspaceId,
                    );
                    if ($row === null) {
                        throw self::versionNotFound($table, $workspaceVersionUid, $workspaceId);
                    }

                    // 'clearWSID' is supported in TYPO3 v13.4 and v14 (the v14 'discard' alias maps to it).
                    $dataHandlerService->processCommand([
                        $table => [
                            $workspaceVersionUid => [
                                'version' => ['action' => 'clearWSID'],
                            ],
                        ],
                    ]);

                    return new RecordDeletedResult($workspaceVersionUid);
                }, arguments: [$table, $workspaceVersionUid], tableName: $table, recordUid: $workspaceVersionUid);
            },
            name: 'workspace_discard',
            description: 'Discard a workspace version, dropping unpublished changes. Pass table and workspaceVersionUid.'
                . ' The live record (if any) is unaffected.',
            annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
        );
    }

    private function registerStageSetTool(Builder $builder): void
    {
        $recordService = $this->recordService;
        $dataHandlerService = $this->dataHandlerService;
        $connectionPool = $this->connectionPool;
        $permissionService = $this->permissionService;
        $logger = $this->logger;
        $auditLogger = $this->auditLogger;

        $builder->addTool(
            handler: static function (
                string $table,
                int $workspaceVersionUid,
                int $stage,
            ) use (
                $recordService,
                $dataHandlerService,
                $connectionPool,
                $permissionService,
                $logger,
                $auditLogger
            ): RecordUpdatedResult {
                return RegistrarToolRunner::run('workspace_stage_set', $auditLogger, $logger, static function () use (
                    $recordService,
                    $dataHandlerService,
                    $connectionPool,
                    $permissionService,
                    $table,
                    $workspaceVersionUid,
                    $stage,
                ): RecordUpdatedResult {
                    // Core would store -20 for an admin although it only stands for the act of publishing.
                    if ($stage < 0 && $stage !== self::STAGE_READY_TO_PUBLISH) {
                        throw new ToolCallException(
                            'Stage ' . $stage . ' cannot be set: use 0 (editing), -10 (ready to publish) or a sys_workspace_stage uid',
                        );
                    }

                    $workspaceId = (int) self::requireBackendUser()->workspace;
                    $row = self::loadVersionRow(
                        $recordService,
                        $connectionPool,
                        $permissionService,
                        $table,
                        $workspaceVersionUid,
                        $workspaceId,
                    );
                    if ($row === null) {
                        throw self::versionNotFound($table, $workspaceVersionUid, $workspaceId);
                    }

                    $stages = self::findStages($connectionPool, $workspaceId);
                    $stageList = ' Stages of this workspace in order: ' . implode(', ', array_map(
                        static fn (int $uid, string $title): string => $uid . ' (' . $title . ')',
                        array_keys($stages),
                        $stages,
                    )) . '.';
                    $currentStage = self::stageOf($row);
                    if (!self::maySendTo($stage, $currentStage, array_keys($stages), $workspaceId)) {
                        throw new ToolCallException(
                            'You cannot send this version from stage ' . $currentStage . ' to stage ' . $stage . '.' . $stageList,
                        );
                    }

                    // Not a field update: DataHandler ignores t3ver_stage in a datamap and resets the stage to 0.
                    try {
                        $dataHandlerService->processCommand([
                            $table => [
                                $workspaceVersionUid => [
                                    'version' => [
                                        'action' => 'setStage',
                                        'stageId' => $stage,
                                        'comment' => '',
                                    ],
                                ],
                            ],
                        ]);
                    } catch (ToolCallException $e) {
                        // Core moves the inline and file children too, each checked on its own.
                        $row = self::loadVersionRow(
                            $recordService,
                            $connectionPool,
                            $permissionService,
                            $table,
                            $workspaceVersionUid,
                            $workspaceId,
                        );
                        $moved = $row !== null && $stage !== $currentStage && self::stageOf($row) === $stage;

                        throw new ToolCallException(
                            $moved
                                ? 'The version is now in stage ' . $stage . ', but TYPO3 refused to move some of its dependent records,'
                                    . ' which may already be there. ' . $e->getMessage()
                                : $e->getMessage() . $stageList,
                            $e->getCode(),
                            $e,
                        );
                    }

                    return new RecordUpdatedResult($workspaceVersionUid, ['t3ver_stage']);
                }, arguments: [$table, $workspaceVersionUid, $stage], tableName: $table, recordUid: $workspaceVersionUid);
            },
            name: 'workspace_stage_set',
            description: 'Move a workspace version to a different stage. Pass table, workspaceVersionUid, and stage.'
                . ' Built-in stages: 0 = editing, -10 = ready to publish.'
                . ' Custom stages between them are named by their sys_workspace_stage uid (>0).'
                . ' A workspace member can send a version from a stage they are responsible for to the next one or back,'
                . ' but not skip a stage; owners and admins can set any stage. A refusal lists the stages in order.',
            annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        );
    }

    /**
     * Reads sys_workspace directly, as core's WorkspaceService does: the table is marked adminOnly, so RecordService
     * refuses it to the members. The caller has to ask accessTo() about every row.
     *
     * @param list<string> $fields
     * @return array<int, array<string, mixed>> by uid
     */
    private static function findWorkspaces(ConnectionPool $connectionPool, array $fields, ?int $uid = null): array
    {
        $queryBuilder = $connectionPool->getQueryBuilderForTable(self::WORKSPACE_TABLE);
        $queryBuilder
            ->select(...$fields)
            ->from(self::WORKSPACE_TABLE)
            ->orderBy('uid');
        if ($uid !== null) {
            $queryBuilder->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)),
            );
        }

        $workspaces = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            /** @var int|string $rowUid */
            $rowUid = $row['uid'];
            $workspaces[(int) $rowUid] = $row;
        }

        return $workspaces;
    }

    /**
     * @param array<string, mixed> $workspace with adminusers and members, unless it is the live workspace
     * @return string|null null when the current user may not work in it
     */
    private static function accessTo(array $workspace): ?string
    {
        // @phpstan-ignore method.internal
        $access = self::requireBackendUser()->checkWorkspace($workspace);
        if ($access === false) {
            return null;
        }

        $label = $access['_ACCESS'] ?? '';

        return is_string($label) ? $label : '';
    }

    private static function requireBackendUser(): BackendUserAuthentication
    {
        if (!isset($GLOBALS['BE_USER']) || !$GLOBALS['BE_USER'] instanceof BackendUserAuthentication) {
            throw new \RuntimeException('No authenticated backend user available', 1712000050);
        }

        return $GLOBALS['BE_USER'];
    }

    /** @return list<string> */
    private static function workspaceAwareTables(): array
    {
        $tables = [];
        /** @var array<string, array{ctrl?: array<string, mixed>}> $tca */
        $tca = $GLOBALS['TCA'] ?? [];
        foreach ($tca as $name => $config) {
            if ((bool) ($config['ctrl']['versioningWS'] ?? false)) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    /**
     * The workspace version with $uid, or null when it does not exist, belongs to another
     * workspace, lives in a table or on a page the caller may not read, or in a table that is not workspace-aware.
     *
     * Every refusal returns the same null and the callers report one message, so these tools
     * cannot be used to probe which uids exist in a table outside the caller's `tables_select`
     * grant — the table name is a free-form parameter, and the query ran with all restrictions
     * removed and no permission check at all.
     *
     * @return array<string, mixed>|null
     */
    private static function loadVersionRow(
        RecordService $recordService,
        ConnectionPool $connectionPool,
        PermissionService $permissionService,
        string $table,
        int $uid,
        int $workspaceId,
    ): ?array {
        // A table without t3ver_* columns would otherwise reach the query and fail as an opaque
        // internal error; one outside the grant would answer "found" for a uid the caller may not
        // see. Neither says anything the caller is entitled to.
        if (!in_array($table, self::workspaceAwareTables(), true) || !$permissionService->canSelectTable($table)) {
            return null;
        }

        $queryBuilder = $connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();

        $queryBuilder
            ->select('uid', 'pid', 't3ver_oid', 't3ver_state', 't3ver_stage', 't3ver_wsid')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)),
                // A version belongs to exactly one workspace. Acting on one from a different
                // workspace than the caller's is not a flow the backend offers — the workspace
                // module always works inside the selected workspace — and permitting it here would
                // let a member of one workspace publish or discard another's work.
                $queryBuilder->expr()->eq(
                    't3ver_wsid',
                    $queryBuilder->createNamedParameter($workspaceId, ParameterType::INTEGER),
                ),
            );
        $recordService->applyVersionReadConstraint($queryBuilder, $table);

        $row = $queryBuilder->executeQuery()->fetchAssociative();

        return $row !== false ? $row : null;
    }

    /**
     * One message for every reason a version could not be loaded, so the tools stay silent about
     * which of them applied. It names `workspace_switch` because "not found" is most often the
     * caller standing in the wrong workspace, and an agent has to be able to correct itself.
     */
    private static function versionNotFound(string $table, int $uid, int $workspaceId): ToolCallException
    {
        return new ToolCallException(
            'Workspace version ' . $table . ':' . $uid . ' not found in workspace ' . $workspaceId
                . '. Check the uid against workspace_changes_list, and use workspace_switch if the version belongs'
                . ' to another workspace.',
        );
    }

    /**
     * Core's rule for a member: back, or to the next stage. Core applies it only since 13.4.42 / 14.3.14, and
     * the version range of ext_emconf.php lets an older v14 in. Whether the member may take the version out of
     * its current stage is checked by every core version.
     *
     * @param list<int> $stages
     */
    private static function maySendTo(int $stage, int $currentStage, array $stages, int $workspaceId): bool
    {
        // @phpstan-ignore method.internal
        $access = self::requireBackendUser()->checkWorkspace($workspaceId);
        if (is_array($access) && in_array($access['_ACCESS'] ?? null, ['admin', 'owner'], true)) {
            return true;
        }

        $position = array_search($currentStage, $stages, true);

        return $position !== false && in_array($stage, array_slice($stages, 0, $position + 2), true);
    }

    /** @param array<string, mixed> $row */
    private static function stageOf(array $row): int
    {
        $stage = $row['t3ver_stage'] ?? 0;

        return is_numeric($stage) ? (int) $stage : 0;
    }

    /**
     * Members cannot read sys_workspace_stage, so a refusal is the only thing that tells them the uid of a custom stage.
     *
     * @return array<int, string> title by uid, in the order of the workflow
     */
    private static function findStages(ConnectionPool $connectionPool, int $workspaceId): array
    {
        $queryBuilder = $connectionPool->getQueryBuilderForTable('sys_workspace_stage');
        $rows = $queryBuilder
            ->select('uid', 'title')
            ->from('sys_workspace_stage')
            ->where($queryBuilder->expr()->eq('parentid', $queryBuilder->createNamedParameter($workspaceId, ParameterType::INTEGER)))
            ->orderBy('sorting')
            ->addOrderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();

        $stages = [0 => 'editing'];
        foreach ($rows as $row) {
            /** @var array{uid: int|string, title: string|null} $row */
            $stages[(int) $row['uid']] = $row['title'] ?? '';
        }
        $stages[self::STAGE_READY_TO_PUBLISH] = 'ready to publish';

        return $stages;
    }

    private static function stateLabel(int $state): string
    {
        return match ($state) {
            0 => 'default',
            1 => 'new',
            2 => 'deletePlaceholder',
            4 => 'movePointer',
            default => 'unknown',
        };
    }
}

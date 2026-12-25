<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Mcp\Exception\ToolCallException;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\PagePermissionRestriction;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

readonly class RecordService
{
    /** Operators accepted in search conditions; anything else is rejected with a client-visible error. */
    public const array SUPPORTED_OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'null', 'notNull', 'like'];

    /**
     * Upper bound on rows read while paginating or counting over a workspace overlay. The overlay
     * runs in PHP, so the only way to know how many rows survive it is to look at them; this keeps
     * that bounded. Results that hit the cap are reported as inexact rather than silently truncated.
     */
    private const int OVERLAY_SCAN_LIMIT = 10000;

    private const string LIVE_UID_ALIAS = 'mcp_live_uid';

    private const string PID_POSITION_ALIAS = 'mcp_pid_position';

    public function __construct(
        private ConnectionPool $connectionPool,
        private WorkspaceContextService $workspaceContext,
        private PermissionService $permissionService,
        private MmRelationResolver $mmRelationResolver,
        private TcaSchemaService $tcaSchemaService = new TcaSchemaService(),
        private ?FlexFormFieldConverter $flexFormFieldConverter = null,
        private ?InlineRelationResolver $inlineRelationResolver = null,
    ) {
    }

    /**
     * @param list<string> $fields
     * @return array<string, mixed>|null
     */
    public function findByUid(string $table, int $uid, array $fields): ?array
    {
        $this->assertReadAccess($table);
        $fields = $this->withUidForMMFields($table, $fields);

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        $queryBuilder
            ->select(...$fields)
            ->from($table)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)));
        $this->applyPageReadConstraint($queryBuilder, $table);

        $row = $queryBuilder
            ->executeQuery()
            ->fetchAssociative();

        $overlaid = $row === false
            ? $this->findMovedByUid($table, $uid, $fields)
            : $this->workspaceContext->overlay($table, $row);
        if ($overlaid === null) {
            return null;
        }

        return $this->present($table, $this->mmRelationResolver->resolve($table, $overlaid, $fields));
    }

    /**
     * A record moved in the workspace from a page the user may not read to one they may. The lists
     * show it there under its live uid, whose own row is still on the old page.
     *
     * @param list<string> $fields
     * @return array<string, mixed>|null
     */
    private function findMovedByUid(string $table, int $uid, array $fields): ?array
    {
        if (!$this->overlayApplies($table)) {
            return null;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);
        $queryBuilder
            ->select(...$fields)
            ->addSelect('uid', 't3ver_oid')
            ->from($table)
            ->where($queryBuilder->expr()->eq('t3ver_oid', $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)));
        $this->applyPageReadConstraint($queryBuilder, $table, true);

        return $this->workspaceContext->overlayList($table, $queryBuilder->executeQuery()->fetchAllAssociative())[0] ?? null;
    }

    /** Whether pages_get would return the page. False for a missing page too, so callers can answer both alike. */
    public function isPageReadable(int $pageId): bool
    {
        return $this->permissionService->canSelectTable('pages') && $this->findByUid('pages', $pageId, ['uid', 'pid']) !== null;
    }

    /**
     * Confines a query for workspace versions to the pages the user may read.
     *
     * A page counts as readable through the version or through the live page behind it: a mount point's own
     * version is no descendant of the mount, and a page moved out of the mounts is still there in live.
     */
    public function applyVersionReadConstraint(QueryBuilder $queryBuilder, string $table): void
    {
        $this->applyPageReadConstraint($queryBuilder, $table, true);
    }

    /**
     * The record's inline child records as UID lists per field (#41). Separate from findByUid() so only
     * the single-record tools pay the extra query per inline field.
     *
     * @param array<string, mixed> $row a row as findByUid() returns it
     * @return array<string, list<int>>
     */
    public function findInlineChildren(string $table, array $row): array
    {
        $resolver = $this->inlineRelationResolver
            ?? new InlineRelationResolver($this->tcaSchemaService, $this->workspaceContext, $this->permissionService);

        return $resolver->childUids($table, $row);
    }

    /**
     * The uid of the record that comes last on a page in the table's TCA `sortby` order, for placing a
     * new record after it. Only default-language and all-language records count: a translation is not
     * a position of its own. Null when the table is not manually sorted or the page has no records.
     *
     * Not filtered by page permissions: the uid only becomes DataHandler's insert target, it is never
     * returned to the client, and DataHandler checks the user's right to create on that page itself.
     */
    public function findLastSortedUid(string $table, int $pid): ?int
    {
        $sortByField = $this->tcaSchemaService->getSortByField($table);
        if ($sortByField === null) {
            return null;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        $queryBuilder
            ->select('uid')
            ->from($table)
            ->where($queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)))
            ->orderBy($sortByField, 'DESC')
            ->addOrderBy('uid', 'DESC');

        $languageField = $this->tcaSchemaService->getTranslationConfig($table)['languageField'];
        if ($languageField !== null) {
            $queryBuilder->andWhere($queryBuilder->expr()->in(
                $languageField,
                $queryBuilder->createNamedParameter([0, -1], ArrayParameterType::INTEGER),
            ));
        }

        // A record that was moved away still has its live row here. DataHandler would follow it to its new page.
        $uid = $this->overlayApplies($table)
            ? $this->scanOverlaid($queryBuilder, $table, 1, 10)['records'][0]['uid'] ?? null
            : $queryBuilder->setMaxResults(1)->executeQuery()->fetchOne();

        return is_int($uid) || is_string($uid) ? (int) $uid : null;
    }

    /**
     * Return the subset of UIDs that actually exist in the given table, in the order they were given.
     *
     * @param list<int> $uids
     * @return list<int>
     */
    public function findExistingUids(string $table, array $uids): array
    {
        $this->assertReadAccess($table);

        if ($uids === []) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        $given = $queryBuilder->createNamedParameter($uids, ArrayParameterType::INTEGER);
        $overlayApplies = $this->overlayApplies($table);
        $queryBuilder
            ->select('uid')
            ->from($table)
            ->where($overlayApplies
                // A moved record can be on a page the user may read while its live row is not.
                ? $queryBuilder->expr()->or(
                    $queryBuilder->expr()->in('uid', $given),
                    $queryBuilder->expr()->in('t3ver_oid', $given),
                )
                : $queryBuilder->expr()->in('uid', $given));
        if ($overlayApplies) {
            $queryBuilder->addSelect('t3ver_oid');
        }

        // Records on pages the user may not show must not be probeable here either, otherwise
        // batch-tool "skipped" responses become a UID existence oracle for restricted pages.
        $this->applyPageReadConstraint($queryBuilder, $table, $overlayApplies);

        $rows = $queryBuilder
            ->executeQuery()
            ->fetchAllAssociative();

        // A record deleted in the workspace still has its live row; only the overlay drops it.
        /** @var list<array{uid: int|string, t3ver_oid?: int|string}> $existing */
        $existing = $this->workspaceContext->overlayMany($table, $rows);

        $existingUids = [];
        foreach ($existing as $row) {
            array_push($existingUids, (int) $row['uid'], (int) ($row['t3ver_oid'] ?? 0));
        }

        return array_values(array_unique(array_intersect($uids, $existingUids)));
    }

    /**
     * In a non-live workspace on a workspace-aware table the result carries `hasMore` instead of
     * `total`; see paginateOverlaid() for why an exact total is not available there.
     * Elsewhere `$includeTotal = false` asks for the same, which saves the COUNT.
     *
     * @param list<string> $fields
     * @return array{records: list<array<string, mixed>>, total?: int, hasMore?: bool, workspaceOverlay?: string}
     */
    public function findByPid(
        string $table,
        int $pid,
        int $limit,
        int $offset,
        array $fields,
        ?int $sysLanguageUid = null,
        ?string $languageField = null,
        bool $includeTotal = true,
    ): array {
        $this->assertReadAccess($table);
        $fields = $this->withUidForMMFields($table, $fields);

        $limit = min(max($limit, 1), 500);
        $offset = max($offset, 0);

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        $countQueryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $countQueryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($countQueryBuilder, $table);
        $countQueryBuilder
            ->count('uid')
            ->from($table)
            ->where($countQueryBuilder->expr()->eq('pid', $countQueryBuilder->createNamedParameter($pid, ParameterType::INTEGER)));

        $queryBuilder
            ->select(...$fields)
            ->from($table)
            ->where($queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)));

        $this->applyPageReadConstraint($queryBuilder, $table, $this->overlayApplies($table));
        $this->applyPageReadConstraint($countQueryBuilder, $table, $this->overlayApplies($table));

        if ($sysLanguageUid !== null && $languageField !== null) {
            $countQueryBuilder->andWhere(
                $countQueryBuilder->expr()->eq(
                    $languageField,
                    $countQueryBuilder->createNamedParameter($sysLanguageUid, ParameterType::INTEGER),
                ),
            );
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq($languageField, $queryBuilder->createNamedParameter($sysLanguageUid, ParameterType::INTEGER)),
            );
        }

        // The order the page tree, the menu and the page module show; uid only breaks ties.
        $sortByField = $this->tcaSchemaService->getSortByField($table);
        if ($sortByField !== null) {
            $queryBuilder->orderBy($sortByField, 'ASC');
            $queryBuilder->addOrderBy('uid', 'ASC');
        } else {
            $queryBuilder->orderBy('uid', 'ASC');
        }

        if ($this->overlayApplies($table)) {
            return $this->paginateOverlaid($queryBuilder, $table, $limit, $offset, $fields);
        }

        return $this->paginate($queryBuilder, $includeTotal ? $countQueryBuilder : null, $table, $limit, $offset, $fields);
    }

    /**
     * The records on several pages in one query: page by page in the order given, each sorted like
     * findByPid(). There is no total, and $limit applies to all pages together.
     *
     * @param list<int> $pids
     * @param list<string> $fields with `pid`
     * @return array<int, list<array<string, mixed>>> by the page they were found on. The `pid` of a record
     *     is not always that page: a version keeps its own when the live record is moved.
     */
    public function findByPids(string $table, array $pids, int $limit, array $fields): array
    {
        $this->assertReadAccess($table);
        $fields = $this->withUidForMMFields($table, $fields);

        if ($pids === []) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        $positions = '';
        foreach ($pids as $position => $pid) {
            $positions .= sprintf(' WHEN %d THEN %d', $pid, $position);
        }

        $queryBuilder
            ->select(...$fields)
            ->addSelectLiteral(sprintf(
                'CASE %s%s END AS %s',
                $queryBuilder->quoteIdentifier('pid'),
                $positions,
                $queryBuilder->quoteIdentifier(self::PID_POSITION_ALIAS),
            ))
            ->from($table)
            ->where($queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter($pids, ArrayParameterType::INTEGER)))
            ->orderBy(self::PID_POSITION_ALIAS, 'ASC');
        $this->applyPageReadConstraint($queryBuilder, $table, $this->overlayApplies($table));

        $sortByField = $this->tcaSchemaService->getSortByField($table);
        if ($sortByField !== null) {
            $queryBuilder->addOrderBy($sortByField, 'ASC');
        }

        $queryBuilder->addOrderBy('uid', 'ASC');

        if ($this->overlayApplies($table)) {
            $scan = $this->scanOverlaid($queryBuilder, $table, $limit);
            $records = array_slice($scan['records'], 0, $limit);
            $foundOn = $scan['pids'];
        } else {
            $records = $this->withoutAliases($queryBuilder->setMaxResults($limit)->executeQuery()->fetchAllAssociative());
            $foundOn = array_column($records, 'pid');
        }

        $recordsByPid = [];
        foreach ($this->presentMany($table, $this->mmRelationResolver->resolveMany($table, $records, $fields)) as $index => $record) {
            $pid = $foundOn[$index] ?? null;
            if (is_numeric($pid)) {
                $recordsByPid[(int) $pid][] = $record;
            }
        }

        return $recordsByPid;
    }

    /**
     * In a non-live workspace on a workspace-aware table the result carries `hasMore` instead of
     * `total`; see paginateOverlaid() for why an exact total is not available there.
     * Elsewhere `$includeTotal = false` asks for the same, which saves the COUNT.
     *
     * @param list<string> $fields
     * @param array<string, array{operator: string, value: string}> $searchConditions field => {operator, value}
     * @return array{records: list<array<string, mixed>>, total?: int, hasMore?: bool, workspaceOverlay?: string}
     */
    public function search(
        string $table,
        array $searchConditions,
        int $limit,
        int $offset,
        array $fields,
        ?int $pid = null,
        ?string $orderBy = null,
        string $orderDirection = 'ASC',
        bool $includeTotal = true,
    ): array
    {
        $this->assertReadAccess($table);
        $fields = $this->withUidForMMFields($table, $fields);

        $limit = min(max($limit, 1), 500);
        $offset = max($offset, 0);

        if (!in_array($orderDirection, ['ASC', 'DESC'], true)) {
            $orderDirection = 'ASC';
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);
        $countQueryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $countQueryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($countQueryBuilder, $table);

        $queryBuilder->select(...$fields)->from($table);
        $countQueryBuilder->count('uid')->from($table);

        $this->applyPageReadConstraint($queryBuilder, $table, $this->overlayApplies($table));
        $this->applyPageReadConstraint($countQueryBuilder, $table, $this->overlayApplies($table));

        if ($pid !== null) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)),
            );
            $countQueryBuilder->andWhere(
                $countQueryBuilder->expr()->eq('pid', $countQueryBuilder->createNamedParameter($pid, ParameterType::INTEGER)),
            );
        }

        $this->assertNoMMConditions($table, $searchConditions);
        foreach ($searchConditions as $field => $condition) {
            $this->applyCondition($queryBuilder, $table, $field, $condition);
            $this->applyCondition($countQueryBuilder, $table, $field, $condition);
        }

        $uidField = 'uid';
        if ($this->overlayApplies($table)) {
            // A move pointer has a uid of its own, but is returned and searched under the live one.
            $uidField = self::LIVE_UID_ALIAS;
            $queryBuilder->addSelectLiteral(sprintf(
                'CASE WHEN %1$s > 0 THEN %1$s ELSE %2$s END AS %3$s',
                $queryBuilder->quoteIdentifier('t3ver_oid'),
                $queryBuilder->quoteIdentifier('uid'),
                $queryBuilder->quoteIdentifier($uidField),
            ));
        }

        if ($orderBy !== null && $orderBy !== 'uid') {
            $queryBuilder->orderBy($orderBy, $orderDirection);
            // Rows with equal values have no order of their own, so paging could skip or repeat them.
            $queryBuilder->addOrderBy($uidField, $orderDirection);
        } else {
            $queryBuilder->orderBy($uidField, $orderDirection);
        }

        if ($this->overlayApplies($table)) {
            return $this->paginateOverlaid($queryBuilder, $table, $limit, $offset, $fields);
        }

        return $this->paginate($queryBuilder, $includeTotal ? $countQueryBuilder : null, $table, $limit, $offset, $fields);
    }

    /**
     * The MM resolver looks relations up by the row's uid, so a selection that names an MM field but
     * not `uid` (an EXTCONF `readFields` override can do that) must still fetch it — otherwise the
     * relation would come back empty and read as "no relations".
     *
     * @param list<string> $fields
     * @return list<string>
     */
    private function withUidForMMFields(string $table, array $fields): array
    {
        if (in_array('uid', $fields, true) || $this->mmRelationResolver->selectedMMFields($table, $fields) === []) {
            return $fields;
        }

        $fields[] = 'uid';

        return $fields;
    }

    /**
     * A many-to-many field's physical column holds only the relation count, so a condition on it
     * would silently match on that count instead of on the related records. Refuse it up front.
     *
     * @param array<string, array{operator: string, value: string}> $searchConditions
     */
    private function assertNoMMConditions(string $table, array $searchConditions): void
    {
        foreach (array_keys($searchConditions) as $field) {
            if (!$this->mmRelationResolver->isMMField($table, $field)) {
                continue;
            }

            throw new ToolCallException(
                sprintf(
                    'Field "%s" is a many-to-many relation and cannot be used as a search condition:'
                        . ' its column stores only the relation count. Read the field on the records instead.',
                    $field,
                ),
                1725900002,
            );
        }
    }

    /**
     * Enforce the backend user's `tables_select` grant before reading a table.
     * Without this, the QueryBuilder (which performs no permission checks of its own)
     * would let any authenticated user read every TCA table, e.g. be_users or fe_users.
     */
    private function assertReadAccess(string $table): void
    {
        if (!$this->permissionService->canSelectTable($table)) {
            throw new \RuntimeException(
                sprintf('Access denied: you do not have read permission for table "%s".', $table),
                1718100000,
            );
        }
    }

    /**
     * Restrict a read query to records the user is allowed to see by page permission.
     *
     * `tables_select` (checked in assertReadAccess) is table-wide and does not honour the per-page
     * perms_* ACLs the TYPO3 backend enforces, so without this an editor could read pages and
     * content across the whole installation. Admins keep unrestricted access (matching core).
     * For `pages` the perms clause is applied directly; other tables are constrained to rows whose
     * page (pid) the user may show.
     *
     * @param bool $versions also accept a version of a page the user may reach, such as that of a
     *     mount, which is not itself below one.
     */
    private function applyPageReadConstraint(QueryBuilder $queryBuilder, string $table, bool $versions = false): void
    {
        if ($this->permissionService->isAdmin()) {
            return;
        }

        $restriction = GeneralUtility::makeInstance(
            PagePermissionRestriction::class,
            $this->permissionService->getUserAspect(),
            Permission::PAGE_SHOW,
        );

        if ($table === 'pages') {
            // PagePermissionRestriction only constrains the `pages` table, so it applies directly.
            $queryBuilder->getRestrictions()->add($restriction);
            $queryBuilder->andWhere($versions
                ? $queryBuilder->expr()->or(
                    $this->buildWebmountCondition($queryBuilder, 'uid'),
                    $this->buildWebmountCondition($queryBuilder, 't3ver_oid'),
                )
                : $this->buildWebmountCondition($queryBuilder, 'uid'));

            return;
        }

        // Other tables are bound to a page via pid: restrict to rows whose page the user may show.
        $readablePages = sprintf(
            'SELECT %s FROM %s %s WHERE %s',
            $queryBuilder->quoteIdentifier('readable.uid'),
            $queryBuilder->quoteIdentifier('pages'),
            $queryBuilder->quoteIdentifier('readable'),
            $this->buildReadablePageCondition($queryBuilder, 'readable'),
        );

        // Root-level records (pid 0, e.g. rootLevel tables like sys_redirect) sit outside the page
        // tree, so no perms_* ACL applies to them; they remain readable under the table-level grant
        // checked in assertReadAccess. Without this, the pid IN (pages…) subquery would hide them.
        $queryBuilder->andWhere(
            $queryBuilder->expr()->or(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                $queryBuilder->expr()->and(
                    $queryBuilder->expr()->in('pid', $readablePages),
                    $this->buildWebmountCondition($queryBuilder, 'pid'),
                ),
            ),
        );
    }

    /**
     * Confines $field to the user's webmounts and every page below them the user may show. A page the
     * user may not show is pruned with its whole subtree, as in the backend page tree; the mounts
     * themselves always count (as in core's live search, DatabaseRecordProvider::getPageIdList()).
     *
     * The perms_* ACL alone is not enough: a page whose ACL grants SHOW is still invisible in the
     * backend outside the mounts. Only called for non-admins, admins skip the constraint entirely.
     *
     * The database walks the tree. PermissionService::getWebmountPageIds() returns the same pages, but
     * needs a query per level, and binding tens of thousands of uids made every read slow (TMS-30).
     */
    private function buildWebmountCondition(QueryBuilder $queryBuilder, string $field): string
    {
        $webmounts = $this->permissionService->getWebmounts() ?? [];

        if ($webmounts === []) {
            // A non-admin without webmounts can reach no page at all.
            return '1 = 0';
        }

        $expr = $queryBuilder->expr();
        $quote = $queryBuilder->quoteIdentifier(...);
        $readable = $this->buildReadablePageCondition($queryBuilder, 'subpage');

        // The root has no row of its own to start from, so a mount on it starts with the pages on it.
        $start = $expr->in('subpage.uid', $webmounts);
        if (in_array(0, $webmounts, true)) {
            $start = sprintf('(%s OR (%s AND %s))', $start, $expr->eq('subpage.pid', 0), $readable);
        }

        // UNION rather than UNION ALL: it drops pages seen before, so a loop in the tree ends too.
        return $expr->in($field, sprintf(
            'WITH RECURSIVE %1$s (%2$s) AS ('
                . 'SELECT %3$s FROM %4$s %5$s WHERE %6$s'
                . ' UNION SELECT %3$s FROM %4$s %5$s INNER JOIN %1$s ON %7$s = %8$s WHERE %9$s'
                . ') SELECT %2$s FROM %1$s',
            $quote('mounted'),
            $quote('uid'),
            $quote('subpage.uid'),
            $quote('pages'),
            $quote('subpage'),
            $start,
            $quote('subpage.pid'),
            $quote('mounted.uid'),
            $readable,
        ));
    }

    /**
     * The pages the user may show, as SQL for use in a subquery. Parameters bound to one query builder
     * do not reach the query its SQL is put into, so this must stay free of them. It does by design:
     * a restriction is only handed the ExpressionBuilder, which cannot bind any (TMS-40).
     */
    private function buildReadablePageCondition(QueryBuilder $queryBuilder, string $alias): string
    {
        // The container of a real query on the table: removeAll() keeps the restrictions a site enforces
        // through `additionalQueryRestrictions`.
        $restrictions = $this->connectionPool->getQueryBuilderForTable('pages')->getRestrictions();
        $restrictions->removeAll();
        $restrictions->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $restrictions->add(GeneralUtility::makeInstance(
            PagePermissionRestriction::class,
            $this->permissionService->getUserAspect(),
            Permission::PAGE_SHOW,
        ));

        return '(' . $restrictions->buildExpression([$alias => 'pages'], $queryBuilder->expr()) . ')';
    }

    /** @param array{operator: string, value: string} $condition */
    private function applyCondition(QueryBuilder $queryBuilder, string $table, string $field, array $condition): void
    {
        if ($field !== 'uid' || !$this->overlayApplies($table)) {
            $queryBuilder->andWhere($this->buildCondition($queryBuilder, $field, $condition));

            return;
        }

        // A moved record is found as its move pointer and returned under its live uid, so that is the one to compare.
        $expr = $queryBuilder->expr();
        $queryBuilder->andWhere($expr->or(
            $expr->and($expr->eq('t3ver_oid', 0), $this->buildCondition($queryBuilder, 'uid', $condition)),
            $expr->and($expr->gt('t3ver_oid', 0), $this->buildCondition($queryBuilder, 't3ver_oid', $condition)),
        ));
    }

    /** @param array{operator: string, value: string} $condition */
    private function buildCondition(QueryBuilder $queryBuilder, string $field, array $condition): string
    {
        $operator = $condition['operator'];
        $value = $condition['value'];
        $expr = $queryBuilder->expr();

        return match ($operator) {
            'eq' => $expr->eq($field, $queryBuilder->createNamedParameter($value)),
            'neq' => $expr->neq($field, $queryBuilder->createNamedParameter($value)),
            'gt' => $expr->gt($field, $queryBuilder->createNamedParameter($value)),
            'gte' => $expr->gte($field, $queryBuilder->createNamedParameter($value)),
            'lt' => $expr->lt($field, $queryBuilder->createNamedParameter($value)),
            'lte' => $expr->lte($field, $queryBuilder->createNamedParameter($value)),
            'in' => $expr->in(
                $field,
                $queryBuilder->createNamedParameter(
                    array_map('trim', explode(',', $value)),
                    ArrayParameterType::STRING,
                ),
            ),
            'null' => $expr->isNull($field),
            'notNull' => $expr->isNotNull($field),
            'like' => $expr->like(
                $field,
                $queryBuilder->createNamedParameter(LikePattern::contains($queryBuilder, $value)),
            ),
            // Reject unknown operators rather than silently falling back to a broad LIKE, which
            // could return far more rows than intended (and feed downstream batch operations).
            // ToolCallException is relayed verbatim to the MCP client (ErrorHandlingProxy passes it
            // through), so the caller learns which operator was wrong instead of "internal error".
            default => throw new ToolCallException(
                sprintf(
                    'Unsupported search operator "%s". Supported operators: %s.',
                    $operator,
                    implode(', ', self::SUPPORTED_OPERATORS),
                ),
                1718100001,
            ),
        };
    }

    /**
     * Count records matching optional conditions without fetching them.
     *
     * `exact` is false only in a non-live workspace on a very large result set, where the overlay
     * walk hits OVERLAY_SCAN_LIMIT and the returned count is a floor.
     *
     * @param array<string, array{operator: string, value: string}> $searchConditions
     * @return array{count: int, exact: bool}
     */
    public function count(string $table, ?int $pid = null, array $searchConditions = []): array
    {
        $this->assertReadAccess($table);

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        // A SQL COUNT cannot be workspace-overlaid, so in a non-live workspace it disagrees with
        // the row count search() returns for the same query. Count what survives the overlay.
        if ($this->overlayApplies($table)) {
            // What the overlay needs. scanOverlaid() adds the column that tells a moved record.
            $queryBuilder->select('uid', 'pid')->from($table);
        } else {
            $queryBuilder->count('uid')->from($table);
        }

        $this->applyPageReadConstraint($queryBuilder, $table, $this->overlayApplies($table));

        if ($pid !== null) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)),
            );
        }

        $this->assertNoMMConditions($table, $searchConditions);
        foreach ($searchConditions as $field => $condition) {
            $this->applyCondition($queryBuilder, $table, $field, $condition);
        }

        if ($this->overlayApplies($table)) {
            $scan = $this->scanOverlaid($queryBuilder->orderBy('uid', 'ASC'), $table, self::OVERLAY_SCAN_LIMIT);

            return ['count' => count($scan['records']), 'exact' => !$scan['capped']];
        }

        /** @var int|string $result */
        $result = $queryBuilder->executeQuery()->fetchOne();

        return ['count' => (int) $result, 'exact' => true];
    }

    /**
     * True when reads on $table go through a workspace overlay, i.e. rows can be dropped in PHP
     * after the query has already applied LIMIT/OFFSET.
     */

    /**
     * Drops the columns that were only selected to sort by them.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withoutAliases(array $rows): array
    {
        $aliases = [self::LIVE_UID_ALIAS => true, self::PID_POSITION_ALIAS => true];

        return array_map(static fn (array $row): array => array_diff_key($row, $aliases), $rows);
    }

    private function overlayApplies(string $table): bool
    {
        return !$this->workspaceContext->isLive() && $this->workspaceContext->isTableWorkspaceAware($table);
    }

    /**
     * The COUNT has to visit every match, unlike the page itself, so it runs only when the page does not
     * already tell the total (TMS-41). Without a count query the result carries `hasMore` instead.
     *
     * @param list<string> $fields
     * @return array{records: list<array<string, mixed>>, total?: int, hasMore?: bool}
     */
    private function paginate(
        QueryBuilder $queryBuilder,
        ?QueryBuilder $countQueryBuilder,
        string $table,
        int $limit,
        int $offset,
        array $fields,
    ): array {
        $records = $queryBuilder
            ->setMaxResults($countQueryBuilder === null ? $limit + 1 : $limit)
            ->setFirstResult($offset)
            ->executeQuery()
            ->fetchAllAssociative();
        $found = count($records);
        $records = array_slice($records, 0, $limit);
        $result = ['records' => $this->presentMany($table, $this->mmRelationResolver->resolveMany($table, $records, $fields))];

        if ($countQueryBuilder === null) {
            return [...$result, 'hasMore' => $found > $limit];
        }

        if ($found < $limit && ($found > 0 || $offset === 0)) {
            return [...$result, 'total' => $offset + $found];
        }

        /** @var int|string $total */
        $total = $countQueryBuilder->executeQuery()->fetchOne();

        return [...$result, 'total' => (int) $total];
    }

    /**
     * Paginate over the workspace-overlaid result set.
     *
     * The overlay drops rows hidden in the current workspace (a DELETE_PLACEHOLDER, for one), so
     * applying setMaxResults() *before* it returned short pages while later records still existed,
     * and a client walking `offset += limit` silently skipped records. The separate COUNT was never
     * overlaid either, so `total` over-reported and appeared to confirm nothing was missing.
     *
     * Fetch, overlay, then slice — and report `hasMore` rather than a total, because knowing the
     * exact total would mean overlaying every matching row.
     *
     * @param list<string> $fields the selected fields, so MM relations among them are resolved on the page
     * @return array{records: list<array<string, mixed>>, hasMore: bool, workspaceOverlay: string}
     */
    private function paginateOverlaid(QueryBuilder $queryBuilder, string $table, int $limit, int $offset, array $fields): array
    {
        // One past the page, so a full page can be told apart from the last one.
        $scan = $this->scanOverlaid($queryBuilder, $table, $offset + $limit + 1);

        return [
            'records' => $this->presentMany(
                $table,
                $this->mmRelationResolver->resolveMany($table, array_slice($scan['records'], $offset, $limit), $fields),
            ),
            'hasMore' => count($scan['records']) > $offset + $limit,
            'workspaceOverlay' => sprintf(
                'Records are overlaid for workspace %d. An exact total is not available here'
                    . ' — page with offset and hasMore.',
                $this->workspaceContext->getCurrentWorkspaceId(),
            ),
        ];
    }

    /**
     * Reads windows of rows and overlays them until $needed overlaid rows are available or the
     * source is exhausted, capped at OVERLAY_SCAN_LIMIT rows read.
     *
     * @return array{records: list<array<string, mixed>>, pids: list<mixed>, capped: bool} `pids` are the
     *     selected pids the records were found under, which the overlay may replace
     */
    private function scanOverlaid(QueryBuilder $queryBuilder, string $table, int $needed, int $minWindow = 100): array
    {
        $queryBuilder->addSelect('t3ver_oid');

        $overlaid = [];
        $pids = [];
        $read = 0;
        $window = min(max($needed, $minWindow), self::OVERLAY_SCAN_LIMIT);

        while (count($overlaid) < $needed && $read < self::OVERLAY_SCAN_LIMIT) {
            $rows = (clone $queryBuilder)
                ->setMaxResults(min($window, self::OVERLAY_SCAN_LIMIT - $read))
                ->setFirstResult($read)
                ->executeQuery()
                ->fetchAllAssociative();

            if ($rows === []) {
                return ['records' => $overlaid, 'pids' => $pids, 'capped' => false];
            }

            $read += count($rows);
            // Not a column: the overlay selects the keys of a row from the table.
            $rows = $this->withoutAliases($rows);
            foreach ($this->workspaceContext->overlayList($table, $rows) as $key => $row) {
                $overlaid[] = $row;
                $pids[] = $rows[$key]['pid'] ?? null;
            }

            // A short read means the source is exhausted, so what we have is everything.
            if (count($rows) < $window) {
                return ['records' => $overlaid, 'pids' => $pids, 'capped' => false];
            }
        }

        return ['records' => $overlaid, 'pids' => $pids, 'capped' => count($overlaid) < $needed];
    }

    /**
     * Find all file references for a record field.
     *
     * @return list<array<string, mixed>>
     */
    public function findFileReferences(string $table, int $uid, string $fieldName): array
    {
        // Gate on read access to the parent table, otherwise reference metadata (title, link, …)
        // of records the user may not read would leak through this path.
        $this->assertReadAccess($table);

        // The reference rows carry no page context of their own; gate on the visibility of the
        // parent record instead, which applies the page-permission read constraint via findByUid.
        if ($this->findByUid($table, $uid, ['uid']) === null) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, 'sys_file_reference');

        $fields = ['uid', 'uid_local', 'title', 'description', 'alternative', 'link', 'crop', 'autoplay', 'sorting_foreign'];
        if ($this->overlayApplies('sys_file_reference')) {
            $fields[] = 't3ver_oid';
        }

        $rows = $queryBuilder
            ->select(...$fields)
            ->from('sys_file_reference')
            ->where($queryBuilder->expr()->eq('uid_foreign', $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)))
            ->andWhere($queryBuilder->expr()->eq('tablenames', $queryBuilder->createNamedParameter($table)))
            ->andWhere($queryBuilder->expr()->eq('fieldname', $queryBuilder->createNamedParameter($fieldName)))
            ->orderBy('sorting_foreign', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_values($this->workspaceContext->overlayList('sys_file_reference', $rows));
    }

    /**
     * Find all translations of a record, as the current workspace shows them and under their live uids.
     *
     * @return list<array{uid: int, sys_language_uid: int}>
     */
    public function findTranslations(string $table, int $uid, string $languageField, string $transOrigPointerField): array
    {
        $this->assertReadAccess($table);

        $fields = ['uid', $languageField];
        $versionUid = null;
        $overlayApplies = $this->overlayApplies($table);
        if ($overlayApplies) {
            // Translations point to the live record, but one that was moved along with it points to its version.
            $uid = $this->workspaceContext->resolveLiveUid($table, $uid) ?? $uid;
            $versionUid = $this->workspaceContext->findVersionUid($table, $uid);
            $fields[] = 't3ver_oid';
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $this->workspaceContext->applyRestriction($queryBuilder, $table);

        // The language field is not aliased: the overlay selects the keys of a row as columns.
        $queryBuilder
            ->select(...$fields)
            ->from($table)
            ->where($queryBuilder->expr()->in(
                $transOrigPointerField,
                $queryBuilder->createNamedParameter(array_filter([$uid, $versionUid]), ArrayParameterType::INTEGER),
            ))
            ->orderBy($languageField, 'ASC');
        $this->applyPageReadConstraint($queryBuilder, $table);

        /** @var list<array<string, int|string>> $rows */
        $rows = $queryBuilder
            ->executeQuery()
            ->fetchAllAssociative();

        if ($overlayApplies) {
            /** @var list<array<string, int|string>> $rows */
            $rows = array_values($this->workspaceContext->overlayList($table, $rows));
        }

        return array_map(
            static fn (array $row): array => [
                'uid' => (int) $row['uid'],
                'sys_language_uid' => (int) $row[$languageField],
            ],
            $rows,
        );
    }

    /**
     * A row as it leaves the service: FlexForm XML becomes an object (#40).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(string $table, array $row): array
    {
        return $this->flexFormFieldConverter?->toWire($table, $row) ?? $row;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function presentMany(string $table, array $rows): array
    {
        return $this->flexFormFieldConverter === null
            ? $rows
            : array_map(fn (array $row): array => $this->present($table, $row), $rows);
    }
}

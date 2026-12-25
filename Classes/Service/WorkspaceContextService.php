<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;

readonly class WorkspaceContextService
{
    /** Uids per query: enough for a page of records, and below the limits on the length of a query. */
    private const int UID_CHUNK = 1000;

    public function getCurrentWorkspaceId(): int
    {
        if (!isset($GLOBALS['BE_USER']) || !$GLOBALS['BE_USER'] instanceof BackendUserAuthentication) {
            return 0;
        }

        return (int) $GLOBALS['BE_USER']->workspace;
    }

    /**
     * True when reads need no workspace overlay.
     *
     * `0` is the live workspace. A *negative* id is core's "no workspace access" sentinel: when a
     * user can reach neither live (no `workspace_perms` bit) nor any custom workspace,
     * `BackendUserAuthentication::setDefaultWorkspace()` parks them at `-99`. That names the
     * absence of a workspace, not one to overlay into — treating it as a workspace made a plain
     * editor take the overlay path and lose the record `total`. The `WorkspaceRestriction` added
     * in applyRestriction() still uses the raw id, so such a user keeps seeing live-shaped rows
     * only; this affects the overlay alone.
     */
    public function isLive(): bool
    {
        return $this->getCurrentWorkspaceId() <= 0;
    }

    public function isTableWorkspaceAware(string $table): bool
    {
        $tca = $GLOBALS['TCA'] ?? [];
        if (!is_array($tca)) {
            return false;
        }

        $tableConfig = $tca[$table] ?? null;
        if (!is_array($tableConfig)) {
            return false;
        }

        $ctrl = $tableConfig['ctrl'] ?? null;
        if (!is_array($ctrl)) {
            return false;
        }

        return (bool) ($ctrl['versioningWS'] ?? false);
    }

    /**
     * The state of the version the current workspace holds for a record given by its live uid, or
     * null when the workspace has not changed the record.
     */
    public function findVersionState(string $table, int $uid): ?VersionState
    {
        $version = BackendUtility::getWorkspaceVersionOfRecord($this->getCurrentWorkspaceId(), $table, $uid, 'uid,t3ver_state');
        $state = is_array($version) ? $version['t3ver_state'] ?? null : null;

        return is_numeric($state) ? VersionState::tryFrom((int) $state) : null;
    }

    /** The uid of the version the current workspace holds for a record given by its live uid, if any. */
    public function findVersionUid(string $table, int $uid): ?int
    {
        $version = BackendUtility::getWorkspaceVersionOfRecord($this->getCurrentWorkspaceId(), $table, $uid, 'uid');
        $versionUid = is_array($version) ? $version['uid'] ?? null : null;

        return is_numeric($versionUid) ? (int) $versionUid : null;
    }

    /**
     * Where the current workspace has a record given by its live uid. Two equal answers around a move
     * mean that DataHandler did not move the record.
     *
     * @return array{pid: int, sorting: int, movePointer: bool}|null
     */
    public function findPlacement(string $table, int $uid, string $sortByField): ?array
    {
        $fields = 'uid,pid,t3ver_state,' . $sortByField;
        $version = BackendUtility::getWorkspaceVersionOfRecord($this->getCurrentWorkspaceId(), $table, $uid, $fields);
        $row = is_array($version) ? $version : BackendUtility::getRecord($table, $uid, $fields, '', false);
        if ($row === null) {
            return null;
        }

        $integer = static fn (string $field): int => is_numeric($row[$field] ?? null) ? (int) $row[$field] : 0;

        return [
            'pid' => $integer('pid'),
            'sorting' => $integer($sortByField),
            'movePointer' => $integer('t3ver_state') === VersionState::MOVE_POINTER->value,
        ];
    }

    /** Whether $uid is a translated page. Core keeps one at its default-language page, whatever target a move names. */
    public function isPageTranslation(string $table, int $uid): bool
    {
        if ($table !== 'pages') {
            return false;
        }

        $parent = BackendUtility::getRecord($table, $uid, 'l10n_parent', '', false)['l10n_parent'] ?? 0;

        return is_numeric($parent) && (int) $parent > 0;
    }

    /**
     * The uid of the live record behind $uid: $uid itself for a record of its own, the original for a
     * record moved in the current workspace, and null for any other version. `_ORIG_uid` in a read
     * names the version of a moved record, so that one has to be accepted.
     */
    public function resolveLiveUid(string $table, int $uid): ?int
    {
        $row = BackendUtility::getRecord($table, $uid, 't3ver_oid,t3ver_wsid,t3ver_state', '', false) ?? [];
        $integer = static fn (string $field): int => is_numeric($row[$field] ?? null) ? (int) $row[$field] : 0;

        $liveUid = $integer('t3ver_oid');
        if ($liveUid === 0) {
            return $uid;
        }

        return $integer('t3ver_wsid') === $this->getCurrentWorkspaceId()
            && $integer('t3ver_state') === VersionState::MOVE_POINTER->value
                ? $liveUid
                : null;
    }

    /**
     * Apply the default restrictions for MCP queries to the QueryBuilder:
     * - DeletedRestriction (no-op for tables without soft-delete capability)
     * - WorkspaceRestriction (only when the table is workspace-aware)
     *
     * Caller is expected to have already called removeAll() (the standard pattern in this codebase).
     */
    public function applyRestriction(QueryBuilder $queryBuilder, string $table): void
    {
        $queryBuilder->getRestrictions()->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        if (!$this->isTableWorkspaceAware($table)) {
            return;
        }

        $queryBuilder->getRestrictions()->add(
            GeneralUtility::makeInstance(WorkspaceRestriction::class, $this->getCurrentWorkspaceId()),
        );
    }

    /**
     * Return the workspace-overlaid row, or null if the row is hidden in the current workspace
     * (e.g., DELETE_PLACEHOLDER). In live or non-workspace-aware tables, the row is returned unchanged.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    public function overlay(string $table, array $row): ?array
    {
        return $this->overlayRow($table, $row, false);
    }

    /**
     * overlayMany() for a query that selects by position or content rather than by uid. Such a query
     * finds a moved record twice: the live row at the old place and the move pointer at the new one.
     * Only the latter is kept, in the shape of any other overlaid row: `uid` is the live uid and
     * `_ORIG_uid` that of the version.
     *
     * @param list<array<string, mixed>> $rows with `t3ver_oid`, which is removed from the result
     * @return array<int, array<string, mixed>> under the keys of $rows
     */
    public function overlayList(string $table, array $rows): array
    {
        if ($this->isLive() || !$this->isTableWorkspaceAware($table)) {
            return $rows;
        }

        $changed = $this->findChangedUids($table, $rows);
        $overlaid = [];
        foreach ($rows as $key => $row) {
            $liveUid = $this->uidOf($row, 't3ver_oid');
            // WorkspaceRestriction lets no other version through than a move pointer.
            $result = match (true) {
                $liveUid > 0 => ['uid' => $liveUid, '_ORIG_uid' => $row['uid'] ?? null] + $row,
                isset($changed[$this->uidOf($row)]) => $this->overlayRow($table, $row, true),
                default => $row,
            };
            if ($result === null) {
                continue;
            }

            unset($result['t3ver_oid']);
            $overlaid[$key] = $result;
        }

        return $overlaid;
    }

    /**
     * The uids among $rows that the current workspace holds a version for, or that were created in it.
     * workspaceOL() looks for the version with a query per row and leaves all other rows as they are.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, true>
     */
    private function findChangedUids(string $table, array $rows): array
    {
        // A move pointer is a version itself.
        $records = array_filter($rows, fn (array $row): bool => $this->uidOf($row, 't3ver_oid') === 0);

        $changed = [];
        foreach (array_chunk(array_map($this->uidOf(...), $records), self::UID_CHUNK) as $uids) {
            $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($table);
            $queryBuilder->getRestrictions()->removeAll()->add(GeneralUtility::makeInstance(DeletedRestriction::class));
            $expr = $queryBuilder->expr();
            $versions = $queryBuilder
                ->select('uid', 't3ver_oid')
                ->from($table)
                ->where(
                    $expr->eq('t3ver_wsid', $this->getCurrentWorkspaceId()),
                    $expr->or($expr->in('t3ver_oid', $uids), $expr->in('uid', $uids)),
                )
                ->executeQuery()
                ->fetchAllAssociative();

            foreach ($versions as $version) {
                $changed[$this->uidOf($version, 't3ver_oid') ?: $this->uidOf($version)] = true;
            }
        }

        return $changed;
    }

    /** @param array<string, mixed> $row */
    private function uidOf(array $row, string $field = 'uid'): int
    {
        return is_numeric($row[$field] ?? null) ? (int) $row[$field] : 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function overlayRow(string $table, array $row, bool $dropMoved): ?array
    {
        if ($this->isLive() || !$this->isTableWorkspaceAware($table)) {
            return $row;
        }

        BackendUtility::workspaceOL($table, $row, $this->getCurrentWorkspaceId(), $dropMoved);

        if (!is_array($row)) {
            return null;
        }

        // workspaceOL() swaps in the workspace version and leaves dropping a deleted record to its
        // caller. It always adds t3ver_state to the version it swaps in, whatever was selected.
        $state = $row['t3ver_state'] ?? null;
        if (is_numeric($state) && (int) $state === VersionState::DELETE_PLACEHOLDER->value) {
            return null;
        }

        /** @var array<string, mixed> $overlaid */
        $overlaid = $row;

        return $overlaid;
    }

    /**
     * Apply BackendUtility::workspaceOL() to a list of rows, dropping rows marked as hidden.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function overlayMany(string $table, array $rows): array
    {
        if ($this->isLive() || !$this->isTableWorkspaceAware($table)) {
            return $rows;
        }

        $overlaid = [];
        foreach ($rows as $row) {
            $result = $this->overlay($table, $row);
            if ($result !== null) {
                $overlaid[] = $result;
            }
        }

        return $overlaid;
    }
}

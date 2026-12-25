<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\RelationHandler;
use const SORT_REGULAR;

/**
 * Core's {@see RelationHandler} reads the MM relations of one record at a time. This one reads those of
 * all records of a list with one query, and leaves the decision which related records count to core:
 * the purging of versions and deleted records is the inherited one, run once for the whole list.
 *
 * Where the answer for a record could differ from core's, it is not guessed: the record is reported as
 * undecided and the caller asks core for it.
 */
class ListRelationHandler extends RelationHandler
{
    /** @var array<int, list<array{id: int, table: string}>|null> */
    private array $relations = [];

    /**
     * The relations of each record, in MM sorting order, or null for a record core has to read itself.
     *
     * @param list<int> $uids
     * @param array<mixed> $config
     * @return array<int, list<array{id: int, table: string}>|null>
     */
    public function readMany(string $allowedTables, string $mmTable, array $uids, string $table, array $config): array
    {
        $this->relations = array_fill_keys($uids, []);
        if ($uids === []) {
            return [];
        }

        // Calls readMM() below and purges what it found. The uid only has to be one, all are read.
        $this->start('', $allowedTables, $mmTable, $uids[0], $table, $config);
        if ($this->getWorkspaceId() !== 0) {
            $this->leaveVersionedRelationsToCore();
        }

        // As the backend's TcaGroup/TcaSelectItems: no relations to records deleted in the current workspace.
        $this->processDeletePlaceholder();
        $kept = $this->idLookup();

        return array_map(fn(?array $items): ?array => $items === null ? null : $this->keep($items, $kept), $this->relations);
    }

    /**
     * In a workspace core drops a live record only when its version is related to the *same* record, which
     * the ids of the whole list do not tell. And of a record related twice it drops only one, if that
     * record is deleted in the workspace.
     */
    private function leaveVersionedRelationsToCore(): void
    {
        $kept = $this->idLookup();
        foreach ($this->relations as $uid => $items) {
            if ($items !== null && ($this->keep($items, $kept) !== $items || array_unique($items, SORT_REGULAR) !== $items)) {
                $this->relations[$uid] = null;
            }
        }
    }

    /** @inheritDoc */
    protected function readMM($tableName, $uid, $mmOppositeTable): void
    {
        $uids = array_keys($this->relations);
        // Raw SQL that may name the record, and a reverse relation filtered by table name.
        if ($this->MM_table_where !== '' || $this->MM_isMultiTableRelationship !== '') {
            $this->relations = array_fill_keys($uids, null);

            return;
        }

        $idsByTable = [];
        foreach ($this->fetchRelationRows($tableName, $uids) as [$ownUid, $id, $namedTable]) {
            if (!isset($this->relations[$ownUid])) {
                continue;
            }

            $relatedTable = $this->MM_is_foreign ? $mmOppositeTable : ($namedTable === '' ? $this->firstTable : $namedTable);
            if (!isset($this->tableArray[$relatedTable])) {
                // TYPO3 v13 drops such a relation, v14 counts it to the first table.
                $this->relations[$ownUid] = null;
                continue;
            }

            $this->relations[$ownUid][] = ['id' => $id, 'table' => $relatedTable];
            $idsByTable[$relatedTable][$id] = $id;
        }

        foreach ($idsByTable as $relatedTable => $ids) {
            $this->tableArray[$relatedTable] = array_values($ids);
        }
    }

    /**
     * @param list<int> $uids
     * @return list<array{int, int, string}> record uid, related uid, related table (empty when the MM table does not name it)
     */
    private function fetchRelationRows(string $mmTable, array $uids): array
    {
        [$ownField, $relatedField, $sortingField] = $this->MM_is_foreign
            ? ['uid_foreign', 'uid_local', 'sorting_foreign']
            : ['uid_local', 'uid_foreign', 'sorting'];

        $queryBuilder = $this->getConnectionForTableName($mmTable)->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        // All columns, as in core: not every MM table has `tablenames`.
        $queryBuilder->select('*')->from($mmTable)->where(
            $queryBuilder->expr()->in($ownField, $queryBuilder->createNamedParameter($uids, ArrayParameterType::INTEGER)),
        );
        foreach ($this->MM_match_fields as $field => $value) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq((string) $field, $queryBuilder->createNamedParameter($value)));
        }
        $result = $queryBuilder->orderBy($sortingField)->addOrderBy($relatedField)->executeQuery();

        $rows = [];
        while (($row = $result->fetchAssociative()) !== false) {
            $uid = $row[$ownField] ?? null;
            $id = $row[$relatedField] ?? null;
            $tableName = $row['tablenames'] ?? '';
            if (!is_numeric($uid) || !is_numeric($id) || (int) $id === 0) {
                continue;
            }

            $rows[] = [(int) $uid, (int) $id, is_string($tableName) ? $tableName : ''];
        }

        return $rows;
    }

    /**
     * @param list<array{id: int, table: string}> $items
     * @param array<string, array<int, true>> $kept
     * @return list<array{id: int, table: string}>
     */
    private function keep(array $items, array $kept): array
    {
        return array_values(array_filter($items, static fn(array $item): bool => isset($kept[$item['table']][$item['id']])));
    }

    /** @return array<string, array<int, true>> */
    private function idLookup(): array
    {
        $lookup = [];
        foreach ($this->tableArray as $tableName => $ids) {
            foreach (is_array($ids) ? $ids : [] as $id) {
                if (is_numeric($id)) {
                    $lookup[(string) $tableName][(int) $id] = true;
                }
            }
        }

        return $lookup;
    }
}

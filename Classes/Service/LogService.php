<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use const JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * Read access to TYPO3's backend log (`sys_log`), the table core's Log module shows. The table has
 * no TCA, so it cannot go through {@see RecordService}; this queries it directly. Callers are
 * responsible for the admin check — the log holds every user's actions and IP addresses.
 *
 * Two writers share the table: `BackendUserAuthentication::writelog()` (and the MCP audit trail)
 * fill `details`/`log_data` with a type, while core's PSR-3 `DatabaseWriter` fills
 * `message`/`data`/`component` and leaves the type at 0. Both shapes are selected and searched.
 */
readonly class LogService
{
    public const int MAX_LIMIT = 500;

    /** PSR-3 levels `errorsOnly` matches besides a non-zero `error` (writelog() leaves `level` at info). */
    private const array ERROR_LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning'];

    private const string TABLE = 'sys_log';

    private const array FIELDS = [
        'uid',
        'tstamp',
        'userid',
        'type',
        'action',
        'error',
        'level',
        'channel',
        'details',
        'log_data',
        'message',
        'data',
        'component',
        'request_id',
        'tablename',
        'recuid',
        'recpid',
        'event_pid',
        'workspace',
        'IP',
    ];

    public function __construct(private ConnectionPool $connectionPool)
    {
    }

    /** @return array{records: list<array<string, mixed>>, total: int} */
    public function search(LogFilter $filter, int $limit, int $offset): array
    {
        $limit = min(max($limit, 1), self::MAX_LIMIT);
        $offset = max($offset, 0);

        $queryBuilder = $this->createQueryBuilder();
        $queryBuilder->select(...self::FIELDS)->from(self::TABLE);
        $this->applyFilter($queryBuilder, $filter);
        $queryBuilder
            ->orderBy('tstamp', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        $countQueryBuilder = $this->createQueryBuilder();
        $countQueryBuilder->count('uid')->from(self::TABLE);
        $this->applyFilter($countQueryBuilder, $filter);

        /** @var list<array<string, mixed>> $records */
        $records = $queryBuilder->executeQuery()->fetchAllAssociative();
        $total = $countQueryBuilder->executeQuery()->fetchOne();

        return [
            'records' => $records,
            'total' => is_numeric($total) ? (int) $total : 0,
        ];
    }

    /**
     * Usernames of the given backend users, deleted accounts included — a log entry outlives its
     * author's account, and naming them is the point.
     *
     * @param list<int> $userIds
     * @return array<int, string>
     */
    public function findUsernames(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn(int $uid): bool => $uid > 0)));
        if ($userIds === []) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder
            ->select('uid', 'username')
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($userIds, ArrayParameterType::INTEGER)),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $usernames = [];
        foreach ($rows as $row) {
            $uid = $row['uid'] ?? null;
            $username = $row['username'] ?? null;
            if (is_numeric($uid) && is_string($username)) {
                $usernames[(int) $uid] = $username;
            }
        }

        return $usernames;
    }

    private function createQueryBuilder(): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->getRestrictions()->removeAll();

        return $queryBuilder;
    }

    /**
     * `escapeLikeWildcards()` only escapes `%` and `_`, while LIKE also reads a backslash as its
     * escape character — so a literal backslash (a namespace, the `\/` of JSON) needs doubling first.
     */
    private function likePattern(QueryBuilder $queryBuilder, string $term): string
    {
        return '%' . $queryBuilder->escapeLikeWildcards(addcslashes($term, '\\')) . '%';
    }

    /** The term as it appears inside a json_encode()d string value, without the quotes. */
    private function jsonFragment(string $term): string
    {
        $encoded = json_encode($term, JSON_INVALID_UTF8_SUBSTITUTE);

        return $encoded === false ? $term : substr($encoded, 1, -1);
    }

    private function applyFilter(QueryBuilder $queryBuilder, LogFilter $filter): void
    {
        $expr = $queryBuilder->expr();

        if ($filter->userId > 0) {
            $queryBuilder->andWhere($expr->eq('userid', $queryBuilder->createNamedParameter($filter->userId, ParameterType::INTEGER)));
        }
        if ($filter->type !== null) {
            $queryBuilder->andWhere($expr->eq('type', $queryBuilder->createNamedParameter($filter->type, ParameterType::INTEGER)));
        }
        if ($filter->errorsOnly) {
            $queryBuilder->andWhere($expr->or(
                $expr->gt('error', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                $expr->in('level', $queryBuilder->createNamedParameter(self::ERROR_LEVELS, ArrayParameterType::STRING)),
            ));
        }
        if ($filter->level !== '') {
            $queryBuilder->andWhere($expr->eq('level', $queryBuilder->createNamedParameter($filter->level)));
        }
        if ($filter->channel !== '') {
            $queryBuilder->andWhere($expr->eq('channel', $queryBuilder->createNamedParameter($filter->channel)));
        }
        if ($filter->tableName !== '') {
            $queryBuilder->andWhere($expr->eq('tablename', $queryBuilder->createNamedParameter($filter->tableName)));
        }
        if ($filter->recordUid > 0) {
            $queryBuilder->andWhere($expr->eq('recuid', $queryBuilder->createNamedParameter($filter->recordUid, ParameterType::INTEGER)));
        }
        if ($filter->since > 0) {
            $queryBuilder->andWhere($expr->gte('tstamp', $queryBuilder->createNamedParameter($filter->since, ParameterType::INTEGER)));
        }
        if ($filter->until > 0) {
            $queryBuilder->andWhere($expr->lte('tstamp', $queryBuilder->createNamedParameter($filter->until, ParameterType::INTEGER)));
        }
        if ($filter->search === '') {
            return;
        }

        // The text a reader sees is assembled from a template (`details`, or the PSR-3 `message`) and
        // its substitutes (`log_data` / `data`), so a term may sit in any of the four. The data columns
        // hold json_encode() output, where `/` is `\/` and `ä` is `\u00e4`: match the encoded form too.
        $plain = $queryBuilder->createNamedParameter($this->likePattern($queryBuilder, $filter->search));
        $encoded = $queryBuilder->createNamedParameter($this->likePattern($queryBuilder, $this->jsonFragment($filter->search)));
        $queryBuilder->andWhere($expr->or(
            $expr->like('details', $plain),
            $expr->like('message', $plain),
            $expr->like('log_data', $plain),
            $expr->like('data', $plain),
            $expr->like('log_data', $encoded),
            $expr->like('data', $encoded),
        ));
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Log;

use MarekSkopal\MsMcpServer\Service\LogFilter;
use MarekSkopal\MsMcpServer\Service\LogMessageFormatter;
use MarekSkopal\MsMcpServer\Service\LogService;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Tool\Helper\RowField;
use MarekSkopal\MsMcpServer\Tool\Result\LogEntryResult;
use MarekSkopal\MsMcpServer\Tool\Result\LogListResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class LogListTool
{
    /**
     * `sys_log.type` codes. Mirrors core's `TYPO3\CMS\Core\SysLog\Type`, which is `@internal`
     * (core is moving to PSR-3 levels and channels), so the values are kept here. `logger` (0) is
     * not a core type: it is what core's PSR-3 `DatabaseWriter` leaves in the column.
     */
    public const array TYPES = [
        'logger' => 0,
        'database' => 1,
        'file' => 2,
        'cache' => 3,
        'extension' => 4,
        'error' => 5,
        'site' => 6,
        'setting' => 254,
        'login' => 255,
    ];

    /** PSR-3 level names, as core writes them to `sys_log.level`. */
    public const array LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public function __construct(
        private LogService $logService,
        private LogMessageFormatter $formatter,
        private PermissionService $permissionService,
    ) {
    }

    #[McpTool(
        name: 'log_list',
        description: 'List entries of the TYPO3 backend log (sys_log, what the backend Log module shows), newest first.'
            . ' Restricted to admin backend users.'
            . ' Filters (all optional, combined with AND): "userId" (backend user uid), "type" (database, file, cache,'
            . ' extension, error, site, setting, login, or logger for entries of the PSR-3 DatabaseWriter, which'
            . ' carry a "component" instead), "errorsOnly" (error > 0 — 1 user error, 2 system error, 3 security notice,'
            . ' 4 warning — or a level of warning and above), "level" (PSR-3: emergency, alert, critical, error,'
            . ' warning, notice, info, debug), "channel", "tableName" + "recordUid" (the record the entry is about),'
            . ' "since" / "until" (unix timestamps, inclusive) and "search" (substring of the message or its data).'
            . ' Each entry carries the formatted "message", the raw template it was built from ("details") and the'
            . ' decoded "data".'
            . ' MCP tool calls are logged here too (type extension, data.tool). "limit" is capped at 500.',
        annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    )]
    public function execute(
        int $userId = 0,
        string $type = '',
        bool $errorsOnly = false,
        string $level = '',
        string $channel = '',
        string $tableName = '',
        int $recordUid = 0,
        int $since = 0,
        int $until = 0,
        string $search = '',
        int $limit = 50,
        int $offset = 0,
    ): LogListResult {
        if (!$this->permissionService->isAdmin()) {
            throw new ToolCallException('Admin access required');
        }

        $filter = new LogFilter(
            userId: $userId,
            type: $this->resolveType($type),
            errorsOnly: $errorsOnly,
            level: $this->resolveLevel($level),
            channel: trim($channel),
            tableName: trim($tableName),
            recordUid: $recordUid,
            since: $since,
            until: $until,
            search: trim($search),
        );

        if ($filter->since > 0 && $filter->until > 0 && $filter->since > $filter->until) {
            throw new ToolCallException(sprintf('"since" (%d) is after "until" (%d).', $filter->since, $filter->until));
        }

        $result = $this->logService->search($filter, $limit, $offset);
        $usernames = $this->logService->findUsernames(
            array_map(static fn(array $row): int => RowField::asInt($row, 'userid'), $result['records']),
        );
        $typeNames = array_flip(self::TYPES);

        $records = array_map(
            function (array $row) use ($usernames, $typeNames): LogEntryResult {
                $userId = RowField::asInt($row, 'userid');
                $type = RowField::asInt($row, 'type');
                $details = RowField::asString($row, 'details');
                if ($details === '' && RowField::asString($row, 'message') !== '') {
                    // A PSR-3 DatabaseWriter row: message/data instead of details/log_data.
                    $details = RowField::asString($row, 'message');
                    $data = $this->formatter->decodeData($row['data'] ?? null);
                    $message = $this->formatter->interpolate($details, $data);
                } else {
                    $data = $this->formatter->decodeData($row['log_data'] ?? null);
                    $message = $this->formatter->format($details, $data);
                }

                return new LogEntryResult(
                    uid: RowField::asInt($row, 'uid'),
                    tstamp: RowField::asInt($row, 'tstamp'),
                    userId: $userId,
                    username: $usernames[$userId] ?? null,
                    type: $type,
                    typeName: $typeNames[$type] ?? 'unknown',
                    action: RowField::asInt($row, 'action'),
                    error: RowField::asInt($row, 'error'),
                    level: RowField::asString($row, 'level'),
                    channel: RowField::asString($row, 'channel'),
                    message: $message,
                    details: $details,
                    data: $data,
                    tableName: RowField::asString($row, 'tablename'),
                    recordUid: RowField::asInt($row, 'recuid'),
                    recordPid: RowField::asInt($row, 'recpid'),
                    eventPid: RowField::asInt($row, 'event_pid'),
                    workspace: RowField::asInt($row, 'workspace'),
                    ip: RowField::asString($row, 'IP'),
                    component: RowField::asString($row, 'component'),
                    requestId: RowField::asString($row, 'request_id'),
                );
            },
            $result['records'],
        );

        return new LogListResult($records, $result['total']);
    }

    private function resolveType(string $type): ?int
    {
        $type = strtolower(trim($type));
        if ($type === '') {
            return null;
        }

        return self::TYPES[$type] ?? throw new ToolCallException(
            sprintf('Unknown log type "%s". Supported types: %s.', $type, implode(', ', array_keys(self::TYPES))),
        );
    }

    private function resolveLevel(string $level): string
    {
        $level = strtolower(trim($level));
        if ($level === '' || in_array($level, self::LEVELS, true)) {
            return $level;
        }

        throw new ToolCallException(
            sprintf('Unknown log level "%s". Supported levels: %s.', $level, implode(', ', self::LEVELS)),
        );
    }
}

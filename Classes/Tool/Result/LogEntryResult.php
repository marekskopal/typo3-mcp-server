<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Result;

/** One `sys_log` row as `log_list` returns it. */
readonly class LogEntryResult
{
    /**
     * @param string $details the raw template: `sys_log.details`, or the PSR-3 `message` for a DatabaseWriter row
     * @param array<array-key, mixed>|null $data the decoded `log_data` (or PSR-3 `data`) the message was built from
     */
    public function __construct(
        public int $uid,
        public int $tstamp,
        public int $userId,
        public ?string $username,
        public int $type,
        public string $typeName,
        public int $action,
        public int $error,
        public string $level,
        public string $channel,
        public string $message,
        public string $details,
        public ?array $data,
        public string $tableName,
        public int $recordUid,
        public int $recordPid,
        public int $eventPid,
        public int $workspace,
        public string $ip,
        public string $component,
        public string $requestId,
    ) {
    }
}

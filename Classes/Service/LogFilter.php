<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

/**
 * The constraints of one {@see LogService::search()} over `sys_log`. Every field's "empty" value
 * (0, '', false, and null for `type`, where 0 is a real value) means "do not filter on it".
 */
readonly class LogFilter
{
    public function __construct(
        public int $userId = 0,
        public ?int $type = null,
        public bool $errorsOnly = false,
        public string $level = '',
        public string $channel = '',
        public string $tableName = '',
        public int $recordUid = 0,
        public int $since = 0,
        public int $until = 0,
        public string $search = '',
    ) {
    }
}

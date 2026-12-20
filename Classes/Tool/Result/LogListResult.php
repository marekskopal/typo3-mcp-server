<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Result;

readonly class LogListResult
{
    /** @param list<LogEntryResult> $records newest first */
    public function __construct(public array $records, public int $total)
    {
    }
}

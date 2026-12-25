<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Result;

readonly class PageUrlResult
{
    /** @param list<PageUrlMatchResult> $pages */
    public function __construct(public string $url, public array $pages,)
    {
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Result;

readonly class PageUrlMatchResult
{
    /**
     * @param int $uid the page in the default language, as the other page tools expect it
     * @param array<mixed> $routeArguments what a route enhancer read from the path, e.g. the news record of a detail URL
     */
    public function __construct(
        public int $uid,
        public string $title,
        public string $site,
        public int $languageId,
        public string $languageTitle,
        public array $routeArguments,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Cache;

use MarekSkopal\MsMcpServer\Service\CacheService;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Tool\Result\CacheClearedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class CacheClearTool
{
    public function __construct(private CacheService $cacheService, private PermissionService $permissionService)
    {
    }

    #[McpTool(
        name: 'cache_clear',
        description: 'Clear TYPO3 caches. Scope: "pages" (default) clears page and content caches,'
            . ' "all" clears all caches including system caches, "page" clears cache for a single page (requires pageId).',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function execute(string $scope = 'pages', int $pageId = 0): CacheClearedResult
    {
        if (!in_array($scope, ['pages', 'all', 'page'], true)) {
            throw new ToolCallException('Invalid scope: ' . $scope . '. Valid scopes: pages, all, page');
        }

        if ($scope === 'page' && $pageId === 0) {
            throw new ToolCallException('pageId is required when scope is "page"');
        }

        // Flushing every cache (including system caches) is an admin-only action in TYPO3 core and
        // is a cheap DoS lever on production, so restrict the "all" scope to administrators.
        if ($scope === 'all' && !$this->permissionService->isAdmin()) {
            throw new ToolCallException('Clearing all caches requires administrator privileges.');
        }

        match ($scope) {
            'pages' => $this->cacheService->flushPageCaches(),
            'all' => $this->cacheService->flushAllCaches(),
            'page' => $this->cacheService->flushPageCache($pageId),
        };

        return new CacheClearedResult($scope);
    }
}

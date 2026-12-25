<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\PageUrlResolver;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Tool\Result\PageUrlResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class PagesResolveUrlTool
{
    public function __construct(private PageUrlResolver $pageUrlResolver, private PermissionService $permissionService,)
    {
    }

    #[McpTool(
        name: 'pages_resolve_url',
        description: 'Find the page behind a frontend URL, e.g. one the user pasted. Returns the page uid, site and language, and in'
            . ' routeArguments what the URL says beyond the page, such as the record of a detail view. Hidden pages are found too.'
            . ' A path such as "/about" is looked up in every site and can return several pages: ask which one is meant.'
            . ' An empty pages list means that no page you may read matches. If the URL is from another environment'
            . ' (e.g. production), pass only its path.',
        annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    )]
    public function execute(string $url): PageUrlResult
    {
        // Up front, so that the refusal does not depend on whether the URL matches a page.
        if (!$this->permissionService->canSelectTable('pages')) {
            throw new ToolCallException('Access denied: you do not have read permission for table "pages".', 1766700004);
        }

        return new PageUrlResult($url, $this->pageUrlResolver->resolve($url));
    }
}

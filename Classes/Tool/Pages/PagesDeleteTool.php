<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Tool\Result\RecordDeletedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class PagesDeleteTool
{
    public function __construct(private DataHandlerService $dataHandlerService, private RecordService $recordService)
    {
    }

    #[McpTool(
        name: 'pages_delete',
        description: 'Delete a page by its uid.'
            . ' Set dryRun to true to check what would happen without deleting anything.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    public function execute(int $uid, bool $dryRun = false): RecordDeletedResult
    {
        // For the real call as well as the preview: findByUid() applies the read permissions and the
        // workspace, so a missing, a hidden and an already deleted record all get the same answer.
        if ($this->recordService->findByUid('pages', $uid, ['uid', 'pid']) === null) {
            throw new ToolCallException('Page not found or not accessible: ' . $uid);
        }

        if ($dryRun) {
            return new RecordDeletedResult($uid, dryRun: true);
        }

        $this->dataHandlerService->deleteRecord('pages', $uid);

        return new RecordDeletedResult($uid);
    }
}

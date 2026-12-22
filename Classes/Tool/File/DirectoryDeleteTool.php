<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\File;

use MarekSkopal\MsMcpServer\Service\FileService;
use MarekSkopal\MsMcpServer\Tool\Result\FileDeletedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

readonly class DirectoryDeleteTool
{
    public function __construct(private FileService $fileService)
    {
    }

    #[McpTool(
        name: 'directory_delete',
        description: 'Delete a directory from a storage.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    public function execute(string $directoryIdentifier, bool $recursive = false, int $storageUid = 1): FileDeletedResult
    {
        $this->fileService->deleteDirectory($storageUid, $directoryIdentifier, $recursive);

        return new FileDeletedResult($directoryIdentifier);
    }
}

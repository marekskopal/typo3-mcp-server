<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\File;

use MarekSkopal\MsMcpServer\Service\FileService;
use MarekSkopal\MsMcpServer\Tool\Result\FileUploadedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class FileUploadTool
{
    public function __construct(private FileService $fileService)
    {
    }

    #[McpTool(
        name: 'file_upload',
        description: 'Upload a file to a storage directory. Provide either "content" for plain text or "base64Content" for base64-encoded binary data. Exactly one must be specified.'
            . ' Directory paths must lie inside the user\'s file mounts; call file_storage_list first if the valid roots are not already known.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false),
    )]
    public function execute(
        string $fileName,
        string $base64Content = '',
        string $content = '',
        string $directoryPath = '/',
        int $storageUid = 1,
    ): FileUploadedResult {
        $fileContent = $this->resolveContent($base64Content, $content);
        $result = $this->fileService->uploadFile($storageUid, $directoryPath, $fileName, $fileContent);

        return new FileUploadedResult($result['uid'], $result['name'], $result['identifier'], $result['size'], $result['mimeType']);
    }

    private function resolveContent(string $base64Content, string $content): string
    {
        if ($base64Content !== '' && $content !== '') {
            throw new ToolCallException('Provide either "content" or "base64Content", not both');
        }

        if ($base64Content === '' && $content === '') {
            throw new ToolCallException('Either "content" or "base64Content" must be provided');
        }

        if ($content !== '') {
            return $content;
        }

        $decoded = base64_decode($base64Content, true);
        if ($decoded === false) {
            throw new ToolCallException('Invalid base64 content');
        }

        return $decoded;
    }
}

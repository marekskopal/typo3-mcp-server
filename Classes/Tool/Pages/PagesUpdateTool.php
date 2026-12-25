<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Service\TextEditService;
use MarekSkopal\MsMcpServer\Tool\Helper\FieldRejection;
use MarekSkopal\MsMcpServer\Tool\Helper\JsonObjectParser;
use MarekSkopal\MsMcpServer\Tool\Result\RecordUpdatedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

readonly class PagesUpdateTool
{
    public function __construct(private DataHandlerService $dataHandlerService, private TcaSchemaService $tcaSchemaService,)
    {
    }

    #[McpTool(
        name: 'pages_update',
        description: 'Update an existing page. Pass fields as a JSON object string with field names and their new values.'
            . TextEditService::HINT,
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false),
    )]
    public function execute(int $uid, string $fields): RecordUpdatedResult
    {
        $data = JsonObjectParser::parse($fields, 'fields');

        $writableFields = $this->tcaSchemaService->getWritableFields('pages');
        $filteredData = array_intersect_key($data, array_flip($writableFields));
        $ignoredFields = array_values(array_diff(array_keys($data), array_keys($filteredData)));

        if ($filteredData === []) {
            throw FieldRejection::noValidFields('pages', $ignoredFields);
        }

        $this->dataHandlerService->updateRecord('pages', $uid, $filteredData);

        return new RecordUpdatedResult($uid, array_keys($filteredData), $ignoredFields);
    }
}

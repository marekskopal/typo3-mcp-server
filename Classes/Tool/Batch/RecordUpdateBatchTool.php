<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Batch;

use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Tool\Helper\JsonObjectParser;
use MarekSkopal\MsMcpServer\Tool\Helper\UidListParser;
use MarekSkopal\MsMcpServer\Tool\Result\BatchRecordsUpdatedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class RecordUpdateBatchTool
{
    public function __construct(
        private DataHandlerService $dataHandlerService,
        private TcaSchemaService $tcaSchemaService,
        private RecordService $recordService,
    ) {
    }

    #[McpTool(
        name: 'record_update_batch',
        description: 'Update the same fields on multiple records in any table.'
            . ' Pass UIDs as comma-separated (e.g. "1,2,3") and fields as a JSON object (e.g. {"hidden":1}).'
            . ' All specified records will be updated with the same field values.'
            . ' Non-existent UIDs are skipped and reported in skippedUids.'
            . ' Set dryRun to true to preview the change: the response lists exactly what would be'
            . ' affected and nothing is written.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    public function execute(string $tableName, string $uids, string $fields, bool $dryRun = false): BatchRecordsUpdatedResult
    {
        $uidList = UidListParser::parse($uids);
        $existingUids = $this->recordService->findExistingUids($tableName, $uidList);

        if ($existingUids === []) {
            throw new ToolCallException('None of the provided UIDs exist in table ' . $tableName);
        }

        $skippedUids = array_values(array_diff($uidList, $existingUids));
        $writableFields = $this->tcaSchemaService->getWritableFields($tableName);

        $fieldData = JsonObjectParser::parse($fields, 'fields');

        $validFields = [];
        $ignoredFields = [];
        foreach ($fieldData as $field => $value) {
            if (in_array($field, $writableFields, true)) {
                $validFields[$field] = $value;
            } else {
                $ignoredFields[] = $field;
            }
        }

        if ($validFields === []) {
            throw new ToolCallException('No valid writable fields provided');
        }

        // Validate MM values on the dry run too, so the preview rejects what the write would.
        $validFields = $this->dataHandlerService->normalizeFields($tableName, $validFields);

        if (!$dryRun) {
            $this->dataHandlerService->updateRecords($tableName, $existingUids, $validFields);
        }

        return new BatchRecordsUpdatedResult(
            $existingUids,
            count($existingUids),
            array_keys($validFields),
            $ignoredFields,
            $skippedUids,
            $dryRun,
        );
    }
}

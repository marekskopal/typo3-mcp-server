<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Batch;

use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Tool\Helper\MoveTarget;
use MarekSkopal\MsMcpServer\Tool\Helper\UidListParser;
use MarekSkopal\MsMcpServer\Tool\Result\BatchRecordsMovedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

readonly class RecordMoveBatchTool
{
    public function __construct(private DataHandlerService $dataHandlerService, private RecordService $recordService)
    {
    }

    #[McpTool(
        name: 'record_move_batch',
        description: 'Move multiple records to a new position in a single operation.'
            . ' Pass UIDs as comma-separated (e.g. "1,2,3").'
            . ' Provide exactly one of: targetPid (move all to the top of that page)'
            . ' or afterUid (place all after that sibling record).'
            . ' The records end up in the order the UIDs are given.'
            . ' Non-existent UIDs are skipped and reported in skippedUids.'
            . ' Set dryRun to true to preview the change: the response lists exactly what would be'
            . ' affected and nothing is written.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    public function execute(
        string $tableName,
        string $uids,
        int $targetPid = -1,
        int $afterUid = 0,
        bool $dryRun = false,
    ): BatchRecordsMovedResult
    {
        $target = MoveTarget::resolve($targetPid, $afterUid);

        $uidList = UidListParser::parse($uids);
        $existingUids = $this->recordService->findExistingUids($tableName, $uidList);

        if ($existingUids === []) {
            throw new ToolCallException('None of the provided UIDs exist in table ' . $tableName);
        }

        $skippedUids = array_values(array_diff($uidList, $existingUids));

        if (!$dryRun) {
            $this->dataHandlerService->moveRecords($tableName, $existingUids, $target);
        }

        return new BatchRecordsMovedResult($existingUids, count($existingUids), $target, $skippedUids, $dryRun);
    }
}

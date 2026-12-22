<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Table\Handler;

use MarekSkopal\MsMcpServer\Logging\AuditLogger;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Tool\Helper\UidListParser;
use MarekSkopal\MsMcpServer\Tool\Result\BatchRecordsDeletedResult;
use MarekSkopal\MsMcpServer\Tool\Table\TableToolConfig;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Psr\Log\LoggerInterface;

/** `<prefix>_delete_batch`. @internal */
final readonly class DeleteBatchHandler extends AbstractTableToolHandler
{
    public function __construct(
        TableToolConfig $config,
        AuditLogger $auditLogger,
        LoggerInterface $logger,
        private RecordService $recordService,
        private DataHandlerService $dataHandlerService,
    ) {
        parent::__construct($config, $auditLogger, $logger);
    }

    public function toolName(): string
    {
        return $this->config->toolName('delete_batch');
    }

    public function description(): string
    {
        return 'Delete multiple ' . $this->config->subject() . 's in a single operation.'
            . ' Pass UIDs as a comma-separated string (e.g. "1,2,3").'
            . ' Non-existent UIDs are skipped and reported in skippedUids.'
            . ' Set dryRun to true to preview the change: the response lists exactly what would be'
            . ' affected and nothing is written.';
    }

    public function annotations(): ToolAnnotations
    {
        return new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false);
    }

    public function __invoke(string $uids, bool $dryRun = false): BatchRecordsDeletedResult
    {
        return $this->run(
            function () use ($uids, $dryRun): BatchRecordsDeletedResult {
                $uidList = UidListParser::parse($uids);
                $existingUids = $this->recordService->findExistingUids($this->config->tableName, $uidList);

                if ($existingUids === []) {
                    throw new ToolCallException('None of the provided UIDs exist in table ' . $this->config->tableName);
                }

                $skippedUids = array_values(array_diff($uidList, $existingUids));

                if (!$dryRun) {
                    $this->dataHandlerService->deleteRecords($this->config->tableName, $existingUids);
                }

                return new BatchRecordsDeletedResult($existingUids, count($existingUids), $skippedUids, $dryRun);
            },
            [$uids, $dryRun],
        );
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Tool\Result\RecordListResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

readonly class PagesListTool
{
    public function __construct(private RecordService $recordService, private TcaSchemaService $tcaSchemaService,)
    {
    }

    #[McpTool(
        name: 'pages_list',
        description: 'List pages by parent page ID with pagination. Use sysLanguageUid to filter by language (0 = default, -1 = all).'
            . ' Use selectFields (comma-separated) to choose which fields to return.'
            . ' Pass includeTotal=false to get "hasMore" instead of "total", which is faster when many records match.'
            . ' In a non-live workspace, results are workspace-overlaid: the response carries "hasMore"'
            . ' instead of "total" (a SQL COUNT cannot be overlaid) — page with offset until hasMore is false.',
        annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    )]
    public function execute(
        int $pid = 0,
        int $limit = 20,
        int $offset = 0,
        int $sysLanguageUid = -1,
        string $selectFields = '',
        bool $includeTotal = true,
    ): RecordListResult
    {
        $translationConfig = $this->tcaSchemaService->getTranslationConfig('pages');

        if ($selectFields !== '') {
            $requested = array_map('trim', explode(',', $selectFields));
            $readable = $this->tcaSchemaService->getReadFields('pages');
            $allowed = array_merge(['uid', 'pid'], $readable);
            $valid = array_values(array_intersect($requested, $allowed));
            $fields = $valid !== []
                ? array_values(array_unique(array_merge(['uid', 'pid'], $valid)))
                : $this->tcaSchemaService->getListFields('pages');
        } else {
            $fields = $this->tcaSchemaService->getListFields('pages');
        }

        $languageField = $translationConfig['languageField'];
        if ($languageField !== null && !in_array($languageField, $fields, true)) {
            $fields[] = $languageField;
        }

        $transOrigPointerField = $translationConfig['transOrigPointerField'];
        if ($transOrigPointerField !== null && !in_array($transOrigPointerField, $fields, true)) {
            $fields[] = $transOrigPointerField;
        }

        $result = $this->recordService->findByPid(
            'pages',
            $pid,
            $limit,
            $offset,
            $fields,
            $sysLanguageUid >= 0 && $languageField !== null ? $sysLanguageUid : null,
            $sysLanguageUid >= 0 ? $languageField : null,
            $includeTotal,
        );

        return RecordListResult::fromQuery($result);
    }
}

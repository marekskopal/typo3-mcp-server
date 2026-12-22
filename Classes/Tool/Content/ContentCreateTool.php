<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Content;

use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\FlexFormFieldConverter;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Tool\Helper\CreatePosition;
use MarekSkopal\MsMcpServer\Tool\Helper\FieldRejection;
use MarekSkopal\MsMcpServer\Tool\Helper\JsonObjectParser;
use MarekSkopal\MsMcpServer\Tool\Result\RecordCreatedResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

readonly class ContentCreateTool
{
    public function __construct(
        private DataHandlerService $dataHandlerService,
        private TcaSchemaService $tcaSchemaService,
        private RecordService $recordService,
    ) {
    }

    #[McpTool(
        name: 'content_create',
        description: 'Create a new content element on a page. Pass fields as a JSON object string.'
            . ' Use sysLanguageUid to set the language (0 = default, -1 = all languages).'
            . CreatePosition::DESCRIPTION
            . FlexFormFieldConverter::HINT,
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false),
    )]
    public function execute(
        int $pid,
        string $fields,
        int $sysLanguageUid = 0,
        int $afterUid = 0,
        string $position = CreatePosition::BOTTOM,
    ): RecordCreatedResult
    {
        $data = JsonObjectParser::parse($fields, 'fields');

        $writableFields = $this->tcaSchemaService->getWritableFields('tt_content');
        $filteredData = array_intersect_key($data, array_flip($writableFields));

        $translationConfig = $this->tcaSchemaService->getTranslationConfig('tt_content');
        $languageField = $translationConfig['languageField'];
        if ($languageField !== null) {
            $filteredData[$languageField] = $sysLanguageUid;
            unset($data[$languageField]);
        }

        $ignoredFields = array_values(array_diff(array_keys($data), array_keys($filteredData)));

        if ($filteredData === []) {
            throw FieldRejection::noValidFields('tt_content', $ignoredFields);
        }

        $target = CreatePosition::resolve($this->recordService, 'tt_content', $pid, $afterUid, $position);
        $uid = $this->dataHandlerService->createRecord('tt_content', $target, $filteredData);

        return new RecordCreatedResult($uid, $ignoredFields);
    }
}

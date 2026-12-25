<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Tool\Dynamic;

use MarekSkopal\MsMcpServer\Logging\AuditLogger;
use MarekSkopal\MsMcpServer\Repository\DiscoveredTableRepository;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Tests\Unit\Support\JsonResult;
use MarekSkopal\MsMcpServer\Tool\Dynamic\DynamicToolRegistrar;
use MarekSkopal\MsMcpServer\Tool\Result\BatchRecordsDeletedResult;
use MarekSkopal\MsMcpServer\Tool\Result\BatchRecordsMovedResult;
use MarekSkopal\MsMcpServer\Tool\Result\BatchRecordsUpdatedResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordCreatedResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordDeletedResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordMovedResult;
use MarekSkopal\MsMcpServer\Tool\Result\RecordUpdatedResult;
use Mcp\Exception\ToolCallException;
use Mcp\Server;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use MarekSkopal\MsMcpServer\Tool\Table\TableToolFactory;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use const JSON_THROW_ON_ERROR;

#[CoversClass(DynamicToolRegistrar::class)]
final class DynamicToolRegistrarTest extends TestCase
{
    private const string TABLE = 'tx_test_domain_model_item';

    protected function setUp(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [
            self::TABLE => [
                'label' => 'Item',
                'prefix' => 'item',
                'listFields' => ['uid', 'pid', 'title'],
                'readFields' => ['uid', 'pid', 'title', 'description'],
                'writableFields' => ['title', 'description'],
            ],
        ];
    }

    protected function tearDown(): void
    {
        // Several tests make the table translatable by writing TCA mid-body. Clearing it here rather
        // than at the end of each body keeps a failing test from leaking that into the next one.
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'], $GLOBALS['TCA'][self::TABLE]);
    }

    public function testRegisterAddsToolsToBuilder(): void
    {
        $registrar = $this->createRegistrar();

        $builder = Server::builder();
        $registrar->register($builder);

        $this->addToAssertionCount(1);
    }

    public function testRegisterSkipsWhenNoTablesConfigured(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [];

        $registrar = $this->createRegistrar();

        $builder = Server::builder();
        $registrar->register($builder);

        $this->addToAssertionCount(1);
    }

    public function testRegisterResolvesFieldsFromTcaWhenNotProvided(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [
            self::TABLE => [
                'label' => 'Item',
                'prefix' => 'item',
            ],
        ];

        $GLOBALS['TCA'][self::TABLE] = [
            'ctrl' => ['label' => 'title'],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
                'description' => ['config' => ['type' => 'text']],
            ],
        ];

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::once())
            ->method('findByPid')
            ->with(self::TABLE, 0, 20, 0, ['uid', 'pid', 'title'])
            ->willReturn(['records' => [], 'total' => 0]);

        $registrar = $this->makeRegistrar(
            $recordService,
            $this->createStub(DataHandlerService::class),
            $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $this->createStub(AuditLogger::class),
        );

        $builder = Server::builder();
        $registrar->register($builder);

        // Verify TCA resolution by invoking the list tool and checking correct fields were used
        $tools = $this->getRegisteredTools($builder);
        $listTool = null;
        foreach ($tools as $tool) {
            if (($tool['name'] ?? null) === 'item_list') {
                /** @var \Closure $listTool */
                $listTool = $tool['handler'];

                break;
            }
        }
        self::assertNotNull($listTool);
        $listTool();

    }

    public function testRegisterSkipsTableWithNoReadFields(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [
            self::TABLE => [
                'label' => 'Item',
                'prefix' => 'item',
                'readFields' => [],
                'listFields' => [],
                'writableFields' => [],
            ],
        ];

        $registrar = $this->createRegistrar();

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        self::assertSame([], $tools);
    }

    public function testListToolCallsRecordService(): void
    {
        $expectedResult = ['records' => [['uid' => 1, 'title' => 'Test']], 'total' => 1];

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::once())
            ->method('findByPid')
            ->with(self::TABLE, 10, 20, 0, ['uid', 'pid', 'title'])
            ->willReturn($expectedResult);

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class),'list');
        $result = JsonResult::of($closure(10));

        self::assertSame(1, $result['total']);
        self::assertSame('Test', $result['records'][0]['title']);
    }

    public function testListToolThrowsToolCallExceptionOnError(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByPid')
            ->willThrowException(new \RuntimeException('DB error'));

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class),'list');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('An internal error occurred');

        $closure(10);
    }

    public function testGetToolCallsRecordService(): void
    {
        $record = ['uid' => 1, 'pid' => 10, 'title' => 'Test', 'description' => 'Desc'];

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::once())
            ->method('findByUid')
            ->with(self::TABLE, 1, ['uid', 'pid', 'title', 'description'])
            ->willReturn($record);

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class),'get');
        $result = JsonResult::of($closure(1));

        self::assertSame(1, $result['uid']);
        self::assertSame('Test', $result['title']);
    }

    public function testGetToolReturnsErrorWhenNotFound(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')->willReturn(null);

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class),'get');
        $result = JsonResult::of($closure(999));

        self::assertFalse($result['found']);
        self::assertSame('tx_test_domain_model_item', $result['table']);
        self::assertSame(999, $result['uid']);
        self::assertSame('Item record not found', $result['message']);
    }

    public function testGetToolThrowsToolCallExceptionOnError(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')
            ->willThrowException(new \RuntimeException('DB error'));

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class),'get');

        $this->expectException(ToolCallException::class);
        $closure(1);
    }

    public function testCreateToolCallsDataHandlerService(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('createRecord')
            ->with(self::TABLE, 10, ['title' => 'New Item'])
            ->willReturn(42);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'create',
        );
        $result = $closure(10, json_encode(['title' => 'New Item'], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(RecordCreatedResult::class, $result);
        self::assertSame(42, $result->uid);
    }

    /**
     * The decode used to happen outside RegistrarToolRunner, so a malformed `fields` threw a
     * JsonException straight past it: no sys_log entry and no error sanitisation, the two
     * guarantees the runner exists to provide.
     */
    public function testCreateToolAuditsAndReportsMalformedFields(): void
    {
        $auditLogger = $this->createMock(AuditLogger::class);
        $auditLogger->expects(self::once())
            ->method('logFailure')
            ->with('item_create', 'tool', ['{"title":"Broken"', 10, 0, 0, 'bottom'], self::anything(), self::anything(), self::TABLE, 0);
        $auditLogger->expects(self::never())->method('logSuccess');

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::never())->method('createRecord');

        $registrar = $this->makeRegistrar(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $auditLogger,
        );

        $builder = Server::builder();
        $registrar->register($builder);

        $closure = null;
        foreach ($this->getRegisteredTools($builder) as $tool) {
            if (($tool['name'] ?? null) === 'item_create') {
                $closure = $tool['handler'];

                break;
            }
        }

        self::assertNotNull($closure);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('fields must be a JSON object, but is not valid JSON');

        $closure(10, '{"title":"Broken"');
    }

    public function testCreateToolRejectsNonObjectFields(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::never())->method('createRecord');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'create',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('fields must be a JSON object, got a number.');

        $closure(10, '5');
    }

    public function testCreateToolFiltersInvalidFields(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('createRecord')
            ->with(self::TABLE, 10, ['title' => 'Valid'])
            ->willReturn(42);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'create',
        );
        $result = $closure(10, json_encode(['title' => 'Valid', 'invalid_field' => 'ignored'], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(RecordCreatedResult::class, $result);
        self::assertSame(42, $result->uid);
        self::assertSame(['invalid_field'], $result->ignoredFields);
    }

    public function testCreateToolReturnsErrorWhenNoValidFields(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::never())->method('createRecord');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'create',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No valid fields provided');

        $closure(10, json_encode(['invalid' => 'value'], JSON_THROW_ON_ERROR));
    }

    public function testCreateToolThrowsToolCallExceptionOnError(): void
    {
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $dataHandlerService->method('createRecord')
            ->willThrowException(new \RuntimeException('DataHandler error'));

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'create',
        );

        $this->expectException(ToolCallException::class);
        $closure(10, json_encode(['title' => 'Test'], JSON_THROW_ON_ERROR));
    }

    public function testUpdateToolCallsDataHandlerService(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('updateRecord')
            ->with(self::TABLE, 1, ['title' => 'Updated']);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'update',
        );
        $result = $closure(1, json_encode(['title' => 'Updated'], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(RecordUpdatedResult::class, $result);
        self::assertSame(1, $result->uid);
        self::assertSame(['title'], $result->updated);
    }

    public function testUpdateToolReturnsIgnoredFields(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('updateRecord')
            ->with(self::TABLE, 1, ['title' => 'Updated']);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'update',
        );
        $result = $closure(1, json_encode(['title' => 'Updated', 'bad' => 'x'], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(RecordUpdatedResult::class, $result);
        self::assertSame(['title'], $result->updated);
        self::assertSame(['bad'], $result->ignoredFields);
    }

    public function testUpdateToolReturnsErrorWhenNoValidFields(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::never())->method('updateRecord');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'update',
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No valid fields provided');

        $closure(1, json_encode(['invalid' => 'value'], JSON_THROW_ON_ERROR));
    }

    public function testUpdateToolThrowsToolCallExceptionOnError(): void
    {
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $dataHandlerService->method('updateRecord')
            ->willThrowException(new \RuntimeException('DataHandler error'));

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'update',
        );

        $this->expectException(ToolCallException::class);
        $closure(1, json_encode(['title' => 'Test'], JSON_THROW_ON_ERROR));
    }

    public function testMoveToolCallsDataHandlerServiceWithAfterUid(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        // afterUid=3 → DataHandler target = -3
        $dataHandlerService->expects(self::once())
            ->method('moveRecord')
            ->with(self::TABLE, 5, -3);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'move',
        );
        $result = $closure(5, afterUid: 3);

        self::assertInstanceOf(RecordMovedResult::class, $result);
        self::assertSame(5, $result->uid);
        self::assertSame(-3, $result->target);
    }

    public function testMoveToolCallsDataHandlerServiceWithTargetPid(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('moveRecord')
            ->with(self::TABLE, 5, 10);

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'move',
        );
        $result = $closure(5, targetPid: 10);

        self::assertInstanceOf(RecordMovedResult::class, $result);
        self::assertSame(10, $result->target);
    }

    public function testMoveToolReturnsErrorWhenNeitherTargetGiven(): void
    {
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::never())->method('moveRecord');

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'move',
        );

        $this->expectException(ToolCallException::class);

        $closure(5);
    }

    public function testMoveToolThrowsToolCallExceptionOnError(): void
    {
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $dataHandlerService->method('moveRecord')
            ->willThrowException(new \RuntimeException('Move failed'));

        $closure = $this->getRegisteredClosure(
            $this->createStub(RecordService::class),
            $dataHandlerService,
            'move',
        );

        $this->expectException(ToolCallException::class);
        $closure(5, targetPid: 10);
    }

    public function testDeleteToolCallsDataHandlerService(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')->willReturn(['uid' => 1]);
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('deleteRecord')
            ->with(self::TABLE, 5);

        $closure = $this->getRegisteredClosure(
            $recordService,
            $dataHandlerService,
            'delete',
        );
        $result = $closure(5);

        self::assertInstanceOf(RecordDeletedResult::class, $result);
        self::assertSame(5, $result->uid);
    }

    public function testDeleteToolThrowsToolCallExceptionOnError(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')->willReturn(['uid' => 1]);
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $dataHandlerService->method('deleteRecord')
            ->willThrowException(new \RuntimeException('Delete failed'));

        $closure = $this->getRegisteredClosure(
            $recordService,
            $dataHandlerService,
            'delete',
        );

        $this->expectException(ToolCallException::class);
        $closure(5);
    }

    public function testListToolPassesLanguageFilterForTranslatableTable(): void
    {
        $GLOBALS['TCA'][self::TABLE] = [
            'ctrl' => [
                'label' => 'title',
                'languageField' => 'sys_language_uid',
                'transOrigPointerField' => 'l10n_parent',
            ],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
                'description' => ['config' => ['type' => 'text']],
            ],
        ];

        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [
            self::TABLE => [
                'label' => 'Item',
                'prefix' => 'item',
            ],
        ];

        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::once())
            ->method('findByPid')
            ->with(
                self::TABLE,
                10,
                20,
                0,
                self::anything(),
                0,
                'sys_language_uid',
            )
            ->willReturn(['records' => [], 'total' => 0]);

        $registrar = $this->makeRegistrar(
            $recordService,
            $this->createStub(DataHandlerService::class),
            $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $this->createStub(AuditLogger::class),
        );

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        $listTool = null;
        foreach ($tools as $tool) {
            if (($tool['name'] ?? null) === 'item_list') {
                /** @var \Closure $listTool */
                $listTool = $tool['handler'];

                break;
            }
        }
        self::assertNotNull($listTool);
        $listTool(10, 20, 0, 0);

    }

    public function testGetToolIncludesTranslationsForTranslatableTable(): void
    {
        $GLOBALS['TCA'][self::TABLE] = [
            'ctrl' => [
                'label' => 'title',
                'languageField' => 'sys_language_uid',
                'transOrigPointerField' => 'l10n_parent',
            ],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
            ],
        ];

        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [
            self::TABLE => [
                'label' => 'Item',
                'prefix' => 'item',
            ],
        ];

        $recordService = $this->createMock(RecordService::class);
        $recordService->method('findByUid')->willReturn([
            'uid' => 1,
            'pid' => 10,
            'title' => 'Test',
            'sys_language_uid' => 0,
            'l10n_parent' => 0,
        ]);
        $recordService->expects(self::once())
            ->method('findTranslations')
            ->with(self::TABLE, 1, 'sys_language_uid', 'l10n_parent')
            ->willReturn([['uid' => 2, 'sys_language_uid' => 1]]);

        $registrar = $this->makeRegistrar(
            $recordService,
            $this->createStub(DataHandlerService::class),
            $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $this->createStub(AuditLogger::class),
        );

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        $getTool = null;
        foreach ($tools as $tool) {
            if (($tool['name'] ?? null) === 'item_get') {
                /** @var \Closure $getTool */
                $getTool = $tool['handler'];

                break;
            }
        }
        self::assertNotNull($getTool);
        $result = JsonResult::of($getTool(1));

        self::assertSame([['uid' => 2, 'sys_language_uid' => 1]], $result['translations']);

    }

    public function testRegisterIncludesDiscoveredTables(): void
    {
        // Clear EXTCONF tables so only discovered tables are used
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [];

        $GLOBALS['TCA']['tx_discovered_domain_model_item'] = [
            'ctrl' => ['label' => 'title'],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
            ],
        ];

        $repository = $this->createStub(DiscoveredTableRepository::class);
        $repository->method('findEnabled')->willReturn([
            ['uid' => 1, 'table_name' => 'tx_discovered_domain_model_item', 'label' => 'Discovered Item', 'prefix' => 'discovered_item', 'enabled' => 1],
        ]);

        $registrar = $this->createRegistrar(discoveredTableRepository: $repository);

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        $toolNames = array_column($tools, 'name');

        self::assertContains('discovered_item_list', $toolNames);
        self::assertContains('discovered_item_get', $toolNames);
        self::assertContains('discovered_item_delete_batch', $toolNames);
        self::assertContains('discovered_item_update_batch', $toolNames);
        self::assertContains('discovered_item_move_batch', $toolNames);

        unset($GLOBALS['TCA']['tx_discovered_domain_model_item']);
    }

    public function testRegisterSkipsTamperedDiscoveredTables(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [];

        $tca = ['ctrl' => ['label' => 'title'], 'columns' => ['title' => ['config' => ['type' => 'input']]]];
        $GLOBALS['TCA']['tx_discovered_domain_model_item'] = $tca;
        // Valid TCA for the tampered rows, so it is the validation — not a missing schema — that skips them.
        $GLOBALS['TCA']['tx_evil_thing'] = $tca;
        $GLOBALS['TCA']['tx_other_thing'] = $tca;

        $repository = $this->createStub(DiscoveredTableRepository::class);
        $repository->method('findEnabled')->willReturn([
            ['uid' => 1, 'table_name' => 'tx_discovered_domain_model_item', 'label' => 'Discovered Item', 'prefix' => 'discovered_item', 'enabled' => 1],
            // System table (excluded), reserved built-in prefix, and a malformed prefix respectively.
            ['uid' => 2, 'table_name' => 'be_users', 'label' => 'Users', 'prefix' => 'sneaky', 'enabled' => 1],
            ['uid' => 3, 'table_name' => 'tx_evil_thing', 'label' => 'Evil', 'prefix' => 'pages', 'enabled' => 1],
            ['uid' => 4, 'table_name' => 'tx_other_thing', 'label' => 'Other', 'prefix' => 'Bad Prefix!', 'enabled' => 1],
        ]);

        $registrar = $this->createRegistrar(discoveredTableRepository: $repository);

        $builder = Server::builder();
        $registrar->register($builder);

        $toolNames = array_column($this->getRegisteredTools($builder), 'name');

        self::assertContains('discovered_item_list', $toolNames);
        self::assertNotContains('sneaky_list', $toolNames);
        self::assertNotContains('pages_list', $toolNames);
        self::assertNotContains('Bad Prefix!_list', $toolNames);

        unset($GLOBALS['TCA']['tx_discovered_domain_model_item'], $GLOBALS['TCA']['tx_evil_thing'], $GLOBALS['TCA']['tx_other_thing']);
    }

    public function testExtconfTakesPrecedenceOverDiscoveredTables(): void
    {
        // Both EXTCONF and discovered have the same table - EXTCONF should win
        $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables'] = [
            self::TABLE => [
                'label' => 'EXTCONF Item',
                'prefix' => 'item',
                'listFields' => ['uid', 'pid', 'title'],
                'readFields' => ['uid', 'pid', 'title', 'description'],
                'writableFields' => ['title', 'description'],
            ],
        ];

        $repository = $this->createStub(DiscoveredTableRepository::class);
        $repository->method('findEnabled')->willReturn([
            ['uid' => 1, 'table_name' => self::TABLE, 'label' => 'Discovered Item', 'prefix' => 'discovered_item', 'enabled' => 1],
        ]);

        $registrar = $this->createRegistrar(discoveredTableRepository: $repository);

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);
        $toolNames = array_column($tools, 'name');

        // EXTCONF prefix 'item' should be used, not 'discovered_item'
        self::assertContains('item_list', $toolNames);
        self::assertNotContains('discovered_item_list', $toolNames);
    }

    public function testRegisterHandlesDiscoveredTableRepositoryFailure(): void
    {
        $repository = $this->createStub(DiscoveredTableRepository::class);
        $repository->method('findEnabled')->willThrowException(new \RuntimeException('DB error'));

        $registrar = $this->createRegistrar(discoveredTableRepository: $repository);

        $builder = Server::builder();
        $registrar->register($builder);

        // Should still register EXTCONF tools despite repository failure
        $tools = $this->getRegisteredTools($builder);
        $toolNames = array_column($tools, 'name');

        self::assertContains('item_list', $toolNames);
    }

    public function testDeleteBatchToolCallsDataHandlerService(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([1, 2, 3]);

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('deleteRecords')
            ->with(self::TABLE, [1, 2, 3]);

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'delete_batch');
        $result = $closure('1,2,3');

        self::assertInstanceOf(BatchRecordsDeletedResult::class, $result);
        self::assertSame([1, 2, 3], $result->uids);
        self::assertSame(3, $result->count);
        self::assertSame([], $result->skippedUids);
    }

    public function testDeleteBatchToolSkipsNonExistentUids(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([1, 3]);

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('deleteRecords')
            ->with(self::TABLE, [1, 3]);

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'delete_batch');
        $result = $closure('1,2,3');

        self::assertInstanceOf(BatchRecordsDeletedResult::class, $result);
        self::assertSame([1, 3], $result->uids);
        self::assertSame(2, $result->count);
        self::assertSame([2], $result->skippedUids);
    }

    public function testDeleteBatchToolThrowsWhenNoUidsExist(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([]);

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class), 'delete_batch');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('None of the provided UIDs exist');

        $closure('1,2,3');
    }

    public function testUpdateBatchToolCallsDataHandlerService(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([1, 2]);

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('updateRecords')
            ->with(self::TABLE, [1, 2], ['title' => 'Updated']);

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'update_batch');
        $result = $closure('1,2', json_encode(['title' => 'Updated'], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(BatchRecordsUpdatedResult::class, $result);
        self::assertSame([1, 2], $result->uids);
        self::assertSame(2, $result->count);
        self::assertSame(['title'], $result->updatedFields);
        self::assertSame([], $result->ignoredFields);
        self::assertSame([], $result->skippedUids);
    }

    public function testUpdateBatchToolSkipsNonExistentUidsAndIgnoresInvalidFields(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([1]);

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('updateRecords')
            ->with(self::TABLE, [1], ['title' => 'Updated']);

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'update_batch');
        $result = $closure('1,2', json_encode(['title' => 'Updated', 'invalid' => 'x'], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(BatchRecordsUpdatedResult::class, $result);
        self::assertSame([1], $result->uids);
        self::assertSame([2], $result->skippedUids);
        self::assertSame(['title'], $result->updatedFields);
        self::assertSame(['invalid'], $result->ignoredFields);
    }

    public function testUpdateBatchToolThrowsWhenNoValidFields(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([1]);

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class), 'update_batch');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('No valid writable fields');

        $closure('1', json_encode(['invalid' => 'value'], JSON_THROW_ON_ERROR));
    }

    public function testMoveBatchToolCallsDataHandlerServiceWithTargetPid(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([10, 20]);

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::once())
            ->method('moveRecords')
            ->with(self::TABLE, [10, 20], 5);

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'move_batch');
        $result = $closure('10,20', targetPid: 5);

        self::assertInstanceOf(BatchRecordsMovedResult::class, $result);
        self::assertSame([10, 20], $result->uids);
        self::assertSame(2, $result->count);
        self::assertSame(5, $result->target);
        self::assertSame([], $result->skippedUids);
    }

    public function testMoveBatchToolCallsDataHandlerServiceWithAfterUid(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([10]);

        $dataHandlerService = $this->createMock(DataHandlerService::class);

        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        // afterUid=3 → DataHandler target = -3
        $dataHandlerService->expects(self::once())
            ->method('moveRecords')
            ->with(self::TABLE, [10], -3);

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'move_batch');
        $result = $closure('10,20', afterUid: 3);

        self::assertInstanceOf(BatchRecordsMovedResult::class, $result);
        self::assertSame([10], $result->uids);
        self::assertSame([20], $result->skippedUids);
    }

    public function testMoveBatchToolReturnsErrorWhenNeitherTargetGiven(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $dataHandlerService = $this->createMock(DataHandlerService::class);
        $dataHandlerService->method('normalizeFields')->willReturnArgument(1);
        $dataHandlerService->expects(self::never())->method('moveRecords');

        $closure = $this->getRegisteredClosure($recordService, $dataHandlerService, 'move_batch');

        $this->expectException(ToolCallException::class);

        $closure('10,20');
    }

    public function testMoveBatchToolThrowsWhenNoUidsExist(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findExistingUids')->willReturn([]);

        $closure = $this->getRegisteredClosure($recordService, $this->createStub(DataHandlerService::class), 'move_batch');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('None of the provided UIDs exist');

        $closure('10,20', targetPid: 5);
    }

    public function testUpdateToolAuditLogsArgumentsTableAndRecordUid(): void
    {
        $auditLogger = $this->createMock(AuditLogger::class);
        $auditLogger->expects(self::once())
            ->method('logSuccess')
            ->with('item_update', 'tool', [5, '{"title":"New"}'], self::anything(), self::TABLE, 5);

        $registrar = $this->makeRegistrar(
            $this->createStub(RecordService::class),
            $this->createStub(DataHandlerService::class),
            $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $auditLogger,
        );

        $builder = Server::builder();
        $registrar->register($builder);

        $closure = null;
        foreach ($this->getRegisteredTools($builder) as $tool) {
            if (($tool['name'] ?? null) === 'item_update') {
                $closure = $tool['handler'];

                break;
            }
        }
        self::assertNotNull($closure);

        $result = $closure(5, '{"title":"New"}');
        self::assertInstanceOf(RecordUpdatedResult::class, $result);
    }

    public function testListToolAuditLogsFailureWithArgumentsAndTable(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByPid')->willThrowException(new \RuntimeException('DB error'));

        $auditLogger = $this->createMock(AuditLogger::class);
        $auditLogger->expects(self::once())
            ->method('logFailure')
            ->with('item_list', 'tool', [10, 20, 0, '', true], self::anything(), 'DB error', self::TABLE, 0);

        $registrar = $this->makeRegistrar(
            $recordService,
            $this->createStub(DataHandlerService::class),
            $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $auditLogger,
        );

        $builder = Server::builder();
        $registrar->register($builder);

        $closure = null;
        foreach ($this->getRegisteredTools($builder) as $tool) {
            if (($tool['name'] ?? null) === 'item_list') {
                $closure = $tool['handler'];

                break;
            }
        }
        self::assertNotNull($closure);

        $this->expectException(ToolCallException::class);
        $closure(10);
    }

    private function createRegistrar(
        ?RecordService $recordService = null,
        ?DataHandlerService $dataHandlerService = null,
        ?DiscoveredTableRepository $discoveredTableRepository = null,
    ): DynamicToolRegistrar {
        return $this->makeRegistrar(
            $recordService ?? $this->createStub(RecordService::class),
            $dataHandlerService ?? $this->createStub(DataHandlerService::class),
            $discoveredTableRepository ?? $this->createEmptyDiscoveredTableRepository(),
            new NullLogger(),
            $this->createStub(AuditLogger::class),
        );
    }

    private function createEmptyDiscoveredTableRepository(): DiscoveredTableRepository
    {
        $repository = $this->createStub(DiscoveredTableRepository::class);
        $repository->method('findEnabled')->willReturn([]);

        return $repository;
    }

    /**
     * Registers tools on a builder and extracts the closure for a specific tool type.
     * Uses reflection to access the builder's internal tools array.
     */
    private function makeRegistrar(
        RecordService $recordService,
        DataHandlerService $dataHandlerService,
        DiscoveredTableRepository $discoveredTableRepository,
        LoggerInterface $logger,
        AuditLogger $auditLogger,
    ): DynamicToolRegistrar {
        return new DynamicToolRegistrar(
            new TcaSchemaService(),
            $discoveredTableRepository,
            $logger,
            new TableToolFactory($recordService, $dataHandlerService, $auditLogger, $logger),
        );
    }

    private function getRegisteredClosure(
        RecordService $recordService,
        DataHandlerService $dataHandlerService,
        string $toolType,
    ): \Closure {
        $registrar = $this->makeRegistrar($recordService, $dataHandlerService, $this->createEmptyDiscoveredTableRepository(), new NullLogger(), $this->createStub(AuditLogger::class));

        $builder = Server::builder();
        $registrar->register($builder);

        $tools = $this->getRegisteredTools($builder);

        $toolName = 'item_' . $toolType;
        foreach ($tools as $tool) {
            if (($tool['name'] ?? null) === $toolName) {
                /** @var \Closure $handler */
                $handler = $tool['handler'];

                return $handler;
            }
        }

        self::fail('Tool "' . $toolName . '" was not registered');
    }

    /**
     * Handlers are registered as `[$handler, '__invoke']` instance callables; wrapping them in a
     * Closure keeps the call sites below reading as plain function calls.
     *
     * @return list<array{handler: \Closure, name: string}>
     */
    private function getRegisteredTools(Server\Builder $builder): array
    {
        $reflection = new \ReflectionClass($builder);
        $property = $reflection->getProperty('tools');
        /** @var list<array{handler: callable, name: string}> $tools */
        $tools = $property->getValue($builder);

        return array_map(
            static fn(array $tool): array => [
                'handler' => \Closure::fromCallable($tool['handler']),
                'name' => $tool['name'],
            ],
            $tools,
        );
    }
}

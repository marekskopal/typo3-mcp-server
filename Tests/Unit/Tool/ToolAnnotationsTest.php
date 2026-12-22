<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Tool;

use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Table;
use MarekSkopal\MsMcpServer\Logging\AuditLogger;
use MarekSkopal\MsMcpServer\Logging\MutationClassifier;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Tool\Redirect\RedirectToolRegistrar;
use MarekSkopal\MsMcpServer\Tool\Scheduler\SchedulerToolRegistrar;
use MarekSkopal\MsMcpServer\Tool\Table\TableToolConfig;
use MarekSkopal\MsMcpServer\Tool\Table\TableToolFactory;
use MarekSkopal\MsMcpServer\Tool\TypoScript\TypoScriptToolRegistrar;
use MarekSkopal\MsMcpServer\Tool\Workspace\WorkspaceToolRegistrar;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Registry;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Package\PackageManager;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

/**
 * Every tool has to state its behaviour hints. A hint left out is not neutral: the MCP spec reads a
 * missing one as "writes, destructive, open world", so a forgotten read tool looks dangerous.
 */
#[CoversNothing]
final class ToolAnnotationsTest extends TestCase
{
    /** Writes that only add something, or only change state from which no content can be lost. */
    private const array NON_DESTRUCTIVE_WRITES = [
        'cache_clear',
        'content_copy',
        'content_create',
        'directory_create',
        'file_copy',
        'file_reference_add',
        'file_upload',
        'file_upload_from_url',
        'pages_copy',
        'pages_create',
        'record_create',
        'record_translate',
        'redirect_create',
        'translatable_create',
        'thing_create',
        'typoscript_create',
        'workspace_stage_set',
        'workspace_switch',
    ];

    protected function tearDown(): void
    {
        unset($GLOBALS['TCA']['sys_template']);
    }

    public function testAttributeToolsStateTheirHints(): void
    {
        $count = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__ . '/../../../Classes/Tool', \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if (!str_contains((string) file_get_contents($file->getPathname()), '#[McpTool')) {
                continue;
            }

            $relativePath = explode('/Classes/', $file->getPathname())[1];
            /** @var class-string $class */
            $class = 'MarekSkopal\\MsMcpServer\\' . str_replace(['/', '.php'], ['\\', ''], $relativePath);
            $attributes = (new \ReflectionMethod($class, 'execute'))->getAttributes(McpTool::class);
            self::assertCount(1, $attributes, $class);

            $tool = $attributes[0]->newInstance();
            self::assertNotNull($tool->name, $class);
            // The audit log grades these by class short name, not by tool name.
            $this->assertHints($tool->name, $tool->annotations, $file->getBasename('.php'));
            $count++;
        }

        self::assertGreaterThan(50, $count);
    }

    public function testRegistrarAndGeneratedToolsStateTheirHints(): void
    {
        $tools = $this->registeredTools();

        // One from each source, so a registrar that silently skipped itself cannot pass unnoticed.
        foreach ([
            'redirect_list', 'scheduler_list', 'typoscript_create', 'workspace_publish', 'thing_move_batch', 'translatable_list',
        ] as $expected) {
            self::assertArrayHasKey($expected, $tools);
        }

        foreach ($tools as $name => $annotations) {
            $this->assertHints($name, $annotations, $name);
        }
    }

    private function assertHints(string $name, ?ToolAnnotations $annotations, string $auditName): void
    {
        self::assertNotNull($annotations, 'Tool without annotations: ' . $name);
        self::assertSame(
            MutationClassifier::isMutation($auditName, 'tool'),
            $annotations->readOnlyHint === false,
            'readOnlyHint disagrees with the audit log\'s MutationClassifier: ' . $name,
        );
        self::assertSame($name === 'file_upload_from_url', $annotations->openWorldHint, 'openWorldHint: ' . $name);

        if ($annotations->readOnlyHint === true) {
            // The spec gives these two a meaning only for a tool that writes.
            self::assertNull($annotations->destructiveHint, 'destructiveHint on a read tool: ' . $name);
            self::assertNull($annotations->idempotentHint, 'idempotentHint on a read tool: ' . $name);

            return;
        }

        self::assertSame(
            !in_array($name, self::NON_DESTRUCTIVE_WRITES, true),
            $annotations->destructiveHint,
            'destructiveHint: ' . $name,
        );
        self::assertNotNull($annotations->idempotentHint, 'idempotentHint missing: ' . $name);

        // In a workspace, DataHandler::deleteAction() discards an existing delete placeholder, so
        // deleting a record twice brings it back. A client must not retry these blindly.
        $isFileSystemDelete = in_array($name, ['file_delete', 'directory_delete'], true);
        if (preg_match('/_delete(_batch)?$/', $name) === 1 && !$isFileSystemDelete || $name === 'file_reference_remove') {
            self::assertFalse($annotations->idempotentHint, 'A record delete is not idempotent: ' . $name);
        }
    }

    /** @return array<string, ToolAnnotations|null> */
    private function registeredTools(): array
    {
        $packageManager = $this->createStub(PackageManager::class);
        $packageManager->method('isPackageActive')->willReturn(true);
        ExtensionManagementUtility::setPackageManager($packageManager);
        $GLOBALS['TCA']['sys_template'] = ['ctrl' => [], 'columns' => []];

        $table = $this->createStub(Table::class);
        $table->method('hasColumn')->willReturn(true);
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('introspectTableByUnquotedName')->willReturn($table);
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schemaManager);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $recordService = $this->createStub(RecordService::class);
        $dataHandlerService = $this->createStub(DataHandlerService::class);
        $auditLogger = $this->createStub(AuditLogger::class);
        $logger = new NullLogger();
        $factory = new TableToolFactory($recordService, $dataHandlerService, $auditLogger, $logger);

        $registry = new Registry();
        $builder = Server::builder()->setServerInfo('Test', '1.0')->setRegistry($registry);

        (new RedirectToolRegistrar($recordService, $dataHandlerService, $logger, $auditLogger, $factory))->register($builder);
        (new SchedulerToolRegistrar($recordService, $connectionPool, $logger, $auditLogger, $factory))->register($builder);
        (new TypoScriptToolRegistrar($recordService, $dataHandlerService, $logger, $auditLogger, $factory))->register($builder);
        (new WorkspaceToolRegistrar(
            $recordService,
            $dataHandlerService,
            $connectionPool,
            $this->createStub(PermissionService::class),
            $logger,
            $auditLogger,
        ))->register($builder);
        $factory->registerAll($builder, $this->config('thing', null));
        $factory->registerAll($builder, $this->config('translatable', 'sys_language_uid'));
        $builder->build();

        $tools = [];
        foreach ($registry->getTools()->references as $tool) {
            self::assertInstanceOf(\Mcp\Schema\Tool::class, $tool);
            $tools[$tool->name] = $tool->annotations;
        }

        return $tools;
    }

    private function config(string $prefix, ?string $languageField): TableToolConfig
    {
        return new TableToolConfig(
            tableName: 'tx_demo_' . $prefix,
            label: 'Demo',
            prefix: $prefix,
            listFields: ['uid', 'pid', 'title'],
            readFields: ['uid', 'pid', 'title'],
            writableFields: ['title'],
            languageField: $languageField,
            transOrigPointerField: $languageField === null ? null : 'l10n_parent',
        );
    }
}

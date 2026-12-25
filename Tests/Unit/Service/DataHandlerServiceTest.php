<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use MarekSkopal\MsMcpServer\DataHandling\LocalizationFieldOverrideHook;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\MmFieldNormalizer;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Service\TextEditService;
use MarekSkopal\MsMcpServer\Service\WorkspaceContextService;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Versioning\VersionState;

#[CoversClass(DataHandlerService::class)]
final class DataHandlerServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
        unset($GLOBALS['TCA'], $GLOBALS['TYPO3_REQUEST']);
    }

    public function testUpdateRecordHandsTheDatamapToDataHandler(): void
    {
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())
            ->method('start')
            ->with(['pages' => [68 => ['title' => 'Výsledky 2025/2026', 'slug' => '/o-lize/vysledky-2025/2026', 'hidden' => 0]]], []);
        $dataHandler->expects(self::once())->method('process_datamap');
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $this->createService()->updateRecord(
            'pages',
            68,
            ['title' => 'Výsledky 2025/2026', 'slug' => '/o-lize/vysledky-2025/2026', 'hidden' => 0],
        );
    }

    public function testUpdateRecordWritesTheResultOfTextEdits(): void
    {
        $this->setUpPagesTca();
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->with(['pages' => [68 => ['title' => 'Hello']]], []);
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $this->createService(textEditService: $this->createTextEditService())
            ->updateRecord('pages', 68, ['title' => [['search' => 'Helo', 'replace' => 'Hello']]]);
    }

    public function testTextEditsAreRefusedWhereNoSingleRecordIsUpdated(): void
    {
        $this->setUpPagesTca();
        $service = $this->createService(textEditService: $this->createTextEditService());
        $fields = ['title' => [['search' => 'Helo', 'replace' => 'Hello']]];
        $writes = [
            static fn () => $service->createRecord('pages', 1, $fields),
            static fn () => $service->updateRecords('pages', [68, 69], $fields),
            static fn () => $service->localizeRecord('pages', 68, 1, $fields),
            static fn () => $service->normalizeFields('pages', $fields),
        ];

        $codes = [];
        foreach ($writes as $write) {
            try {
                $write();
            } catch (ToolCallException $e) {
                $codes[] = $e->getCode();
            }
        }

        self::assertSame([1766600003, 1766600003, 1766600003, 1766600003], $codes);
    }

    public function testDataHandlerErrorLogIsRelayedToTheClient(): void
    {
        // DataHandler's errorLog holds messages TYPO3 itself shows to editors ("Attempt to modify
        // record … without permission"). They are safe to relay and are the only way a client
        // learns *why* a write was refused — an "internal error" leaves it guessing.
        $dataHandler = $this->createStub(DataHandler::class);
        $dataHandler->errorLog = ['Attempt to modify record "Home" (pages:68) without permission.'];
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        try {
            $this->createService()->updateRecord('pages', 68, ['title' => 'x']);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertSame(1712000021, $e->getCode());
            self::assertStringContainsString('Attempt to modify record "Home" (pages:68) without permission.', $e->getMessage());
        }
    }

    public function testHookFailureDuringDatamapIsReportedAsPossiblyAppliedWithoutRelayingTheRawMessage(): void
    {
        // asl-brno pages_update uid 68 (title + slug + hidden): DataHandler wrote the row, then
        // EXT:redirects' slug hook threw from processDatamap_afterDatabaseOperations. The client
        // saw only "An internal error occurred" and could not tell the write had happened.
        $dataHandler = $this->createStub(DataHandler::class);
        $dataHandler->method('process_datamap')
            ->willThrowException(new \Error('Call to a member function getIdentifier() on null'));
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('error')
            ->with(self::stringContains('DataHandler'), self::callback(
                static fn (array $context): bool => ($context['exception'] ?? null) instanceof \Error
                    && ($context['table'] ?? null) === 'pages'
                    && ($context['uid'] ?? null) === 68,
            ));

        try {
            $this->createService($logger)->updateRecord('pages', 68, ['slug' => '/new']);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertSame(1725700010, $e->getCode());
            self::assertStringContainsString('pages:68', $e->getMessage());
            self::assertStringContainsString('may already have been applied', $e->getMessage());
            self::assertStringContainsString('Error', $e->getMessage());
            // The raw message may embed SQL or paths in general; it goes to the log, not the client.
            self::assertStringNotContainsString('getIdentifier', $e->getMessage());
            self::assertInstanceOf(\Error::class, $e->getPrevious());
        }
    }

    public function testCreateRecordReportsHookFailureWithTheTableAndPid(): void
    {
        $dataHandler = $this->createStub(DataHandler::class);
        $dataHandler->method('process_datamap')->willThrowException(new \RuntimeException('boom', 42));
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        try {
            $this->createService()->createRecord('pages', 5, ['title' => 'x']);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertSame(1725700010, $e->getCode());
            self::assertStringContainsString('creating a pages record on pid 5', $e->getMessage());
            self::assertStringContainsString('RuntimeException (code 42)', $e->getMessage());
            self::assertStringNotContainsString('boom', $e->getMessage());
        }
    }

    public function testToolCallExceptionFromDataHandlerPassesThroughUnchanged(): void
    {
        $original = new ToolCallException('already client-facing', 7);
        $dataHandler = $this->createStub(DataHandler::class);
        $dataHandler->method('process_cmdmap')->willThrowException($original);
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        try {
            $this->createService()->deleteRecord('pages', 68);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertSame($original, $e);
        }
    }

    public function testCreateFileReferencesWritesTheMetadataButKeepsTheRelationColumns(): void
    {
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->with(self::callback(
            static function (array $datamap): bool {
                $references = array_values($datamap['sys_file_reference'] ?? []);

                return count($references) === 2
                    && $references[0]['alternative'] === 'Hall'
                    && $references[0]['uid_local'] === 2
                    && $references[0]['uid_foreign'] === 100
                    && !isset($references[1]['alternative'])
                    && $references[1]['uid_local'] === 3;
            },
        ), []);
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $this->createService()->createFileReferences('tt_content', 100, 'image', [2, 3], [0 => ['alternative' => 'Hall', 'uid_foreign' => 9]]);
    }

    public function testCreateFileReferencesAppendsToTheExistingReferencesOnTheGivenPage(): void
    {
        // DataHandler::processRemapStack() reads an underscore in a NEW id as "<table>_<id>". With ids like
        // "NEW_ref_…" the new references fell out of the parent's list: count 0, sorting_foreign never set.
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->with(self::callback(
            static function (array $datamap): bool {
                $references = $datamap['sys_file_reference'] ?? [];
                $newIds = array_keys($references);
                $reference = $references[$newIds[0]] ?? [];

                return count($newIds) === 1
                    && preg_match('/^NEW[0-9a-f]+$/', (string) $newIds[0]) === 1
                    && $reference['pid'] === 7
                    && !isset($reference['sorting_foreign'])
                    && $datamap['tt_content'][100]['image'] === '301,302,' . $newIds[0];
            },
        ), []);
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $this->createService()->createFileReferences('tt_content', 100, 'image', [2], [], 7, [301, 302]);
    }

    public function testLocalizeRecordAppliesTranslatedFieldsInTheSameRun(): void
    {
        // #37: the translated title has to reach the NEW page core's localize creates, or its slug is
        // generated from "[Translate to Czech:] Features" and a later fix leaves redirects behind.
        $this->setUpPagesTca();
        $hook = new LocalizationFieldOverrideHook();
        $nestedRecord = ['title' => '[Translate to Czech:] Features', 'hidden' => 1, 'sys_language_uid' => 1, 'l10n_parent' => 12];

        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->with([], ['pages' => [12 => ['localize' => 1]]]);
        $dataHandler->expects(self::once())->method('process_cmdmap')->willReturnCallback(
            static function () use ($hook, &$nestedRecord, $dataHandler): void {
                $hook->processDatamap_preProcessFieldArray($nestedRecord, 'pages', 'NEW1', $dataHandler);
                // @phpstan-ignore property.internal
                $dataHandler->copyMappingArray = ['pages' => [12 => 40]];
            },
        );
        $dataHandler->expects(self::never())->method('process_datamap');
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $newUid = $this->createService(hook: $hook)->localizeRecord('pages', 12, 1, ['title' => 'Funkce', 'hidden' => 0]);

        self::assertSame(40, $newUid);
        self::assertSame('Funkce', $nestedRecord['title']);
        self::assertSame(0, $nestedRecord['hidden']);
    }

    public function testLocalizeRecordFallsBackToAnUpdateWhenTheNewRecordWasNotReached(): void
    {
        $this->setUpPagesTca();
        $hook = new LocalizationFieldOverrideHook();

        $localize = $this->createStub(DataHandler::class);
        $localize->method('process_cmdmap')->willReturnCallback(static function () use ($localize): void {
            // @phpstan-ignore property.internal
            $localize->copyMappingArray = ['pages' => [12 => 40]];
        });
        $update = $this->createMock(DataHandler::class);
        $update->expects(self::once())->method('start')->with(['pages' => [40 => ['title' => 'Funkce']]], []);
        $update->expects(self::once())->method('process_datamap');
        GeneralUtility::addInstance(DataHandler::class, $localize);
        GeneralUtility::addInstance(DataHandler::class, $update);

        self::assertSame(40, $this->createService(hook: $hook)->localizeRecord('pages', 12, 1, ['title' => 'Funkce']));
        self::assertFalse($hook->release('pages', 12, 1), 'overrides must not outlive the call');
    }

    public function testLocalizeRecordReleasesOverridesWhenDataHandlerFails(): void
    {
        $this->setUpPagesTca();
        $hook = new LocalizationFieldOverrideHook();

        $dataHandler = $this->createStub(DataHandler::class);
        $dataHandler->errorLog = ['Localization failed'];
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        try {
            $this->createService(hook: $hook)->localizeRecord('pages', 12, 1, ['title' => 'Funkce']);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('Localization failed', $e->getMessage());
        }

        self::assertFalse($hook->release('pages', 12, 1));
    }

    public function testDeletingARecordAlreadyDeletedInTheWorkspaceIsRefusedWithoutTouchingIt(): void
    {
        // DataHandler would discard the delete placeholder, i.e. restore the record (TMS-77).
        GeneralUtility::addInstance(DataHandler::class, $this->neverStartedDataHandler());

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('tt_content:42 is already deleted in the current workspace');

        $this->createService(workspaceContext: $this->workspace([42 => VersionState::DELETE_PLACEHOLDER]))->deleteRecord('tt_content', 42);
    }

    public function testDeletingARecordMovedInTheWorkspaceUndoesTheMoveFirst(): void
    {
        $this->expectTransaction();
        $this->expectDeleteOf(42);
        $this->expectDeleteOf(42);

        $this->createService(workspaceContext: $this->workspace([42 => VersionState::MOVE_POINTER]))->deleteRecord('tt_content', 42);
    }

    public function testARefusedDeleteOfAMovedRecordFailsInsideTheTransaction(): void
    {
        // transactional() rolls back on an exception, which is what keeps the move and the edits.
        $this->expectTransaction();
        $this->expectDeleteOf(42);
        $refusing = $this->createStub(DataHandler::class);
        $refusing->errorLog = ['no permission'];
        GeneralUtility::addInstance(DataHandler::class, $refusing);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('deleting tt_content:42: no permission');

        $this->createService(workspaceContext: $this->workspace([42 => VersionState::MOVE_POINTER]))->deleteRecord('tt_content', 42);
    }

    public function testDeletingAMovedRecordByItsVersionUidDeletesTheLiveRecord(): void
    {
        $this->expectTransaction();
        $this->expectDeleteOf(42);
        $this->expectDeleteOf(42);

        $this->createService(workspaceContext: $this->workspace([42 => VersionState::MOVE_POINTER], liveUids: [99 => 42]))
            ->deleteRecord('tt_content', 99);
    }

    public function testDeletingAWorkspaceVersionUidIsRefused(): void
    {
        GeneralUtility::addInstance(DataHandler::class, $this->neverStartedDataHandler());

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('workspace_discard');

        $this->createService(workspaceContext: $this->workspace([], liveUids: [99 => null]))->deleteRecord('tt_content', 99);
    }

    public function testBatchDeleteInAWorkspaceSkipsDeletedRecordsAndAttemptsAllBeforeFailing(): void
    {
        $this->expectDeleteOf(1);
        foreach (['first refusal', 'second refusal'] as $message) {
            $refusing = $this->createStub(DataHandler::class);
            $refusing->errorLog = [$message];
            GeneralUtility::addInstance(DataHandler::class, $refusing);
        }
        $this->expectDeleteOf(5);

        try {
            $this->createService(workspaceContext: $this->workspace([2 => VersionState::DELETE_PLACEHOLDER]))
                ->deleteRecords('tt_content', [1, 2, 3, 4, 5]);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertStringContainsString('tt_content:3: first refusal', $e->getMessage());
            self::assertStringContainsString('tt_content:4: second refusal', $e->getMessage());
        }
    }

    public function testBatchDeleteInLiveStaysOneCommandMap(): void
    {
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')
            ->with([], ['tt_content' => [1 => ['delete' => 1], 2 => ['delete' => 1]]]);
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $this->createService()->deleteRecords('tt_content', [1, 2]);
    }

    public function testMoveRecordsMovesTheLastRecordFirst(): void
    {
        $commands = [];
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->willReturnCallback(
            static function (array $data, array $cmd) use (&$commands): void {
                $commands = $cmd;
            },
        );
        $dataHandler->expects(self::once())->method('process_cmdmap');
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);

        $this->createService()->moveRecords('tt_content', [30, 10, 20], -5);

        // assertSame() also compares the key order, which is the order DataHandler works in.
        self::assertSame(['tt_content' => [20 => ['move' => -5], 10 => ['move' => -5], 30 => ['move' => -5]]], $commands);
    }

    public function testMoveRecordsInWorkspacePlacesEachRecordAfterThePreviousOne(): void
    {
        $GLOBALS['TCA']['tt_content']['ctrl']['sortby'] = 'sorting';
        $this->expectMove(30, 7);
        // Refused: the next record follows the last one that was moved.
        $this->expectMove(10, -30, ['Attempt to move record without permission']);
        $this->expectMove(20, -30);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('while moving tt_content:10');

        $this->createService(workspaceContext: $this->workspace([]))->moveRecords('tt_content', [30, 10, 20], 7);
    }

    public function testMoveRecordsInWorkspaceLeavesTheAnchorInPlace(): void
    {
        $GLOBALS['TCA']['tt_content']['ctrl']['sortby'] = 'sorting';
        $this->expectMove(30, -10);
        $this->expectMove(20, -30);

        // 110 is the moved version of 10.
        $this->createService(workspaceContext: $this->workspace([], [110 => 10]))->moveRecords('tt_content', [30, 110, 20], -10);
    }

    public function testMoveRecordsInWorkspaceFollowsARecordThatMovedDespiteAnError(): void
    {
        $GLOBALS['TCA']['tt_content']['ctrl']['sortby'] = 'sorting';
        $this->expectMove(30, 7, ['The translation could not be moved']);
        $this->expectMove(10, -30);

        $workspace = $this->workspace([]);
        $workspace->method('findPlacement')->willReturn(
            ['pid' => 3, 'sorting' => 256, 'movePointer' => false],
            ['pid' => 7, 'sorting' => 128, 'movePointer' => true],
            null,
        );

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('while moving tt_content:30');

        $this->createService(workspaceContext: $workspace)->moveRecords('tt_content', [30, 10], 7);
    }

    public function testMoveRecordsInWorkspaceDoesNotFollowAPageTranslation(): void
    {
        $GLOBALS['TCA']['pages']['ctrl']['sortby'] = 'sorting';
        $this->expectMove(11, 50, table: 'pages');
        $this->expectMove(20, 50, table: 'pages');
        $this->expectMove(21, -20, table: 'pages');

        $workspace = $this->workspace([]);
        $workspace->method('isPageTranslation')->willReturnCallback(static fn (string $table, int $uid): bool => $uid === 11);

        $this->createService(workspaceContext: $workspace)->moveRecords('pages', [11, 20, 21], 50);
    }

    /** @param list<string> $errors */
    private function expectMove(int $uid, int $target, array $errors = [], string $table = 'tt_content'): void
    {
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->with([], [$table => [$uid => ['move' => $target]]]);
        $dataHandler->expects(self::once())->method('process_cmdmap');
        $dataHandler->errorLog = $errors;
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);
    }

    private function expectTransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('transactional')
            ->willReturnCallback(static fn (\Closure $callback): mixed => $callback($connection));
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);
        GeneralUtility::addInstance(ConnectionPool::class, $connectionPool);
    }

    private function expectDeleteOf(int $uid): void
    {
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::once())->method('start')->with([], ['tt_content' => [$uid => ['delete' => 1]]]);
        $dataHandler->expects(self::once())->method('process_cmdmap');
        GeneralUtility::addInstance(DataHandler::class, $dataHandler);
    }

    private function neverStartedDataHandler(): DataHandler
    {
        $dataHandler = $this->createMock(DataHandler::class);
        $dataHandler->expects(self::never())->method('start');

        return $dataHandler;
    }

    /**
     * @param array<int, VersionState> $states
     * @param array<int, int|null> $liveUids what resolveLiveUid() answers for uids other than their own
     */
    private function workspace(array $states, array $liveUids = []): WorkspaceContextService&Stub
    {
        $workspace = $this->createStub(WorkspaceContextService::class);
        $workspace->method('isLive')->willReturn(false);
        $workspace->method('isTableWorkspaceAware')->willReturn(true);
        $workspace->method('resolveLiveUid')->willReturnCallback(
            static fn (string $table, int $uid): ?int => array_key_exists($uid, $liveUids) ? $liveUids[$uid] : $uid,
        );
        $workspace->method('findVersionState')->willReturnCallback(
            static fn (string $table, int $uid): ?VersionState => $states[$uid] ?? null,
        );

        return $workspace;
    }

    private function setUpPagesTca(): void
    {
        $GLOBALS['TCA']['pages'] = [
            'ctrl' => ['languageField' => 'sys_language_uid', 'transOrigPointerField' => 'l10n_parent'],
            'columns' => ['title' => ['config' => ['type' => 'input']], 'hidden' => ['config' => ['type' => 'check']]],
        ];
    }

    private function createTextEditService(): TextEditService
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')->willReturn(['uid' => 68, 'title' => 'Helo']);

        return new TextEditService($recordService, new TcaSchemaService());
    }

    private function createService(
        ?LoggerInterface $logger = null,
        ?LocalizationFieldOverrideHook $hook = null,
        ?WorkspaceContextService $workspaceContext = null,
        ?TextEditService $textEditService = null,
    ): DataHandlerService
    {
        return new DataHandlerService(
            $this->createStub(SiteFinder::class),
            new MmFieldNormalizer(new TcaSchemaService()),
            $logger ?? new NullLogger(),
            new TcaSchemaService(),
            $hook ?? new LocalizationFieldOverrideHook(),
            workspaceContext: $workspaceContext ?? new WorkspaceContextService(),
            textEditService: $textEditService,
        );
    }
}

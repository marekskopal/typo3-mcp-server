<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use MarekSkopal\MsMcpServer\DataHandling\LocalizationFieldOverrideHook;
use MarekSkopal\MsMcpServer\Service\DataHandlerService;
use MarekSkopal\MsMcpServer\Service\MmFieldNormalizer;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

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

    private function setUpPagesTca(): void
    {
        $GLOBALS['TCA']['pages'] = [
            'ctrl' => ['languageField' => 'sys_language_uid', 'transOrigPointerField' => 'l10n_parent'],
            'columns' => ['title' => ['config' => ['type' => 'input']], 'hidden' => ['config' => ['type' => 'check']]],
        ];
    }

    private function createService(?LoggerInterface $logger = null, ?LocalizationFieldOverrideHook $hook = null): DataHandlerService
    {
        return new DataHandlerService(
            $this->createStub(SiteFinder::class),
            new MmFieldNormalizer(new TcaSchemaService()),
            $logger ?? new NullLogger(),
            new TcaSchemaService(),
            $hook ?? new LocalizationFieldOverrideHook(),
        );
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Service\TextEditService;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

#[CoversClass(TextEditService::class)]
final class TextEditServiceTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['TCA']['tt_content'] = [
            'ctrl' => ['descriptionColumn' => 'rowDescription'],
            'columns' => [
                'header' => ['config' => ['type' => 'input']],
                'bodytext' => ['config' => ['type' => 'text']],
                'secret' => ['exclude' => true, 'config' => ['type' => 'text']],
                'groups' => ['config' => ['type' => 'select', 'MM' => 'tx_mm', 'foreign_table' => 'tx_group']],
                'pi_flexform' => ['config' => ['type' => 'flex']],
                'data' => ['config' => ['type' => 'json']],
                'rowDescription' => ['config' => ['type' => 'text']],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCA'], $GLOBALS['BE_USER']);
    }

    /** @param list<array<string, mixed>> $edits */
    #[DataProvider('provideEdits')]
    public function testApplyReplacesTheEditsWithTheResultingText(string $stored, array $edits, string $expected): void
    {
        $fields = $this->createService(['uid' => 7, 'bodytext' => $stored])
            ->apply('tt_content', 7, ['bodytext' => $edits, 'header' => 'New']);

        self::assertSame(['bodytext' => $expected, 'header' => 'New'], $fields);
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, string}> */
    public static function provideEdits(): iterable
    {
        yield 'one match' => ['<p>Helo world</p>', [['search' => 'Helo', 'replace' => 'Hello']], '<p>Hello world</p>'];
        yield 'removal' => ['a b c', [['search' => ' b', 'replace' => '']], 'a c'];
        yield 'replaceAll' => ['a-a-a', [['search' => 'a', 'replace' => 'b', 'replaceAll' => true]], 'b-b-b'];
        yield 'an edit sees the result of the one before' => [
            'one',
            [['search' => 'one', 'replace' => 'two'], ['search' => 'two', 'replace' => 'three']],
            'three',
        ];
        yield 'multibyte text' => ['Příliš žluťoučký', [['search' => 'žluť', 'replace' => 'šeď']], 'Příliš šeďoučký'];
        yield 'replacement is literal' => ['cost', [['search' => 'cost', 'replace' => '$1 \\0']], '$1 \\0'];
    }

    /** @param array<mixed> $value */
    #[DataProvider('provideRefusedEdits')]
    public function testApplyRefusesEditsNamingTheField(array $value, int $code, string $message): void
    {
        try {
            $this->createService(['uid' => 7, 'bodytext' => 'aaa bbb'])->apply('tt_content', 7, ['bodytext' => $value]);
            self::fail('Expected a ToolCallException');
        } catch (ToolCallException $e) {
            self::assertSame($code, $e->getCode());
            self::assertStringContainsString('"bodytext"', $e->getMessage());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<mixed>, int, string}> */
    public static function provideRefusedEdits(): iterable
    {
        yield 'no match' => [[['search' => 'x', 'replace' => 'y']], 1766600005, 'edit 1 was not found'];
        yield 'second edit without a match' => [
            [['search' => 'bbb', 'replace' => 'c'], ['search' => 'bbb', 'replace' => 'd']],
            1766600005,
            'edit 2 was not found',
        ];
        yield 'replaceAll without a match' => [
            [['search' => 'x', 'replace' => 'y', 'replaceAll' => true]],
            1766600005,
            'not found',
        ];
        yield 'several matches' => [[['search' => 'b', 'replace' => 'y']], 1766600006, 'more than once'];
        yield 'overlapping matches' => [[['search' => 'aa', 'replace' => 'y']], 1766600006, 'more than once'];
        yield 'empty list' => [[], 1766600004, 'non-empty list'];
        yield 'single object' => [['search' => 'aaa', 'replace' => 'y'], 1766600004, 'list of edits'];
        yield 'list of strings' => [['aaa'], 1766600004, 'not an object'];
        yield 'empty search' => [[['search' => '', 'replace' => 'y']], 1766600004, '"search"'];
        yield 'missing replace' => [[['search' => 'aaa']], 1766600004, '"replace"'];
        yield 'unknown key' => [[['search' => 'aaa', 'replace' => 'y', 'replace_all' => true]], 1766600004, 'replace_all'];
        yield 'replaceAll not a bool' => [[['search' => 'aaa', 'replace' => 'y', 'replaceAll' => 'no']], 1766600004, '"replaceAll"'];
    }

    public function testArraysOfOtherFieldTypesAreLeftAloneWithoutReadingTheRecord(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::never())->method('findByUid');
        $service = new TextEditService($recordService, new TcaSchemaService());
        $fields = [
            'bodytext' => 'plain',
            'groups' => [1, 2],
            'pi_flexform' => ['sDEF' => ['a' => 'b']],
            'data' => [['search' => 'a', 'replace' => 'b', 'label' => 'c'], ['x' => 1]],
        ];

        self::assertSame($fields, $service->apply('tt_content', 7, $fields));
        $service->refuse('tt_content', $fields);
    }

    public function testApplyRefusesEditsOfAJsonFieldInsteadOfStoringThem(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionCode(1766600007);

        $this->createService(['uid' => 7])->apply('tt_content', 7, ['data' => [['search' => 'red', 'replace' => 'blue']]]);
    }

    /** getReadFields() leaves out system columns, but the TypoScript, redirect and scheduler tools offer the description. */
    public function testApplyEditsTheDescriptionColumnAndReadsThePidForTheOverlay(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::once())->method('findByUid')
            ->with('tt_content', 7, ['uid', 'pid', 'rowDescription'])
            ->willReturn(['uid' => 7, 'pid' => 1, 'rowDescription' => 'old note']);

        self::assertSame(
            ['rowDescription' => 'new note'],
            (new TextEditService($recordService, new TcaSchemaService()))
                ->apply('tt_content', 7, ['rowDescription' => [['search' => 'old', 'replace' => 'new']]]),
        );
    }

    public function testApplyRefusesAMissingRecord(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionCode(1766600002);

        $this->createService(null)->apply('tt_content', 7, ['bodytext' => [['search' => 'a', 'replace' => 'b']]]);
    }

    public function testApplyRefusesAFieldTheUserMayNotReadWithoutReadingIt(): void
    {
        $backendUser = $this->createStub(BackendUserAuthentication::class);
        $backendUser->method('isAdmin')->willReturn(false);
        $backendUser->method('check')->willReturn(false);
        $GLOBALS['BE_USER'] = $backendUser;
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::never())->method('findByUid');

        $this->expectException(ToolCallException::class);
        $this->expectExceptionCode(1766600001);

        (new TextEditService($recordService, new TcaSchemaService()))
            ->apply('tt_content', 7, ['secret' => [['search' => 'a', 'replace' => 'b']]]);
    }

    public function testRefuseNamesTheField(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionCode(1766600003);
        $this->expectExceptionMessage('Field "bodytext"');

        $this->createService(null)->refuse('tt_content', ['bodytext' => [['search' => 'a', 'replace' => 'b']]]);
    }

    /** @param array<string, mixed>|null $record */
    private function createService(?array $record): TextEditService
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')->willReturn($record);

        return new TextEditService($recordService, new TcaSchemaService());
    }
}

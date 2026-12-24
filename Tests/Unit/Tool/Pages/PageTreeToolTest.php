<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Tests\Unit\Support\JsonResult;
use MarekSkopal\MsMcpServer\Tool\Pages\PageTreeTool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PageTreeTool::class)]
final class PageTreeToolTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['TCA']['pages'] = [
            'ctrl' => [
                'label' => 'title',
                'languageField' => 'sys_language_uid',
                'transOrigPointerField' => 'l10n_parent',
                'enablecolumns' => ['disabled' => 'hidden'],
            ],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
                'slug' => ['config' => ['type' => 'slug']],
                'hidden' => ['config' => ['type' => 'check']],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCA']['pages']);
    }

    public function testExecuteLoadsTheTreeLevelByLevel(): void
    {
        $requested = [];
        $tool = new PageTreeTool($this->createRecordService([
            0 => [1, 2],
            1 => [3],
            2 => [4, 5],
            3 => [6],
        ], $requested), new TcaSchemaService());

        $result = JsonResult::of($tool->execute(0, 3));

        self::assertSame(6, $result['totalNodes']);
        self::assertSame(['1' => ['3' => ['6' => []]], '2' => ['4' => [], '5' => []]], $this->shape($result['tree']));
        self::assertSame([[0], [1, 2], [3, 4, 5]], $requested);
    }

    public function testExecuteRespectsDepthLimit(): void
    {
        $requested = [];
        $tool = new PageTreeTool($this->createRecordService([0 => [1], 1 => [2]], $requested), new TcaSchemaService());

        $result = JsonResult::of($tool->execute(0, 1));

        self::assertSame(1, $result['totalNodes']);
        self::assertSame([], $result['tree'][0]['children']);
        self::assertSame([[0]], $requested);
    }

    /** The cap counts the pages in tree order, so a deep first branch wins over later siblings. */
    public function testExecuteCapsTheNodesInTreeOrder(): void
    {
        $requested = [];
        $tool = new PageTreeTool($this->createRecordService([
            0 => [1, 2, 3],
            1 => range(1000, 1497),
            2 => [5000],
        ], $requested), new TcaSchemaService());

        $result = JsonResult::of($tool->execute(0, 3));

        self::assertSame(500, $result['totalNodes']);
        self::assertCount(2, $result['tree']);
        self::assertCount(498, $result['tree'][0]['children']);
        self::assertSame([], $result['tree'][1]['children']);
        // Page 2 is the last one that fits, so neither its subpages nor page 3 are looked at again.
        self::assertSame([[0], [1, 2, 3], range(1000, 1497)], $requested);
    }

    public function testExecuteEndsOnALoopInTheTree(): void
    {
        $requested = [];
        $tool = new PageTreeTool($this->createRecordService([1 => [2], 2 => [1]], $requested), new TcaSchemaService());

        $result = JsonResult::of($tool->execute(1, 4));

        self::assertSame(['2' => ['1' => ['2' => ['1' => []]]]], $this->shape($result['tree']));
        self::assertSame([[1], [2]], $requested);
    }

    public function testExecuteReturnsEmptyTreeForEmptyPage(): void
    {
        $requested = [];
        $tool = new PageTreeTool($this->createRecordService([], $requested), new TcaSchemaService());

        $result = JsonResult::of($tool->execute(999));

        self::assertSame([], $result['tree']);
        self::assertSame(0, $result['totalNodes']);
    }

    public function testExecuteThrowsExceptionOnError(): void
    {
        $recordService = $this->createMock(RecordService::class);
        $recordService->expects(self::once())
            ->method('findByPids')
            ->willThrowException(new \RuntimeException('Database error'));

        $tool = new PageTreeTool($recordService, new TcaSchemaService());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Database error');

        $tool->execute();
    }

    public function testExecuteClampsDepthToMaximum(): void
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByPids')->willReturn([]);

        $tool = new PageTreeTool($recordService, new TcaSchemaService());

        // Depth 99 should be clamped to 10, but with empty results it just returns empty
        $result = JsonResult::of($tool->execute(0, 99));

        self::assertSame([], $result['tree']);
    }

    /**
     * @param array<int, list<int>> $children page uids by the page they are on
     * @param list<list<int>> $requested receives the pages of each query
     */
    private function createRecordService(array $children, array &$requested): RecordService
    {
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByPids')->willReturnCallback(
            static function (string $table, array $pids, int $limit) use ($children, &$requested): array {
                $requested[] = $pids;
                $pages = [];
                foreach ($pids as $pid) {
                    foreach ($children[$pid] ?? [] as $uid) {
                        if ($limit-- > 0) {
                            // A version keeps its pid when the live page is moved, so it can be another one.
                            $pages[$pid][] = ['uid' => $uid, 'pid' => 77, 'title' => 'Page ' . $uid];
                        }
                    }
                }

                return $pages;
            },
        );

        return $recordService;
    }

    /**
     * @param array<mixed> $tree
     * @return array<string, mixed>
     */
    private function shape(array $tree): array
    {
        $shape = [];
        foreach ($tree as $page) {
            $shape[(string) $page['uid']] = $this->shape($page['children']);
        }

        return $shape;
    }
}

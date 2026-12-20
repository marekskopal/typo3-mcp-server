<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Tool\Log;

use MarekSkopal\MsMcpServer\Service\LogFilter;
use MarekSkopal\MsMcpServer\Service\LogMessageFormatter;
use MarekSkopal\MsMcpServer\Service\LogService;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Tests\Unit\Support\JsonResult;
use MarekSkopal\MsMcpServer\Tool\Log\LogListTool;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LogListTool::class)]
final class LogListToolTest extends TestCase
{
    public function testReturnsFormattedEntriesForAdmin(): void
    {
        $logService = $this->createMock(LogService::class);
        $logService->expects(self::once())
            ->method('search')
            ->with(new LogFilter(), 50, 0)
            ->willReturn([
                'records' => [
                    [
                        'uid' => 9,
                        'tstamp' => 1700000000,
                        'userid' => 1,
                        'type' => 1,
                        'action' => 2,
                        'error' => 0,
                        'level' => 'info',
                        'channel' => 'default',
                        'details' => 'Record "{title}" ({table}:{uid}) was updated',
                        'log_data' => '{"title":"Home","table":"pages","uid":1}',
                        'tablename' => 'pages',
                        'recuid' => 1,
                        'recpid' => 0,
                        'event_pid' => 0,
                        'workspace' => 0,
                        'IP' => '10.0.0.1',
                    ],
                    [
                        'uid' => 8,
                        'tstamp' => 1690000000,
                        'userid' => 99,
                        'type' => 77,
                        'details' => 'Something',
                        'log_data' => '',
                    ],
                ],
                'total' => 2,
            ]);
        $logService->expects(self::once())->method('findUsernames')->with([1, 99])->willReturn([1 => 'admin']);

        $result = $this->createTool($logService)->execute();

        self::assertSame(2, $result->total);
        $payload = JsonResult::of($result);
        self::assertSame(
            [
                'uid' => 9,
                'tstamp' => 1700000000,
                'userId' => 1,
                'username' => 'admin',
                'type' => 1,
                'typeName' => 'database',
                'action' => 2,
                'error' => 0,
                'level' => 'info',
                'channel' => 'default',
                'message' => 'Record "Home" (pages:1) was updated',
                'details' => 'Record "{title}" ({table}:{uid}) was updated',
                'data' => ['title' => 'Home', 'table' => 'pages', 'uid' => 1],
                'tableName' => 'pages',
                'recordUid' => 1,
                'recordPid' => 0,
                'eventPid' => 0,
                'workspace' => 0,
                'ip' => '10.0.0.1',
                'component' => '',
                'requestId' => '',
            ],
            $payload['records'][0] ?? null,
        );

        $second = $result->records[1];
        self::assertNull($second->username);
        self::assertSame('unknown', $second->typeName);
        self::assertNull($second->data);
        self::assertSame('Something', $second->message);
    }

    public function testFormatsPsr3DatabaseWriterEntries(): void
    {
        $logService = $this->createStub(LogService::class);
        $logService->method('search')->willReturn([
            'records' => [
                [
                    'uid' => 5,
                    'tstamp' => 1700000000,
                    'type' => 0,
                    'level' => 'error',
                    'details' => '',
                    'log_data' => '',
                    'message' => 'Request to {url} failed at 100% load',
                    'data' => '{"url":"https:\\/\\/example.com\\/a","exception":"RuntimeException: boom"}',
                    'component' => 'TYPO3.CMS.Core.Http.Client',
                    'request_id' => 'abc123',
                ],
            ],
            'total' => 1,
        ]);
        $logService->method('findUsernames')->willReturn([]);

        $entry = $this->createTool($logService)->execute()->records[0];

        self::assertSame('Request to https://example.com/a failed at 100% load', $entry->message);
        self::assertSame('Request to {url} failed at 100% load', $entry->details);
        self::assertSame(['url' => 'https://example.com/a', 'exception' => 'RuntimeException: boom'], $entry->data);
        self::assertSame('logger', $entry->typeName);
        self::assertSame('TYPO3.CMS.Core.Http.Client', $entry->component);
        self::assertSame('abc123', $entry->requestId);
    }

    public function testLoggerTypeFiltersOnZero(): void
    {
        $logService = $this->createMock(LogService::class);
        $logService->expects(self::once())
            ->method('search')
            ->with(new LogFilter(type: 0), 50, 0)
            ->willReturn(['records' => [], 'total' => 0]);
        $logService->method('findUsernames')->willReturn([]);

        $this->createTool($logService)->execute(type: 'logger');
    }

    public function testPassesFiltersThrough(): void
    {
        $logService = $this->createMock(LogService::class);
        $logService->expects(self::once())
            ->method('search')
            ->with(
                new LogFilter(
                    userId: 3,
                    type: 255,
                    errorsOnly: true,
                    level: 'warning',
                    channel: 'default',
                    tableName: 'pages',
                    recordUid: 7,
                    since: 100,
                    until: 200,
                    search: 'failed',
                ),
                10,
                20,
            )
            ->willReturn(['records' => [], 'total' => 0]);
        $logService->method('findUsernames')->willReturn([]);

        $result = $this->createTool($logService)->execute(
            userId: 3,
            type: ' Login ',
            errorsOnly: true,
            level: 'WARNING',
            channel: 'default',
            tableName: 'pages',
            recordUid: 7,
            since: 100,
            until: 200,
            search: ' failed ',
            limit: 10,
            offset: 20,
        );

        self::assertSame(['records' => [], 'total' => 0], JsonResult::of($result));
    }

    public function testThrowsForNonAdmin(): void
    {
        $logService = $this->createMock(LogService::class);
        $logService->expects(self::never())->method('search');

        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('isAdmin')->willReturn(false);

        $tool = new LogListTool($logService, new LogMessageFormatter(), $permissionService);

        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Admin access required');
        $tool->execute();
    }

    public function testRejectsUnknownType(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Unknown log type "nope". Supported types: logger, database, file');
        $this->createTool($this->createStub(LogService::class))->execute(type: 'nope');
    }

    public function testRejectsUnknownLevel(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Unknown log level "fatal"');
        $this->createTool($this->createStub(LogService::class))->execute(level: 'fatal');
    }

    public function testRejectsInvertedTimeRange(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('"since" (200) is after "until" (100).');
        $this->createTool($this->createStub(LogService::class))->execute(since: 200, until: 100);
    }

    private function createTool(LogService $logService): LogListTool
    {
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('isAdmin')->willReturn(true);

        return new LogListTool($logService, new LogMessageFormatter(), $permissionService);
    }
}

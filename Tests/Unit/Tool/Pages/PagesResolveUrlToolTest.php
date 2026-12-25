<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\PageUrlResolver;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use MarekSkopal\MsMcpServer\Tests\Unit\Support\JsonResult;
use MarekSkopal\MsMcpServer\Tool\Pages\PagesResolveUrlTool;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PagesResolveUrlTool::class)]
final class PagesResolveUrlToolTest extends TestCase
{
    public function testNoMatchIsAnEmptyList(): void
    {
        $resolver = $this->createStub(PageUrlResolver::class);
        $resolver->method('resolve')->willReturn([]);
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(true);

        $result = (new PagesResolveUrlTool($resolver, $permissionService))->execute('https://a.example/x');

        self::assertSame(['url' => 'https://a.example/x', 'pages' => []], JsonResult::of($result));
    }

    public function testWithoutAccessToPagesNothingIsLookedUp(): void
    {
        $resolver = $this->createMock(PageUrlResolver::class);
        $resolver->expects(self::never())->method('resolve');
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('canSelectTable')->willReturn(false);

        $this->expectException(ToolCallException::class);

        (new PagesResolveUrlTool($resolver, $permissionService))->execute('https://a.example/x');
    }
}

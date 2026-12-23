<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Authentication;

use MarekSkopal\MsMcpServer\Authentication\BackendAccessDeniedException;
use MarekSkopal\MsMcpServer\Authentication\BackendAccessGuard;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Backend\Authentication\BackendLocker;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

#[CoversClass(BackendAccessGuard::class)]
#[CoversClass(BackendAccessDeniedException::class)]
final class BackendAccessGuardTest extends TestCase
{
    private mixed $originalConfiguration;

    protected function setUp(): void
    {
        $this->originalConfiguration = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = $this->originalConfiguration;
    }

    #[DataProvider('httpProvider')]
    public function testHttpAccess(int|string|null $adminOnly, bool $locked, bool $isAdmin, ?int $expectedStatus): void
    {
        $GLOBALS['TYPO3_CONF_VARS'] = ['BE' => ['adminOnly' => $adminOnly]];
        $backendUser = $this->createStub(BackendUserAuthentication::class);
        $backendUser->method('isAdmin')->willReturn($isAdmin);

        self::assertSame(
            $expectedStatus,
            $this->statusOf(fn () => $this->createGuard($locked)->assertHttpAccess($backendUser)),
        );
    }

    /** @return iterable<string, array{int|string|null, bool, bool, int|null}> */
    public static function httpProvider(): iterable
    {
        yield 'open, editor' => [0, false, false, null];
        yield 'not configured, editor' => [null, false, false, null];
        yield 'admins only, editor' => [1, false, false, 403];
        yield 'admins only, admin' => [1, false, true, null];
        yield 'admins and CLI, editor' => ['2', false, false, 403];
        yield 'admins and CLI, admin' => ['2', false, true, null];
        yield 'shutdown, admin' => [-1, false, true, 503];
        yield 'lock file, editor' => [0, true, false, 503];
        yield 'lock file, admin' => [0, true, true, 503];
    }

    private function createGuard(bool $locked): BackendAccessGuard
    {
        $backendLocker = $this->createStub(BackendLocker::class);
        $backendLocker->method('isLocked')->willReturn($locked);

        return new BackendAccessGuard($backendLocker);
    }

    /** @param \Closure(): void $check */
    private function statusOf(\Closure $check): ?int
    {
        try {
            $check();
        } catch (BackendAccessDeniedException $e) {
            return $e->httpStatus;
        }

        return null;
    }
}

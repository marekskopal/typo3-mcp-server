<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Authentication;

use TYPO3\CMS\Backend\Authentication\BackendLocker;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Applies the installation-wide backend restrictions to MCP requests over HTTP: `[BE][adminOnly]` and the
 * `LOCK_BACKEND` file (`backend:lock`).
 *
 * Core checks both in the backend's middleware stack and in its login, neither of which an MCP request
 * passes, so an editor's token kept working while the backend was closed to editors.
 *
 * stdio needs no check: core refuses every CLI command unless `adminOnly` is `0` or `2`, and the lock file
 * concerns access by browser only.
 *
 * `[BE][IPmaskList]` is deliberately not applied: it describes where browsers may come from, while an
 * MCP client may run on its vendor's servers.
 */
readonly class BackendAccessGuard
{
    public function __construct(private BackendLocker $backendLocker)
    {
    }

    public function assertHttpAccess(BackendUserAuthentication $backendUser): void
    {
        $adminOnly = $this->getAdminOnly();

        if ($adminOnly < 0 || $this->backendLocker->isLocked()) {
            throw new BackendAccessDeniedException('The TYPO3 backend is locked for maintenance', 503);
        }

        if ($adminOnly !== 0 && !$backendUser->isAdmin()) {
            throw new BackendAccessDeniedException('The TYPO3 backend is currently restricted to administrators', 403);
        }
    }

    private function getAdminOnly(): int
    {
        /** @var array{BE?: array{adminOnly?: int|string|bool|null}} $configuration */
        $configuration = $GLOBALS['TYPO3_CONF_VARS'] ?? [];

        return (int) ($configuration['BE']['adminOnly'] ?? 0);
    }
}

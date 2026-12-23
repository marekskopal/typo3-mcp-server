<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Command;

use Doctrine\DBAL\ParameterType;
use MarekSkopal\MsMcpServer\OAuth\RateLimitService;
use MarekSkopal\MsMcpServer\Repository\McpSessionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;

#[AsCommand(name: 'mcp:cleanup', description: 'Remove expired and revoked OAuth authorizations and stale MCP sessions')]
class CleanupExpiredTokensCommand extends Command
{
    private const string AUTHORIZATION_TABLE = 'tx_msmcpserver_oauth_authorization';

    private const string CLIENT_TABLE = 'tx_msmcpserver_oauth_client';

    private const int DEFAULT_SESSION_LIFETIME = 86400;

    private const int DEFAULT_ACCESS_TOKEN_LIFETIME = 3600;

    /** Purge dynamically-registered clients that never obtained an authorization after this age. */
    private const int UNUSED_CLIENT_LIFETIME = 2592000;

    private readonly int $sessionLifetime;

    private readonly int $accessTokenLifetime;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly RateLimitService $rateLimitService,
        private readonly McpSessionRepository $sessionRepository,
        ExtensionConfiguration $extensionConfiguration,
    ) {
        parent::__construct();

        $config = $extensionConfiguration->get('ms_mcp_server');
        $sessionLifetime = is_array($config) ? ($config['sessionLifetime'] ?? null) : null;
        $resolved = is_numeric($sessionLifetime) ? (int) $sessionLifetime : self::DEFAULT_SESSION_LIFETIME;
        $this->sessionLifetime = $resolved > 0 ? $resolved : self::DEFAULT_SESSION_LIFETIME;

        $accessTokenLifetime = is_array($config) ? ($config['accessTokenLifetime'] ?? null) : null;
        $this->accessTokenLifetime = is_numeric($accessTokenLifetime)
            ? max(0, (int) $accessTokenLifetime)
            : self::DEFAULT_ACCESS_TOKEN_LIFETIME;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $deletedAuthorizations = $this->deleteExpiredAuthorizations();
        $io->writeln(sprintf('Deleted %d expired/revoked OAuth authorizations.', $deletedAuthorizations));

        $deletedClients = $this->deleteUnusedClients();
        $io->writeln(sprintf('Deleted %d unused OAuth clients.', $deletedClients));

        $deletedSessions = $this->sessionRepository->deleteExpired(time() - $this->sessionLifetime);
        $io->writeln(sprintf('Deleted %d stale MCP sessions.', $deletedSessions));

        $deletedRateLimits = $this->rateLimitService->deleteExpiredEntries();
        $io->writeln(sprintf('Deleted %d expired rate limit entries.', $deletedRateLimits));

        $io->success('Cleanup completed.');

        return Command::SUCCESS;
    }

    /**
     * A revoked row stays until its token family has expired, and with it the last access token issued for it. AuthorizationService::refreshToken() recognises
     * a stolen token by finding the row of one that was already rotated; without the row the token is merely
     * unknown, and the family of whoever rotated it stays active. The family can outlive the refresh token of
     * a single row, because every rotation issues one with a new lifetime. Rows that never held a token (used
     * authorization codes) have no expiry and go at once.
     */
    private function deleteExpiredAuthorizations(): int
    {
        $connection = $this->connectionPool->getConnectionForTable(self::AUTHORIZATION_TABLE);
        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();

        $now = time();

        return (int) $queryBuilder
            ->delete(self::AUTHORIZATION_TABLE)
            ->where(
                $queryBuilder->expr()->or(
                    // Revoked records whose token family has expired; rows from before the family lifetime
                    // was introduced have none and count by their own refresh token
                    $queryBuilder->expr()->and(
                        $queryBuilder->expr()->eq('revoked', $queryBuilder->createNamedParameter(1, ParameterType::INTEGER)),
                        $queryBuilder->expr()->lt(
                            'family_expires',
                            $queryBuilder->createNamedParameter($now - $this->accessTokenLifetime, ParameterType::INTEGER),
                        ),
                        $queryBuilder->expr()->or(
                            $queryBuilder->expr()->gt(
                                'family_expires',
                                $queryBuilder->createNamedParameter(0, ParameterType::INTEGER),
                            ),
                            $queryBuilder->expr()->lt(
                                'refresh_token_expires',
                                $queryBuilder->createNamedParameter($now, ParameterType::INTEGER),
                            ),
                        ),
                    ),
                    // Expired authorization codes (not yet exchanged)
                    $queryBuilder->expr()->and(
                        $queryBuilder->expr()->neq('authorization_code_hash', $queryBuilder->createNamedParameter('')),
                        $queryBuilder->expr()->gt(
                            'code_expires',
                            $queryBuilder->createNamedParameter(0, ParameterType::INTEGER),
                        ),
                        $queryBuilder->expr()->lt(
                            'code_expires',
                            $queryBuilder->createNamedParameter($now, ParameterType::INTEGER),
                        ),
                    ),
                    // Expired refresh tokens that were never rotated (access token already expired too)
                    $queryBuilder->expr()->and(
                        $queryBuilder->expr()->eq('revoked', $queryBuilder->createNamedParameter(0, ParameterType::INTEGER)),
                        $queryBuilder->expr()->gt(
                            'refresh_token_expires',
                            $queryBuilder->createNamedParameter(0, ParameterType::INTEGER),
                        ),
                        $queryBuilder->expr()->lt(
                            'refresh_token_expires',
                            $queryBuilder->createNamedParameter($now, ParameterType::INTEGER),
                        ),
                    ),
                ),
            )
            ->executeStatement();
    }

    /**
     * Purge dynamically-registered clients that are older than UNUSED_CLIENT_LIFETIME and have no
     * authorization rows. Registration is unauthenticated, so without this these rows accumulate
     * indefinitely. Runs after deleteExpiredAuthorizations(), so clients whose authorizations have
     * all expired are treated as unused too. Clients created by an admin in the backend module
     * (dynamically_registered = 0) are never purged — their client_id is configured in external
     * MCP clients and cannot be recovered once deleted.
     */
    private function deleteUnusedClients(): int
    {
        $connection = $this->connectionPool->getConnectionForTable(self::CLIENT_TABLE);

        $subQuery = $connection->createQueryBuilder();
        $subQuery->getRestrictions()->removeAll();
        $subQuery->select('client_id')->from(self::AUTHORIZATION_TABLE);

        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->getRestrictions()->removeAll();

        return (int) $queryBuilder
            ->delete(self::CLIENT_TABLE)
            ->where(
                $queryBuilder->expr()->eq(
                    'dynamically_registered',
                    $queryBuilder->createNamedParameter(1, ParameterType::INTEGER),
                ),
                $queryBuilder->expr()->lt(
                    'crdate',
                    $queryBuilder->createNamedParameter(time() - self::UNUSED_CLIENT_LIFETIME, ParameterType::INTEGER),
                ),
                $queryBuilder->expr()->notIn('client_id', $subQuery->getSQL()),
            )
            ->executeStatement();
    }
}

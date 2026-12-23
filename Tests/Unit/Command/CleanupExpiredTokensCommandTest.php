<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Command;

use MarekSkopal\MsMcpServer\Command\CleanupExpiredTokensCommand;
use MarekSkopal\MsMcpServer\OAuth\RateLimitService;
use MarekSkopal\MsMcpServer\Repository\McpSessionRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\CompositeExpression;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;

#[CoversClass(CleanupExpiredTokensCommand::class)]
final class CleanupExpiredTokensCommandTest extends TestCase
{
    protected function setUp(): void
    {
        Environment::initialize(
            new ApplicationContext('Testing'),
            true,
            true,
            '/tmp/typo3-test',
            '/tmp/typo3-test/public',
            '/tmp/typo3-test/var',
            '/tmp/typo3-test/config',
            '/tmp/typo3-test/index.php',
            'UNIX',
        );
    }

    public function testExecuteDeletesExpiredAuthorizations(): void
    {
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $restrictions->method('removeAll')->willReturn($restrictions);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('delete')->willReturn($queryBuilder);
        $queryBuilder->method('where')->willReturn($queryBuilder);
        $queryBuilder->method('select')->willReturn($queryBuilder);
        $queryBuilder->method('from')->willReturn($queryBuilder);
        $queryBuilder->method('getSQL')->willReturn('SELECT client_id FROM tx_msmcpserver_oauth_authorization');
        $queryBuilder->method('executeStatement')->willReturn(5);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn(':param');

        $connection = $this->createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $rateLimitService = $this->createStub(RateLimitService::class);
        $rateLimitService->method('deleteExpiredEntries')->willReturn(3);

        $sessionRepository = $this->createMock(McpSessionRepository::class);
        $sessionRepository->expects(self::once())
            ->method('deleteExpired')
            ->with(self::isInt())
            ->willReturn(7);

        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['sessionLifetime' => 86400]);

        $command = new CleanupExpiredTokensCommand(
            $connectionPool,
            $rateLimitService,
            $sessionRepository,
            $extensionConfiguration,
        );

        $input = new ArrayInput([]);
        $output = new BufferedOutput();

        $exitCode = $command->run($input, $output);

        $outputText = $output->fetch();
        self::assertSame(0, $exitCode);
        self::assertStringContainsString('5 expired/revoked OAuth authorizations', $outputText);
        self::assertStringContainsString('5 unused OAuth clients', $outputText);
        self::assertStringContainsString('7 stale MCP sessions', $outputText);
        self::assertStringContainsString('3 expired rate limit entries', $outputText);
    }

    /** The row of a rotated token is what lets a refresh recognise that the token is used a second time. */
    public function testRevokedAuthorizationsAreKeptUntilTheirFamilyExpires(): void
    {
        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        foreach (['eq' => '=', 'neq' => '!=', 'lt' => '<', 'gt' => '>'] as $method => $operator) {
            $expressionBuilder->method($method)->willReturnCallback(
                static fn (string $field, string $value): string => $field . ' ' . $operator . ' ' . $value,
            );
        }
        $expressionBuilder->method('and')->willReturnCallback(
            static fn (string|CompositeExpression ...$parts): CompositeExpression => CompositeExpression::and(...$parts),
        );
        $expressionBuilder->method('or')->willReturnCallback(
            static fn (string|CompositeExpression ...$parts): CompositeExpression => CompositeExpression::or(...$parts),
        );

        $conditions = [];
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));
        $queryBuilder->method('delete')->willReturn($queryBuilder);
        $queryBuilder->method('select')->willReturn($queryBuilder);
        $queryBuilder->method('from')->willReturn($queryBuilder);
        $queryBuilder->method('where')->willReturnCallback(
            static function (string|CompositeExpression ...$parts) use ($queryBuilder, &$conditions): QueryBuilder {
                $conditions[] = implode(' AND ', array_map(strval(...), $parts));

                return $queryBuilder;
            },
        );
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturnCallback(
            static fn (int|string $value): string => match (true) {
                !is_int($value) || $value <= 1 => "'" . $value . "'",
                $value > time() - 1800 => 'now',
                default => 'now-accessTokenLifetime',
            },
        );

        $connection = $this->createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);
        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        (new CleanupExpiredTokensCommand(
            $connectionPool,
            $this->createStub(RateLimitService::class),
            $this->createStub(McpSessionRepository::class),
            $this->createStub(ExtensionConfiguration::class),
        ))->run(new ArrayInput([]), new BufferedOutput());

        $authorizations = str_replace(['(', ')'], '', $conditions[0] ?? '');
        self::assertStringContainsString(
            "revoked = '1' AND family_expires < now-accessTokenLifetime AND family_expires > '0' OR refresh_token_expires < now",
            $authorizations,
        );
        self::assertStringContainsString(
            "revoked = '0' AND refresh_token_expires > '0' AND refresh_token_expires < now",
            $authorizations,
        );
    }

    public function testClientPurgeOnlyTargetsDynamicallyRegisteredClients(): void
    {
        $eqFields = [];

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $expressionBuilder->method('eq')
            ->willReturnCallback(static function (string $field, mixed $value) use (&$eqFields): string {
                $eqFields[] = $field;

                return $field . ' = ' . $value;
            });

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $restrictions->method('removeAll')->willReturn($restrictions);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);
        $queryBuilder->method('delete')->willReturn($queryBuilder);
        $queryBuilder->method('where')->willReturn($queryBuilder);
        $queryBuilder->method('select')->willReturn($queryBuilder);
        $queryBuilder->method('from')->willReturn($queryBuilder);
        $queryBuilder->method('getSQL')->willReturn('SELECT client_id FROM tx_msmcpserver_oauth_authorization');
        $queryBuilder->method('executeStatement')->willReturn(0);
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn(':param');

        $connection = $this->createStub(Connection::class);
        $connection->method('createQueryBuilder')->willReturn($queryBuilder);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $rateLimitService = $this->createStub(RateLimitService::class);
        $sessionRepository = $this->createStub(McpSessionRepository::class);
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);

        $command = new CleanupExpiredTokensCommand(
            $connectionPool,
            $rateLimitService,
            $sessionRepository,
            $extensionConfiguration,
        );

        $command->run(new ArrayInput([]), new BufferedOutput());

        // Admin-created clients must never be purged: the delete has to be scoped to rows
        // flagged as dynamically registered (unauthenticated RFC 7591 registrations).
        self::assertContains('dynamically_registered', $eqFields);
    }
}

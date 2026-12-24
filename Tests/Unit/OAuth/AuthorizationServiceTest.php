<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\OAuth;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\OAuth\AuthorizationService;
use MarekSkopal\MsMcpServer\OAuth\ClientRepository;
use MarekSkopal\MsMcpServer\OAuth\PkceVerifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;

#[CoversClass(AuthorizationService::class)]
final class AuthorizationServiceTest extends TestCase
{
    public function testValidateAccessTokenReturnsBeUserUid(): void
    {
        $accessToken = 'valid-access-token';

        $row = [
            'be_user' => 42,
            'access_token_expires' => time() + 3600,
            'revoked' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($row);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        self::assertSame(42, $service->validateAccessToken($accessToken));
    }

    public function testValidateAccessTokenThrowsOnInvalidToken(): void
    {
        $connectionPool = $this->createConnectionPoolWithQueryResult(false);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100030);

        $service->validateAccessToken('invalid-token');
    }

    public function testValidateAccessTokenThrowsOnRevokedToken(): void
    {
        $row = [
            'be_user' => 42,
            'access_token_expires' => time() + 3600,
            'revoked' => 1,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($row);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100031);

        $service->validateAccessToken('some-token');
    }

    public function testValidateAccessTokenThrowsOnExpiredToken(): void
    {
        $row = [
            'be_user' => 42,
            'access_token_expires' => time() - 100,
            'revoked' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($row);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100032);

        $service->validateAccessToken('some-token');
    }

    public function testRefreshTokenThrowsOnInvalidToken(): void
    {
        $connectionPool = $this->createConnectionPoolWithQueryResult(false);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100020);

        $service->refreshToken('invalid-refresh-token', 'client-123');
    }

    public function testRefreshTokenThrowsOnRevokedToken(): void
    {
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'revoked' => 1,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($row);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100021);

        $service->refreshToken('some-refresh-token', 'client-123');
    }

    public function testRefreshTokenReuseRevokesEntireFamily(): void
    {
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'revoked' => 1,
        ];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))
            ->method('update')
            ->with('tx_msmcpserver_oauth_authorization', ['revoked' => 1], ['token_family' => 'fam-1']);

        $connectionPool = $this->createConnectionPoolWithQueryAndConnection($row, $connection);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100021);

        $service->refreshToken('stolen-refresh-token', 'client-123');
    }

    public function testRefreshTokenThrowsOnExpiredToken(): void
    {
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'refresh_token_expires' => time() - 100,
            'revoked' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($row);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100022);

        $service->refreshToken('some-refresh-token', 'client-123');
    }

    public function testRefreshTokenThrowsOnClientIdMismatch(): void
    {
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'refresh_token_expires' => time() + 3600,
            'revoked' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($row);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100023);

        $service->refreshToken('some-refresh-token', 'wrong-client');
    }

    public function testRefreshTokenRotatesWhenConditionalUpdateSucceeds(): void
    {
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'family_expires' => time() + 86400,
            'revoked' => 0,
        ];

        // The atomic rotation UPDATE affects exactly one row (we won the race).
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('update')
            ->with('tx_msmcpserver_oauth_authorization', ['revoked' => 1], ['uid' => 1, 'revoked' => 0])
            ->willReturn(1);

        $connectionPool = $this->createConnectionPoolWithQueryAndConnection($row, $connection);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            $this->clientRepositoryFindingClient(),
            $this->createStub(ExtensionConfiguration::class),
        );

        $pair = $service->refreshToken('some-refresh-token', 'client-123');

        self::assertNotSame('', $pair->accessToken);
        self::assertNotSame('', $pair->refreshToken);
    }

    /** Such a grant would never end, and cleanup could not tell how long its rotated tokens matter. */
    public function testRefreshTokenGivesAGrantWithoutAnEndDateOne(): void
    {
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'family_expires' => 0,
            'revoked' => 0,
        ];

        $familyUpdate = null;
        $inserted = null;
        $connection = $this->createStub(Connection::class);
        $connection->method('update')->willReturnCallback(
            static function (string $table, array $data, array $criteria) use (&$familyUpdate): int {
                if ($criteria === ['token_family' => 'fam-1']) {
                    $familyUpdate = $data;
                }

                return 1;
            },
        );
        $connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$inserted): int {
            $inserted = $data;

            return 1;
        });

        $service = new AuthorizationService(
            $this->createConnectionPoolWithQueryAndConnection($row, $connection),
            new PkceVerifier(),
            $this->clientRepositoryFindingClient(),
            $this->createStub(ExtensionConfiguration::class),
        );
        $service->refreshToken('some-refresh-token', 'client-123');

        self::assertIsArray($inserted);
        self::assertEqualsWithDelta(time() + 7776000, $inserted['family_expires'], 5);
        self::assertSame(['family_expires' => $inserted['family_expires']], $familyUpdate);
    }

    /** The new pair is stored first, so a revocation in between cannot miss it; the loser withdraws it. */
    public function testRefreshTokenWithdrawsNewPairWhenTokenWasRevokedMeanwhile(): void
    {
        $calls = [];
        $service = $this->createServiceRecordingWrites([
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'family_expires' => time() + 86400,
            'revoked' => 0,
        ], $calls);

        try {
            $service->refreshToken('some-refresh-token', 'client-123');
            self::fail('A token revoked in the meantime must not be rotated');
        } catch (\RuntimeException $exception) {
            self::assertSame(1712100021, $exception->getCode());
        }

        self::assertSame('insert', $calls[0][0] ?? null);
        self::assertSame(['update', ['uid' => 1, 'revoked' => 0]], $calls[1] ?? null);
        self::assertSame('fam-1', $calls[0][1]['token_family'] ?? null);
        self::assertSame(['update', ['token_family' => 'fam-1']], $calls[2] ?? null);
    }

    /** Without a family, revoking the old token later could not reach the pair that replaced it. */
    public function testRefreshTokenPutsLegacyGrantIntoFamily(): void
    {
        $family = null;
        $inserted = null;
        $connection = $this->createStub(Connection::class);
        $connection->method('update')->willReturnCallback(
            static function (string $table, array $data, array $criteria) use (&$family): int {
                if ($criteria === ['uid' => 1]) {
                    $family = $data['token_family'] ?? null;
                }

                return 1;
            },
        );
        $connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$inserted): int {
            $inserted = $data;

            return 1;
        });

        $service = new AuthorizationService(
            $this->createConnectionPoolWithQueryAndConnection([
                'uid' => 1,
                'client_id' => 'client-123',
                'be_user' => 42,
                'token_family' => '',
                'refresh_token_expires' => time() + 3600,
                'family_expires' => 0,
                'revoked' => 0,
            ], $connection),
            new PkceVerifier(),
            $this->clientRepositoryFindingClient(),
            $this->createStub(ExtensionConfiguration::class),
        );
        $service->refreshToken('some-refresh-token', 'client-123');

        self::assertIsString($family);
        self::assertNotSame('', $family);
        self::assertIsArray($inserted);
        self::assertSame($family, $inserted['token_family']);
    }

    public function testRefreshTokenRevokesFamilyWhenClientNoLongerExists(): void
    {
        // The token itself is still valid, but its client has been deleted/disabled since the
        // grant was issued. The refresh must fail and the whole family must be revoked.
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'family_expires' => 0,
            'revoked' => 0,
        ];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))
            ->method('update')
            ->with('tx_msmcpserver_oauth_authorization', ['revoked' => 1], ['token_family' => 'fam-1']);

        $connectionPool = $this->createConnectionPoolWithQueryAndConnection($row, $connection);

        $clientRepository = $this->createStub(ClientRepository::class);
        $clientRepository->method('findByClientId')->willReturn(null);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            $clientRepository,
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100024);

        $service->refreshToken('some-refresh-token', 'client-123');
    }

    public function testRefreshTokenRevokesFamilyWhenGrantMaxLifetimeExceeded(): void
    {
        // The token is otherwise valid, but the grant's absolute lifetime (family_expires) has
        // passed. Rotation must not extend it: reject and revoke the whole family.
        $row = [
            'uid' => 1,
            'client_id' => 'client-123',
            'be_user' => 42,
            'token_family' => 'fam-1',
            'refresh_token_expires' => time() + 3600,
            'family_expires' => time() - 10,
            'revoked' => 0,
        ];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(2))
            ->method('update')
            ->with('tx_msmcpserver_oauth_authorization', ['revoked' => 1], ['token_family' => 'fam-1']);

        $connectionPool = $this->createConnectionPoolWithQueryAndConnection($row, $connection);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            $this->clientRepositoryFindingClient(),
            $this->createStub(ExtensionConfiguration::class),
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1712100025);

        $service->refreshToken('some-refresh-token', 'client-123');
    }

    public function testExchangeCodeIssuesTokenPairWhenConditionalUpdateSucceeds(): void
    {
        $verifier = str_repeat('a', 64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $row = [
            'uid' => 7,
            'client_id' => 'client-123',
            'be_user' => 42,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'redirect_uri' => 'https://app/cb',
            'code_expires' => time() + 60,
            'revoked' => 0,
        ];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('update')
            ->with(
                'tx_msmcpserver_oauth_authorization',
                ['authorization_code_hash' => '', 'revoked' => 1],
                ['uid' => 7, 'revoked' => 0],
            )
            ->willReturn(1);

        $connectionPool = $this->createConnectionPoolWithQueryAndConnection($row, $connection);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            $this->clientRepositoryFindingClient(),
            $this->createStub(ExtensionConfiguration::class),
        );

        $pair = $service->exchangeCode('some-code', $verifier, 'client-123', 'https://app/cb');

        self::assertNotSame('', $pair->accessToken);
        self::assertNotSame('', $pair->refreshToken);
    }

    /** Consumed by a parallel exchange, or revoked with the user's other authorizations. */
    public function testExchangeCodeWithdrawsNewPairWhenCodeIsGone(): void
    {
        $verifier = str_repeat('a', 64);
        $calls = [];
        $service = $this->createServiceRecordingWrites([
            'uid' => 7,
            'client_id' => 'client-123',
            'be_user' => 42,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'redirect_uri' => 'https://app/cb',
            'code_expires' => time() + 60,
            'revoked' => 0,
        ], $calls);

        try {
            $service->exchangeCode('some-code', $verifier, 'client-123', 'https://app/cb');
            self::fail('A code that is gone must not be exchanged');
        } catch (\RuntimeException $exception) {
            self::assertSame(1712100016, $exception->getCode());
        }

        self::assertSame('insert', $calls[0][0] ?? null);
        self::assertSame(['update', ['uid' => 7, 'revoked' => 0]], $calls[1] ?? null);
        self::assertSame(['update', ['token_family' => $calls[0][1]['token_family'] ?? null]], $calls[2] ?? null);
    }

    /** @param array<string, int|string> $criteria */
    #[TestWith(['fam-1', ['token_family' => 'fam-1']])]
    #[TestWith(['', ['uid' => 5]])]
    public function testRevokingEndsTheWholeGrant(string $family, array $criteria): void
    {
        $calls = [];
        $service = $this->createServiceRecordingWrites(['uid' => 5, 'token_family' => $family], $calls);

        $service->revokeToken('some-token');
        self::assertSame([['update', $criteria], ['update', $criteria]], $calls);

        $calls = [];
        $service->revokeByUid(5);
        self::assertSame([['update', $criteria], ['update', $criteria]], $calls);
    }

    /** The second pass finds rows PostgreSQL hides from the first one. */
    public function testRevokingByUserOrClientRunsTwice(): void
    {
        $calls = [];
        $service = $this->createServiceRecordingWrites([], $calls);

        $service->revokeByBackendUser(42);
        $service->revokeByClientId('client-123');

        self::assertSame([
            ['update', ['be_user' => 42]],
            ['update', ['be_user' => 42]],
            ['update', ['client_id' => 'client-123']],
            ['update', ['client_id' => 'client-123']],
        ], $calls);
    }

    public function testRevokeTokenDoesNothingForUnknownToken(): void
    {
        $connectionPool = $this->createConnectionPoolWithQueryResult(false);

        $service = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($this->createStub(ConnectionPool::class)),
            $this->createStub(ExtensionConfiguration::class),
        );

        $service->revokeToken('unknown-token');

        // No exception thrown = success (RFC 7009: always return OK for unknown tokens)
        self::assertTrue(true);
    }

    /**
     * A client stub with the real `restrictsToAnotherUser()` semantics, so the tests exercise the
     * service's decision rather than a canned boolean.
     */
    /**
     * A service whose conditional `revoked = 0` update always finds the row revoked already.
     *
     * @param array<string, int|string> $row
     * @param list<array{string, array<string, mixed>}> $calls the inserted row or the update criteria, in order
     */
    private function createServiceRecordingWrites(array $row, array &$calls): AuthorizationService
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$calls): int {
            /** @var array<string, mixed> $data */
            $calls[] = ['insert', $data];

            return 1;
        });
        $connection->method('update')->willReturnCallback(
            static function (string $table, array $data, array $criteria) use (&$calls): int {
                self::assertSame(1, $data['revoked'] ?? null);
                /** @var array<string, mixed> $criteria */
                $calls[] = ['update', $criteria];

                return array_key_exists('revoked', $criteria) ? 0 : 1;
            },
        );

        return new AuthorizationService(
            $this->createConnectionPoolWithQueryAndConnection($row, $connection),
            new PkceVerifier(),
            $this->clientRepositoryFindingClient(),
            $this->createStub(ExtensionConfiguration::class),
        );
    }

    private function clientRepositoryFindingClient(int $boundToBeUser = 42): ClientRepository
    {
        $clientRepository = $this->createStub(ClientRepository::class);
        $clientRepository->method('findByClientId')->willReturn([
            'uid' => 1,
            'client_id' => 'client-123',
            'client_name' => 'Test Client',
            'redirect_uris' => '["https://app/cb"]',
            'be_user' => $boundToBeUser,
        ]);
        $clientRepository->method('restrictsToAnotherUser')->willReturnCallback(
            static fn (array $client, int $beUserUid): bool => (int) $client['be_user'] > 0 && (int) $client['be_user'] !== $beUserUid,
        );

        return $clientRepository;
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function createConnectionPoolWithQueryResult(array|false $row): ConnectionPool
    {
        return $this->createConnectionPoolWithQueryAndConnection($row, $this->createStub(Connection::class));
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function createConnectionPoolWithQueryAndConnection(array|false $row, Connection $connection): ConnectionPool
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);

        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'dummy'");
        $queryBuilder->method('executeQuery')->willReturn($result);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        return $connectionPool;
    }
}

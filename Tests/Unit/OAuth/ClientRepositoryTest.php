<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\OAuth;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\OAuth\ClientRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;

use const JSON_THROW_ON_ERROR;

#[CoversClass(ClientRepository::class)]
final class ClientRepositoryTest extends TestCase
{
    public function testFindByClientIdReturnsClientWhenFound(): void
    {
        $expectedClient = [
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => '["http://example.com/callback"]',
            'be_user' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($expectedClient);

        $repository = new ClientRepository($connectionPool);
        $client = $repository->findByClientId('test-client-id');

        self::assertSame($expectedClient, $client);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: int, 2: bool}> */
    public static function restrictsToAnotherUserProvider(): iterable
    {
        yield 'unbound client (0) admits anyone' => [['be_user' => 0], 42, false];
        yield 'bound to the same user' => [['be_user' => 42], 42, false];
        yield 'bound to a different user' => [['be_user' => 7], 42, true];
        yield 'bound to a different user, DB returns a string' => [['be_user' => '7'], 42, true];
        yield 'legacy row without the column admits anyone' => [[], 42, false];
    }

    #[DataProvider('restrictsToAnotherUserProvider')]
    public function testRestrictsToAnotherUser(array $client, int $beUserUid, bool $expected): void
    {
        $repository = new ClientRepository($this->createStub(ConnectionPool::class));

        self::assertSame($expected, $repository->restrictsToAnotherUser($client, $beUserUid));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function normalizeClientNameProvider(): iterable
    {
        yield 'plain name untouched' => ['Claude Desktop', 'Claude Desktop'];
        yield 'bidi override and zero-width space stripped' => ["\u{202E}Claude\u{200B} Desktop", 'Claude Desktop'];
        yield 'control characters stripped' => ["Claude\x00\x1F Desktop", 'Claude Desktop'];
        yield 'whitespace collapsed and trimmed' => ["  Claude \t\n  Desktop  ", 'Claude Desktop'];
        yield 'nothing displayable left' => ["\u{200B}\u{200D}   ", ''];
        yield 'capped at the column width' => [str_repeat('a', 300), str_repeat('a', 255)];
        yield 'invalid UTF-8 rejected to empty' => ["\xC3\x28", ''];
    }

    #[DataProvider('normalizeClientNameProvider')]
    public function testNormalizeClientName(string $input, string $expected): void
    {
        self::assertSame($expected, ClientRepository::normalizeClientName($input));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: bool}> */
    public static function isSelfRegisteredProvider(): iterable
    {
        yield 'registered through RFC 7591' => [['dynamically_registered' => 1], true];
        yield 'DB returns a string' => [['dynamically_registered' => '1'], true];
        yield 'created by an administrator' => [['dynamically_registered' => 0], false];
        yield 'legacy row without the column' => [[], false];
    }

    #[DataProvider('isSelfRegisteredProvider')]
    public function testIsSelfRegistered(array $client, bool $expected): void
    {
        $repository = new ClientRepository($this->createStub(ConnectionPool::class));

        self::assertSame($expected, $repository->isSelfRegistered($client));
    }

    public function testFindByClientIdReturnsNullWhenNotFound(): void
    {
        $connectionPool = $this->createConnectionPoolWithQueryResult(false);

        $repository = new ClientRepository($connectionPool);
        $client = $repository->findByClientId('nonexistent-client');

        self::assertNull($client);
    }

    public function testValidateRedirectUriReturnsTrueForExactMatch(): void
    {
        $client = [
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => json_encode(['https://example.com/callback'], JSON_THROW_ON_ERROR),
            'be_user' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($client);

        $repository = new ClientRepository($connectionPool);

        self::assertTrue($repository->validateRedirectUri('test-client-id', 'https://example.com/callback'));
    }

    public function testValidateRedirectUriReturnsTrueForLocalhostDifferentPort(): void
    {
        $client = [
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => json_encode(['http://localhost:3000/callback'], JSON_THROW_ON_ERROR),
            'be_user' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($client);

        $repository = new ClientRepository($connectionPool);

        self::assertTrue($repository->validateRedirectUri('test-client-id', 'http://localhost:8080/callback'));
    }

    public function testValidateRedirectUriReturnsFalseForLocalhostDifferentQuery(): void
    {
        $client = [
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => json_encode(['http://localhost:3000/callback'], JSON_THROW_ON_ERROR),
            'be_user' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($client);

        $repository = new ClientRepository($connectionPool);

        self::assertFalse($repository->validateRedirectUri('test-client-id', 'http://localhost:8080/callback?next=//evil'));
    }

    public function testValidateRedirectUriReturnsFalseForNonMatchingUri(): void
    {
        $client = [
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => json_encode(['https://example.com/callback'], JSON_THROW_ON_ERROR),
            'be_user' => 0,
        ];

        $connectionPool = $this->createConnectionPoolWithQueryResult($client);

        $repository = new ClientRepository($connectionPool);

        self::assertFalse($repository->validateRedirectUri('test-client-id', 'https://evil.com/callback'));
    }

    public function testRegisterClientInsertsAndReturnsData(): void
    {
        $insertedRow = null;

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('insert')
            ->willReturnCallback(static function (string $table, array $row) use (&$insertedRow): int {
                $insertedRow = $row;

                return 1;
            });

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getConnectionForTable')->willReturn($connection);

        $repository = new ClientRepository($connectionPool);
        $result = $repository->registerClient('My App', ['https://example.com/callback']);

        self::assertSame('My App', $result['client_name']);
        self::assertSame(['https://example.com/callback'], $result['redirect_uris']);
        self::assertIsString($result['client_id']);
        self::assertNotEmpty($result['client_id']);
        // Dynamic registrations must carry the marker that makes them eligible for mcp:cleanup purging.
        self::assertIsArray($insertedRow);
        self::assertSame(1, $insertedRow['dynamically_registered']);
    }

    public function testValidateRedirectUrisForRegistrationAcceptsHttpsAndLoopbackAndPrivateScheme(): void
    {
        $repository = new ClientRepository($this->createStub(ConnectionPool::class));

        self::assertNull($repository->validateRedirectUrisForRegistration([
            'https://client.example/cb',
            'http://127.0.0.1:1234/callback',
            'http://localhost/cb',
            'com.example.app:/oauth',
        ]));
    }

    /** @return iterable<string, array{string}> */
    public static function ambiguousRedirectUriProvider(): iterable
    {
        yield 'backslash before the host' => ['http://evil.example\\@localhost/cb'];
        yield 'backslash in the path' => ['http://localhost/cb\\x'];
        yield 'user' => ['http://evil.example@localhost/cb'];
        yield 'user and password' => ['http://evil.example:80@localhost/cb'];
        yield 'fragment' => ['http://localhost/cb#x'];
        yield 'empty fragment' => ['http://localhost/cb#'];
        yield 'tab' => ["http://localhost/\tcb"];
        yield 'trailing newline' => ["http://localhost/cb\n"];
        yield 'space' => ['http://localhost/cb x'];
        yield 'non-ASCII' => ["http://evil.example\u{FF0F}@localhost/cb"];
        yield 'percent-encoded host' => ['http://local%68ost/cb'];
        yield 'empty port' => ['http://localhost:/cb'];
        yield 'one slash' => ['http:/localhost/cb'];
        yield 'decimal IPv4' => ['http://3221226219/cb'];
        yield 'hexadecimal IPv4' => ['http://0xC00002EB/cb'];
        yield 'octal IPv4' => ['http://0300.0.2.235/cb'];
        yield 'short IPv4' => ['http://127.1/cb'];
        yield 'numeric last label' => ['http://localhost.0x1/cb'];
        yield 'IPv4 with a trailing dot' => ['http://127.0.0.1./cb'];
        yield 'three slashes' => ['http:///localhost/cb'];
    }

    #[DataProvider('ambiguousRedirectUriProvider')]
    public function testAmbiguousRedirectUriIsNotRegisterable(string $uri): void
    {
        $repository = new ClientRepository($this->createStub(ConnectionPool::class));

        self::assertNotNull($repository->validateRedirectUrisForRegistration([$uri]));
        self::assertNotNull($repository->validateRedirectUrisForRegistration([str_replace('http:', 'https:', $uri)]));
    }

    #[DataProvider('ambiguousRedirectUriProvider')]
    public function testAmbiguousRedirectUriMatchesNoClient(string $uri): void
    {
        // The URI itself is on the list too, as for a client registered before it was refused.
        $repository = new ClientRepository($this->createConnectionPoolWithQueryResult([
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => json_encode(['http://localhost/cb', $uri], JSON_THROW_ON_ERROR),
            'be_user' => 0,
        ]));

        self::assertFalse($repository->validateRedirectUri('test-client-id', $uri));
    }

    /** @return iterable<string, array{string}> */
    public static function plainRedirectUriProvider(): iterable
    {
        yield 'https' => ['https://client.example/cb'];
        yield 'no path' => ['https://client.example'];
        yield 'port and query' => ['https://client.example:8443/cb?tenant=1&next=a@b'];
        yield 'query without a path' => ['https://client.example?tenant=1'];
        yield 'percent-encoded path' => ['https://client.example/a%20b'];
        yield 'upper case' => ['HTTPS://Client.Example/cb'];
        yield 'punycode' => ['https://xn--bcher-kva.example/cb'];
        yield 'IPv4' => ['https://192.0.2.235/cb'];
        yield 'digits in the name' => ['https://123.example/cb'];
        yield 'IPv6 loopback' => ['http://[::1]:3000/cb'];
        yield 'private-use scheme' => ['com.example.app:/oauth'];
        yield 'private-use scheme with authority' => ['com.example.app://oauth/cb'];
    }

    #[DataProvider('plainRedirectUriProvider')]
    public function testPlainRedirectUriIsRegisterableAndMatches(string $uri): void
    {
        $repository = new ClientRepository($this->createConnectionPoolWithQueryResult([
            'uid' => 1,
            'client_id' => 'test-client-id',
            'client_name' => 'Test Client',
            'redirect_uris' => json_encode([$uri], JSON_THROW_ON_ERROR),
            'be_user' => 0,
        ]));

        self::assertNull($repository->validateRedirectUrisForRegistration([$uri]));
        self::assertTrue($repository->validateRedirectUri('test-client-id', $uri));
    }

    public function testValidateRedirectUrisForRegistrationRejectsPlainHttpRemoteHost(): void
    {
        $repository = new ClientRepository($this->createStub(ConnectionPool::class));

        self::assertNotNull($repository->validateRedirectUrisForRegistration(['http://evil.example/cb']));
    }

    public function testValidateRedirectUrisForRegistrationRejectsTooMany(): void
    {
        $repository = new ClientRepository($this->createStub(ConnectionPool::class));

        $uris = array_fill(0, ClientRepository::MAX_REDIRECT_URIS + 1, 'https://client.example/cb');

        self::assertNotNull($repository->validateRedirectUrisForRegistration($uris));
    }

    /**
     * @param array<string, mixed>|false $row
     */
    private function createConnectionPoolWithQueryResult(array|false $row): ConnectionPool
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn($row);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'dummy'");
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        return $connectionPool;
    }
}

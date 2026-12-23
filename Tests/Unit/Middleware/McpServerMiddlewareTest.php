<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Middleware;

use Doctrine\DBAL\Result;
use MarekSkopal\MsMcpServer\Authentication\BackendAccessDeniedException;
use MarekSkopal\MsMcpServer\Authentication\BackendAccessGuard;
use MarekSkopal\MsMcpServer\Authentication\BackendUserBootstrap;
use MarekSkopal\MsMcpServer\Middleware\McpServerMiddleware;
use MarekSkopal\MsMcpServer\OAuth\AuthorizationService;
use MarekSkopal\MsMcpServer\OAuth\ClientRepository;
use MarekSkopal\MsMcpServer\OAuth\PkceVerifier;
use MarekSkopal\MsMcpServer\Server\McpServerFactory;
use MarekSkopal\MsMcpServer\Service\McpPathProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\QueryRestrictionContainerInterface;

#[CoversClass(McpServerMiddleware::class)]
final class McpServerMiddlewareTest extends TestCase
{
    public function testNonMcpPathPassesThrough(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/some-page');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);

        $expectedResponse = $this->createStub(ResponseInterface::class);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->with($request)->willReturn($expectedResponse);

        $middleware = new McpServerMiddleware(
            $this->createAuthorizationService(),
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $this->createStub(McpServerFactory::class),
            $this->createPathProvider(),
            $this->createStub(ResponseFactoryInterface::class),
            $this->createStub(StreamFactoryInterface::class),
        );

        self::assertSame($expectedResponse, $middleware->process($request, $handler));
    }

    public function testOptionsRequestReturns204WithCorsHeaders(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/mcp');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getMethod')->willReturn('OPTIONS');

        $response = $this->createStub(ResponseInterface::class);
        $response->method('withHeader')->willReturnSelf();

        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        $middleware = new McpServerMiddleware(
            $this->createAuthorizationService(),
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $this->createStub(McpServerFactory::class),
            $this->createPathProvider(),
            $responseFactory,
            $this->createStub(StreamFactoryInterface::class),
        );

        $middleware->process($request, $handler);
    }

    public function testCustomBasePathPassesThroughWhenDefaultMcpRequested(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/mcp');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);

        $expectedResponse = $this->createStub(ResponseInterface::class);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->with($request)->willReturn($expectedResponse);

        $middleware = new McpServerMiddleware(
            $this->createAuthorizationService(),
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $this->createStub(McpServerFactory::class),
            $this->createPathProvider('/typo3-mcp'),
            $this->createStub(ResponseFactoryInterface::class),
            $this->createStub(StreamFactoryInterface::class),
        );

        self::assertSame($expectedResponse, $middleware->process($request, $handler));
    }

    public function testMcpPathWithoutAuthReturns401(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/mcp');
        $uri->method('getScheme')->willReturn('https');
        $uri->method('getHost')->willReturn('localhost');
        $uri->method('getPort')->willReturn(null);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getHeaderLine')->willReturn('');
        $request->method('getServerParams')->willReturn([]);

        $stream = $this->createStub(StreamInterface::class);
        $streamFactory = $this->createStub(StreamFactoryInterface::class);
        $streamFactory->method('createStream')->willReturn($stream);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('withBody')->willReturnSelf();

        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        $middleware = new McpServerMiddleware(
            $this->createAuthorizationService(),
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $this->createStub(McpServerFactory::class),
            $this->createPathProvider(),
            $responseFactory,
            $streamFactory,
        );

        $middleware->process($request, $handler);
    }

    public function testMcpPathWithInvalidTokenReturns401(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/mcp');
        $uri->method('getScheme')->willReturn('https');
        $uri->method('getHost')->willReturn('localhost');
        $uri->method('getPort')->willReturn(7196);

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getHeaderLine')->willReturn('Bearer invalid-token');

        // AuthorizationService with no matching token in DB
        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(false);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);

        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'dummy'");
        $queryBuilder->method('executeQuery')->willReturn($result);
        $restrictions = $this->createStub(QueryRestrictionContainerInterface::class);
        $queryBuilder->method('getRestrictions')->willReturn($restrictions);

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $authorizationService = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($connectionPool),
            $this->createStub(ExtensionConfiguration::class),
        );

        $stream = $this->createStub(StreamInterface::class);
        $streamFactory = $this->createStub(StreamFactoryInterface::class);
        $streamFactory->method('createStream')->willReturn($stream);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('withBody')->willReturnSelf();

        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturn($response);

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        $middleware = new McpServerMiddleware(
            $authorizationService,
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $this->createStub(McpServerFactory::class),
            $this->createPathProvider(),
            $responseFactory,
            $streamFactory,
        );

        $middleware->process($request, $handler);
    }

    public function testMalformedSessionIdReturns400(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/mcp');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getServerParams')->willReturn([]);
        $request->method('getHeaderLine')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'Authorization' => 'Bearer valid-token',
                'Mcp-Session-Id' => 'not-a-uuid',
                default => '',
            },
        );

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(['be_user' => 1, 'access_token_expires' => time() + 9999, 'revoked' => 0]);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'dummy'");
        $queryBuilder->method('executeQuery')->willReturn($result);
        $queryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $authorizationService = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($connectionPool),
            $this->createStub(ExtensionConfiguration::class),
        );

        $stream = $this->createStub(StreamInterface::class);
        $streamFactory = $this->createStub(StreamFactoryInterface::class);
        $streamFactory->method('createStream')->willReturn($stream);

        $capturedStatus = null;
        $response = $this->createStub(ResponseInterface::class);
        $response->method('withHeader')->willReturnSelf();
        $response->method('withBody')->willReturnSelf();
        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturnCallback(
            function (int $status = 200) use ($response, &$capturedStatus): ResponseInterface {
                $capturedStatus = $status;

                return $response;
            },
        );

        $mcpServerFactory = $this->createMock(McpServerFactory::class);
        $mcpServerFactory->expects(self::never())->method('create');

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        $middleware = new McpServerMiddleware(
            $authorizationService,
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $mcpServerFactory,
            $this->createPathProvider(),
            $responseFactory,
            $streamFactory,
        );

        $middleware->process($request, $handler);

        self::assertSame(400, $capturedStatus);
    }

    public function testUserKeptOutOfTheBackendIsRefusedWithoutAReauthorizationChallenge(): void
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getPath')->willReturn('/mcp');

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getUri')->willReturn($uri);
        $request->method('getMethod')->willReturn('POST');
        $request->method('getServerParams')->willReturn([]);
        $request->method('getHeaderLine')->willReturnCallback(
            static fn(string $name): string => match ($name) {
                'Authorization' => 'Bearer valid-token',
                default => '',
            },
        );

        $result = $this->createStub(Result::class);
        $result->method('fetchAssociative')->willReturn(['be_user' => 1, 'access_token_expires' => time() + 9999, 'revoked' => 0]);

        $expressionBuilder = $this->createStub(ExpressionBuilder::class);
        $queryBuilder = $this->createStub(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn("'dummy'");
        $queryBuilder->method('executeQuery')->willReturn($result);
        $queryBuilder->method('getRestrictions')->willReturn($this->createStub(QueryRestrictionContainerInterface::class));

        $connectionPool = $this->createStub(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        $authorizationService = new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($connectionPool),
            $this->createStub(ExtensionConfiguration::class),
        );

        $stream = $this->createStub(StreamInterface::class);
        $streamFactory = $this->createStub(StreamFactoryInterface::class);
        $streamFactory->method('createStream')->willReturn($stream);

        $capturedStatus = null;
        $response = $this->createStub(ResponseInterface::class);
        $headers = [];
        $response->method('withHeader')->willReturnCallback(
            function (string $name) use ($response, &$headers): ResponseInterface {
                $headers[] = $name;

                return $response;
            },
        );
        $response->method('withBody')->willReturnSelf();
        $responseFactory = $this->createStub(ResponseFactoryInterface::class);
        $responseFactory->method('createResponse')->willReturnCallback(
            function (int $status = 200) use ($response, &$capturedStatus): ResponseInterface {
                $capturedStatus = $status;

                return $response;
            },
        );

        $mcpServerFactory = $this->createMock(McpServerFactory::class);
        $mcpServerFactory->expects(self::never())->method('create');

        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        $backendAccessGuard = $this->createStub(BackendAccessGuard::class);
        $backendAccessGuard->method('assertHttpAccess')->willThrowException(new BackendAccessDeniedException('Admins only', 403));

        $middleware = new McpServerMiddleware(
            $authorizationService,
            $this->createStub(BackendUserBootstrap::class),
            $backendAccessGuard,
            $mcpServerFactory,
            $this->createPathProvider(),
            $responseFactory,
            $streamFactory,
        );

        $middleware->process($request, $handler);

        self::assertSame(403, $capturedStatus);
        self::assertNotContains('WWW-Authenticate', $headers);
    }

    public function testIsSessionNotFoundResponseDetectsSdkSessionExpired(): void
    {
        $middleware = new McpServerMiddleware(
            $this->createAuthorizationService(),
            $this->createStub(BackendUserBootstrap::class),
            $this->createStub(BackendAccessGuard::class),
            $this->createStub(McpServerFactory::class),
            $this->createPathProvider(),
            $this->createStub(ResponseFactoryInterface::class),
            $this->createStub(StreamFactoryInterface::class),
        );

        $reflection = new \ReflectionMethod($middleware, 'isSessionNotFoundResponse');

        $sessionExpired = $this->makeResponse(
            404,
            '{"jsonrpc":"2.0","id":null,"error":{"code":-32600,"message":"Session not found or has expired."}}',
        );
        self::assertTrue($reflection->invoke($middleware, $sessionExpired));

        $okResponse = $this->makeResponse(200, '{"jsonrpc":"2.0","id":1,"result":{}}');
        self::assertFalse($reflection->invoke($middleware, $okResponse));

        $methodNotFound = $this->makeResponse(
            404,
            '{"jsonrpc":"2.0","id":1,"error":{"code":-32601,"message":"Method not found"}}',
        );
        self::assertFalse($reflection->invoke($middleware, $methodNotFound));
    }

    private function makeResponse(int $status, string $body): ResponseInterface
    {
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('__toString')->willReturn($body);

        $response = $this->createStub(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($stream);

        return $response;
    }

    private function createAuthorizationService(): AuthorizationService
    {
        $connectionPool = $this->createStub(ConnectionPool::class);

        return new AuthorizationService(
            $connectionPool,
            new PkceVerifier(),
            new ClientRepository($connectionPool),
            $this->createStub(ExtensionConfiguration::class),
        );
    }

    private function createPathProvider(string $basePath = '/mcp'): McpPathProvider
    {
        $extensionConfiguration = $this->createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['mcpBasePath' => $basePath]);

        return new McpPathProvider($extensionConfiguration);
    }
}

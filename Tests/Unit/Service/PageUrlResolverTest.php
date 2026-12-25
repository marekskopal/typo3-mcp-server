<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use MarekSkopal\MsMcpServer\Service\PageUrlResolver;
use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\WorkspaceContextService;
use MarekSkopal\MsMcpServer\Tests\Unit\Support\JsonResult;
use MarekSkopal\MsMcpServer\Tool\Result\PageUrlResult;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\ServerRequestFactory;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Http\UriFactory;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Routing\PageRouter;
use TYPO3\CMS\Core\Routing\RouteNotFoundException;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\NullSite;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;

/** The site matching and routing itself is core's; the integration suite runs it for real. */
#[CoversClass(PageUrlResolver::class)]
final class PageUrlResolverTest extends TestCase
{
    public function testFullUrlGivesThePageWithSiteLanguageAndRouteArguments(): void
    {
        $asked = [];
        $resolver = $this->createResolver(['https://a.example' => $this->createSite('a', 'https://a.example/', 7)], [7], $asked);

        $result = JsonResult::of(new PageUrlResult('x', $resolver->resolve(' https://a.example/news/title ')));

        self::assertSame(
            [
                'url' => 'x',
                'pages' => [[
                    'uid' => 7,
                    'title' => 'Page 7',
                    'site' => 'a',
                    'languageId' => 0,
                    'languageTitle' => 'English',
                    'routeArguments' => ['news' => '3'],
                ]],
            ],
            $result,
        );
        self::assertSame(['https://a.example/news/title'], $asked);
    }

    /** @param list<string> $expected */
    #[DataProvider('provideUrls')]
    public function testUrlsAreAskedForAsWritten(string $url, array $expected): void
    {
        $asked = [];
        $resolver = $this->createResolver(['https://a.example' => $this->createSite('a', 'https://a.example/', 7)], [7], $asked);

        self::assertCount(1, $resolver->resolve($url));
        self::assertSame($expected, $asked);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideUrls(): iterable
    {
        yield 'other scheme' => ['http://a.example/x', ['http://a.example/x', 'https://a.example/x']];
        yield 'no scheme' => ['a.example/x', ['https://a.example/x']];
        yield 'protocol-relative' => ['//a.example/x', ['https://a.example/x']];
        yield 'path' => ['/x', ['https://a.example/x']];
        yield 'path without a slash' => ['x/y', ['https://a.example/x/y']];
        yield 'file name is no domain' => ['about.html', [
            'https://about.html', 'http://about.html', 'https://a.example/about.html',
        ]];
        yield 'domain inside a query' => ['/x?back=b.example', ['https://a.example/x?back=b.example']];
    }

    public function testPathReportsThePagesOfAllSites(): void
    {
        $asked = [];
        $resolver = $this->createResolver([
            'https://a.example' => $this->createSite('a', 'https://a.example/', 7),
            'https://b.example' => $this->createSite('b', 'https://b.example/', 8),
            'https://c.example' => $this->createSite('c', 'https://c.example/', 9),
        ], [7, 8], $asked);

        self::assertSame([7, 8], array_column($resolver->resolve('/about'), 'uid'));
        self::assertCount(3, $asked);
    }

    public function testUnreadablePageAnswersLikeAnUnknownUrl(): void
    {
        $asked = [];
        $sites = [
            'https://a.example' => $this->createSite('a', 'https://a.example/', 7),
            'https://b.example' => $this->createSite('b', 'https://b.example/', null),
        ];
        $resolver = $this->createResolver($sites, [], $asked);

        self::assertSame([], $resolver->resolve('https://a.example/secret'));
        self::assertSame([], $resolver->resolve('https://b.example/missing'));
        self::assertSame([], $resolver->resolve('https://unknown.example/'));
    }

    public function testIdOfAnotherSiteIsNotReportedForThisOne(): void
    {
        $asked = [];
        $resolver = $this->createResolver([
            'https://a.example' => $this->createSite('a', 'https://a.example/', 8),
            'https://b.example' => $this->createSite('b', 'https://b.example/', 8),
        ], [8], $asked, siteOfPage: 'https://b.example');

        self::assertSame(['b'], array_column($resolver->resolve('/?id=8'), 'site'));
    }

    #[DataProvider('provideInvalidUrls')]
    public function testInvalidUrlIsRefused(string $url): void
    {
        $asked = [];

        $this->expectException(ToolCallException::class);

        $this->createResolver([], [], $asked)->resolve($url);
    }

    /** @return iterable<string, array{string}> */
    public static function provideInvalidUrls(): iterable
    {
        yield 'empty' => [' '];
        yield 'other scheme' => ['ftp://a.example/x'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'malformed' => ['https://a.example:99999999/x'];
    }

    private function createSite(string $identifier, string $base, ?int $pageUid): Site&Stub
    {
        $router = $this->createStub(PageRouter::class);
        if ($pageUid === null) {
            $router->method('matchRequest')->willThrowException(new RouteNotFoundException('No route'));
        } else {
            $router->method('matchRequest')->willReturn(new PageArguments($pageUid, '0', ['news' => '3']));
        }
        $language = new SiteLanguage(0, 'en_US', new Uri($base), ['title' => 'English']);

        $site = $this->createStub(Site::class);
        $site->method('getIdentifier')->willReturn($identifier);
        $site->method('getBase')->willReturn(new Uri($base));
        $site->method('getAllLanguages')->willReturn([0 => $language]);
        $site->method('getDefaultLanguage')->willReturn($language);
        $site->method('getRouter')->willReturn($router);

        return $site;
    }

    /**
     * @param array<string, Site&Stub> $sites by origin
     * @param list<int> $readable
     * @param list<string> $asked filled with the URLs the site matcher gets
     */
    private function createResolver(array $sites, array $readable, array &$asked, ?string $siteOfPage = null): PageUrlResolver
    {
        $siteMatcher = $this->createStub(SiteMatcher::class);
        $siteMatcher->method('matchRequest')->willReturnCallback(
            static function (ServerRequestInterface $request) use ($sites, &$asked): SiteRouteResult {
                $uri = $request->getUri();
                $asked[] = (string) $uri;
                $site = $sites[$uri->getScheme() . '://' . $uri->getAuthority()] ?? null;

                return $site === null
                    ? new SiteRouteResult($uri, new NullSite())
                    : new SiteRouteResult($uri, $site, $site->getDefaultLanguage(), ltrim($uri->getPath(), '/'));
            },
        );
        $siteFinder = $this->createStub(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn($sites);
        if ($siteOfPage !== null) {
            $siteFinder->method('getSiteByPageId')->willReturn($sites[$siteOfPage]);
        }
        $recordService = $this->createStub(RecordService::class);
        $recordService->method('findByUid')->willReturnCallback(
            static fn (string $table, int $uid): ?array => in_array($uid, $readable, true)
                ? ['uid' => $uid, 'title' => 'Page ' . $uid]
                : null,
        );

        return new PageUrlResolver(
            $siteMatcher,
            $siteFinder,
            new Context(),
            $recordService,
            new WorkspaceContextService(),
            new UriFactory(),
            new ServerRequestFactory(),
        );
    }
}

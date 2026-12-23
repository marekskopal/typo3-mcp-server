<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Resource;

use MarekSkopal\MsMcpServer\Resource\SiteConfigurationResource;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use const JSON_THROW_ON_ERROR;

#[CoversClass(SiteConfigurationResource::class)]
final class SiteConfigurationResourceTest extends TestCase
{
    public function testExecuteReturnsSiteConfiguration(): void
    {
        $english = new SiteLanguage(0, 'en_US.UTF-8', new Uri('/'), [
            'title' => 'English',
            'flag' => 'us',
            'enabled' => true,
            'hreflang' => 'en-US',
        ]);
        $german = new SiteLanguage(1, 'de_DE.UTF-8', new Uri('/de/'), [
            'title' => 'German',
            'flag' => 'de',
            'enabled' => true,
            'hreflang' => 'de-DE',
        ]);

        $site = $this->createStub(Site::class);
        $site->method('getIdentifier')->willReturn('main');
        $site->method('getRootPageId')->willReturn(1);
        $site->method('getBase')->willReturn(new Uri('https://example.com/'));
        $site->method('getAllLanguages')->willReturn([0 => $english, 1 => $german]);

        $siteFinder = $this->createStub(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn(['main' => $site]);

        $resource = new SiteConfigurationResource($siteFinder, $this->permissionService(null, null));
        $result = json_decode($resource->execute(), true, 512, JSON_THROW_ON_ERROR);

        self::assertCount(1, $result);
        self::assertSame('main', $result[0]['identifier']);
        self::assertSame(1, $result[0]['rootPageId']);
        self::assertSame('https://example.com/', $result[0]['base']);
        self::assertCount(2, $result[0]['languages']);
        self::assertSame(0, $result[0]['languages'][0]['languageId']);
        self::assertSame('English', $result[0]['languages'][0]['title']);
        self::assertSame(1, $result[0]['languages'][1]['languageId']);
        self::assertSame('German', $result[0]['languages'][1]['title']);
    }

    public function testExecuteReturnsEmptyArrayWhenNoSites(): void
    {
        $siteFinder = $this->createStub(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn([]);

        $resource = new SiteConfigurationResource($siteFinder, $this->permissionService(null, null));
        $result = json_decode($resource->execute(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([], $result);
    }

    public function testExecuteThrowsExceptionOnError(): void
    {
        $siteFinder = $this->createStub(SiteFinder::class);
        $siteFinder->method('getAllSites')->willThrowException(new \RuntimeException('Sites unavailable'));

        $resource = new SiteConfigurationResource($siteFinder, $this->permissionService(null, null));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Sites unavailable');

        $resource->execute();
    }

    public function testExecuteListsOnlySitesOverlappingTheWebmounts(): void
    {
        $sites = [];
        foreach (['mounted' => 1, 'mounted-below-its-root' => 20, 'foreign' => 30] as $identifier => $rootPageId) {
            $site = $this->createStub(Site::class);
            $site->method('getIdentifier')->willReturn($identifier);
            $site->method('getRootPageId')->willReturn($rootPageId);
            $site->method('getBase')->willReturn(new Uri('https://' . $identifier . '.example/'));
            $site->method('getAllLanguages')->willReturn([]);
            $sites[$identifier] = $site;
        }

        $siteFinder = $this->createStub(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn($sites);
        $siteFinder->method('getSiteByPageId')->willReturnCallback(static fn (int $pageId): Site => match ($pageId) {
            25 => $sites['mounted-below-its-root'],
            default => throw new SiteNotFoundException('No site for ' . $pageId),
        });

        // Mount 5 contains the root page of "mounted" and belongs to no site itself.
        $resource = new SiteConfigurationResource($siteFinder, $this->permissionService([5, 25], [5, 1, 2, 25]));
        /** @var list<array{identifier: string}> $result */
        $result = json_decode($resource->execute(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['mounted', 'mounted-below-its-root'], array_column($result, 'identifier'));
    }

    /**
     * @param list<int>|null $webmounts null for an admin
     * @param list<int>|null $pageIds
     */
    private function permissionService(?array $webmounts, ?array $pageIds): PermissionService
    {
        $permissionService = $this->createStub(PermissionService::class);
        $permissionService->method('getWebmounts')->willReturn($webmounts);
        $permissionService->method('getWebmountPageIds')->willReturn($pageIds);

        return $permissionService;
    }
}

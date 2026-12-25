<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use MarekSkopal\MsMcpServer\Tool\Result\PageUrlMatchResult;
use Mcp\Exception\ToolCallException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Routing\RouteNotFoundException;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Finds the page behind a frontend URL with core's own routing: `SiteMatcher` for site and language,
 * then the site's `PageRouter`, so base variants, language prefixes and route enhancers count.
 *
 * The router checks no permission at all, so every page goes through `RecordService` before it is
 * reported. A page the user may not read gives the same answer as a URL that matches nothing.
 */
readonly class PageUrlResolver
{
    /** Stands in for the domain of a site whose base has none. */
    private const string PLACEHOLDER_ORIGIN = 'https://localhost';

    public function __construct(
        private SiteMatcher $siteMatcher,
        private SiteFinder $siteFinder,
        private Context $context,
        private RecordService $recordService,
        private WorkspaceContextService $workspaceContext,
        private UriFactoryInterface $uriFactory,
        private ServerRequestFactoryInterface $requestFactory,
    ) {
    }

    /** @return list<PageUrlMatchResult> at most one for a full URL; a path can match a page of every site */
    public function resolve(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            throw new ToolCallException('url must be a full URL or a path starting with "/".', 1766700001);
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
            return $this->resolveAbsolute($this->parse($url));
        }

        if (str_starts_with($url, '//')) {
            return $this->resolveAbsolute($this->parse('https:' . $url));
        }

        // "example.com/about", as copied from an address bar that hides the scheme.
        if (preg_match('#^[^/?\#]+\.[^/?\#]+#', $url) === 1) {
            $matches = $this->resolveAbsolute($this->parse('https://' . $url));
            if ($matches !== []) {
                return $matches;
            }
        }

        return $this->resolvePath('/' . ltrim($url, '/'));
    }

    /** @return list<PageUrlMatchResult> */
    private function resolveAbsolute(UriInterface $uri): array
    {
        $scheme = $uri->getScheme();
        if (($scheme !== 'http' && $scheme !== 'https') || $uri->getHost() === '') {
            throw new ToolCallException('url must be an http or https URL, or a path starting with "/".', 1766700002);
        }

        // A site is configured with one scheme, but both lead to it on a normal web server.
        foreach ([$uri, $uri->withScheme($scheme === 'http' ? 'https' : 'http')] as $candidate) {
            $match = $this->match($candidate);
            if ($match !== null) {
                return [$match];
            }
        }

        return [];
    }

    /** @return list<PageUrlMatchResult> */
    private function resolvePath(string $path): array
    {
        $matches = [];
        foreach ($this->getOrigins() as $origin) {
            $match = $this->match($this->parse($origin . $path));
            if ($match !== null) {
                $matches[$match->site . ':' . $match->languageId . ':' . $match->uid] = $match;
            }
        }

        return array_values($matches);
    }

    /** @return list<string> scheme and authority of every site and language base */
    private function getOrigins(): array
    {
        $origins = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $bases = [$site->getBase()];
            foreach ($site->getAllLanguages() as $language) {
                $bases[] = $language->getBase();
            }

            foreach ($bases as $base) {
                $origins[] = $base->getHost() === ''
                    ? self::PLACEHOLDER_ORIGIN
                    : ($base->getScheme() ?: 'https') . '://' . $base->getAuthority();
            }
        }

        return array_values(array_unique($origins));
    }

    private function match(UriInterface $uri): ?PageUrlMatchResult
    {
        parse_str($uri->getQuery(), $query);
        $request = $this->requestFactory->createServerRequest('GET', $uri)->withQueryParams($query);

        $siteResult = $this->siteMatcher->matchRequest($request);
        if (!$siteResult instanceof SiteRouteResult) {
            return null;
        }

        $site = $siteResult->getSite();
        if (!$site instanceof Site) {
            return null;
        }

        $language = $siteResult->getLanguage();
        if ($language === null) {
            // Every language has a prefix. The frontend redirects the bare domain to the default one.
            if (trim($siteResult->getTail(), '/') !== '') {
                return null;
            }
            $language = $site->getDefaultLanguage();
            $siteResult = new SiteRouteResult($uri, $site, $language, $siteResult->getTail());
        }

        try {
            $page = $site->getRouter($this->createContext())->matchRequest($request, $siteResult);
        } catch (RouteNotFoundException) {
            return null;
        }

        if (!$page instanceof PageArguments || (isset($query['id']) && !$this->belongsToSite($page->getPageId(), $site))) {
            return null;
        }

        $record = $this->recordService->findByUid('pages', $page->getPageId(), ['uid', 'pid', 'title']);
        if ($record === null) {
            return null;
        }

        $title = $record['title'] ?? '';

        return new PageUrlMatchResult(
            uid: $page->getPageId(),
            title: is_string($title) ? $title : '',
            site: $site->getIdentifier(),
            languageId: $language->getLanguageId(),
            languageTitle: $language->getTitle(),
            routeArguments: $page->getRouteArguments(),
        );
    }

    /** The router takes `?id=` as it is; the frontend refuses a page of another site only later. */
    private function belongsToSite(int $pageId, Site $site): bool
    {
        try {
            return $this->siteFinder->getSiteByPageId($pageId)->getIdentifier() === $site->getIdentifier();
        } catch (SiteNotFoundException) {
            return false;
        }
    }

    /** A copy, so that the slugs of the current workspace are found without changing the request's context. */
    private function createContext(): Context
    {
        $context = clone $this->context;
        $context->setAspect(
            'workspace',
            new WorkspaceAspect($this->workspaceContext->isLive() ? 0 : $this->workspaceContext->getCurrentWorkspaceId()),
        );

        return $context;
    }

    private function parse(string $url): UriInterface
    {
        try {
            return $this->uriFactory->createUri($url);
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException('url is not a valid URL.', 1766700003, $e);
        }
    }
}

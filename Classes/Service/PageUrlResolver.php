<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use Closure;
use MarekSkopal\MsMcpServer\Tool\Result\PageUrlMatchResult;
use Mcp\Exception\ToolCallException;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\WorkspaceAspect;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Routing\RouteNotFoundException;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Core\Routing\SiteRouteResult;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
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
        private LoggerInterface $logger,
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

        // "example.com/about", as copied from an address bar that hides the scheme. A configured domain goes
        // first; "about.html" looks the same, and a site without a domain would take it for one.
        if (preg_match('~^([^/?#:]+)(?::\d+)?(?=[/?#]|$)~', $url, $parts) === 1 && $this->isSiteHost($parts[1])) {
            $matches = $this->resolveAbsolute($this->parse('https://' . $url));
            if ($matches !== []) {
                return $matches;
            }
        }

        $matches = $this->resolvePath('/' . ltrim($url, '/'));

        // Any other domain can still belong to a site without one, but only if it is followed by a path.
        return $matches === [] && preg_match('~^[a-z0-9.\-\x80-\xff]+\.[a-z0-9\-\x80-\xff]{2,}(?::\d+)?/~i', $url) === 1
            ? $this->resolveAbsolute($this->parse('https://' . $url))
            : $matches;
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
        $failure = null;
        foreach ($this->getPathPrefixes() as $prefix) {
            try {
                $match = $this->match($this->parse($prefix . $path));
            } catch (ToolCallException $e) {
                // One misconfigured site must not hide the pages of the others.
                $failure = $e;

                continue;
            }

            if ($match !== null) {
                $matches[$match->site . ':' . $match->languageId . ':' . $match->uid] = $match;
            }
        }

        if ($matches === [] && $failure !== null) {
            throw $failure;
        }

        return array_values($matches);
    }

    /**
     * What a path can follow: the domain of every site and language, and that domain with the path of
     * the site's base, which the path of a URL from another environment may lack.
     *
     * @return list<string>
     */
    private function getPathPrefixes(): array
    {
        $prefixes = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $basePath = rtrim($site->getBase()->getPath(), '/');
            foreach ($this->getBases($site) as $base) {
                $origin = $base->getHost() === ''
                    ? self::PLACEHOLDER_ORIGIN
                    : ($base->getScheme() ?: 'https') . '://' . $base->getAuthority();
                $prefixes[] = $origin;
                $prefixes[] = $origin . $basePath;
            }
        }

        return array_values(array_unique($prefixes));
    }

    private function isSiteHost(string $host): bool
    {
        $host = $this->normalizeHost($host);
        foreach ($this->siteFinder->getAllSites() as $site) {
            foreach ($this->getBases($site) as $base) {
                if ($base->getHost() !== '' && $this->normalizeHost($base->getHost()) === $host) {
                    return true;
                }
            }
        }

        return false;
    }

    private function normalizeHost(string $host): string
    {
        return strtolower(idn_to_ascii($host) ?: $host);
    }

    /** @return list<UriInterface> */
    private function getBases(Site $site): array
    {
        return [
            $site->getBase(),
            ...array_values(array_map(static fn (SiteLanguage $language): UriInterface => $language->getBase(), $site->getAllLanguages())),
        ];
    }

    private function match(UriInterface $uri): ?PageUrlMatchResult
    {
        try {
            $route = $this->inCurrentWorkspace(fn (): ?array => $this->route($uri));
        } catch (\Throwable $e) {
            // Core reports a broken route enhancer or mount point with exceptions of many kinds.
            $this->logger->error('Resolving a URL failed in the TYPO3 routing', ['url' => (string) $uri, 'exception' => $e]);

            throw new ToolCallException(
                'TYPO3 could not resolve this URL because of an error in its routing. Check the site configuration.',
                1766700005,
                $e,
            );
        }

        if ($route === null) {
            return null;
        }

        [$site, $language, $page] = $route;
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

    /** @return array{Site, SiteLanguage, PageArguments}|null */
    private function route(UriInterface $uri): ?array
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
            $page = $site->getRouter($this->context)->matchRequest($request, $siteResult);
        } catch (RouteNotFoundException) {
            return null;
        }

        if (!$page instanceof PageArguments || (isset($query['id']) && !$this->belongsToSite($page->getPageId(), $site))) {
            return null;
        }

        return [$site, $language, $page];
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

    /**
     * Runs the routing with the current workspace in the shared context. A copy given to the router is not
     * enough: core looks up the site of a page, and the values of route aspects, through the shared one.
     *
     * @param Closure(): T $routing
     * @return T
     * @template T
     */
    private function inCurrentWorkspace(Closure $routing): mixed
    {
        $previous = $this->context->getAspect('workspace');
        $this->context->setAspect(
            'workspace',
            new WorkspaceAspect($this->workspaceContext->isLive() ? 0 : $this->workspaceContext->getCurrentWorkspaceId()),
        );

        try {
            return $routing();
        } finally {
            $this->context->setAspect('workspace', $previous);
        }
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

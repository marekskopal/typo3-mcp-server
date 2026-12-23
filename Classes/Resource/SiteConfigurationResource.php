<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Resource;

use MarekSkopal\MsMcpServer\Resource\Result\SiteLanguageResult;
use MarekSkopal\MsMcpServer\Resource\Result\SiteResult;
use MarekSkopal\MsMcpServer\Service\PermissionService;
use Mcp\Capability\Attribute\McpResource;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;
use const JSON_THROW_ON_ERROR;

readonly class SiteConfigurationResource
{
    public function __construct(private SiteFinder $siteFinder, private PermissionService $permissionService)
    {
    }

    #[McpResource(
        uri: 'typo3://sites',
        name: 'site_configuration',
        description: 'The TYPO3 sites the current user has access to, with their root page, base URL, and available languages.',
        mimeType: 'application/json',
    )]
    public function execute(): string
    {
        $sites = $this->getAccessibleSites();

        $result = array_values(array_map(
            static fn(Site $site): SiteResult => new SiteResult(
                identifier: $site->getIdentifier(),
                rootPageId: $site->getRootPageId(),
                base: (string) $site->getBase(),
                languages: array_values(array_map(
                    static fn(SiteLanguage $language): SiteLanguageResult => new SiteLanguageResult(
                        languageId: $language->getLanguageId(),
                        title: $language->getTitle(),
                        locale: (string) $language->getLocale(),
                        flagIdentifier: $language->getFlagIdentifier(),
                        enabled: $language->isEnabled(),
                        hreflang: $language->getHreflang(),
                    ),
                    $site->getAllLanguages(),
                )),
            ),
            $sites,
        ));

        return json_encode($result, JSON_THROW_ON_ERROR);
    }

    /**
     * The sites that overlap the user's webmounts: a mount may sit below the site root, in which case the
     * user works in the site without being able to read its root page, or above it.
     *
     * @return array<Site>
     */
    private function getAccessibleSites(): array
    {
        $sites = $this->siteFinder->getAllSites();

        $webmounts = $this->permissionService->getWebmounts();
        if ($webmounts === null) {
            return $sites;
        }

        $rootPageIds = $this->permissionService->getWebmountPageIds() ?? [];
        foreach ($webmounts as $webmount) {
            try {
                $rootPageIds[] = $this->siteFinder->getSiteByPageId($webmount)->getRootPageId();
            } catch (SiteNotFoundException) {
                // A mount outside every site, or on a page that no longer exists.
            }
        }

        return array_filter($sites, static fn(Site $site): bool => in_array($site->getRootPageId(), $rootPageIds, true));
    }
}

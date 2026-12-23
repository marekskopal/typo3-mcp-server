<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use Mcp\Exception\ToolCallException;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Core\Site\SiteFinder;

readonly class SiteLanguageService
{
    public function __construct(private SiteFinder $siteFinder, private RecordService $recordService)
    {
    }

    /** @return list<array{languageId: int, title: string, locale: string, flagIdentifier: string, enabled: bool, hreflang: string}> */
    public function getLanguagesForPage(int $pageId): array
    {
        // One message for a missing page and one the user may not read.
        if (!$this->recordService->isPageReadable($pageId)) {
            throw new ToolCallException('Page ' . $pageId . ' not found.');
        }

        $site = $this->siteFinder->getSiteByPageId($pageId);
        $languages = $site->getAllLanguages();

        return array_values(array_map(
            static fn (SiteLanguage $language): array => [
                'languageId' => $language->getLanguageId(),
                'title' => $language->getTitle(),
                'locale' => (string) $language->getLocale(),
                'flagIdentifier' => $language->getFlagIdentifier(),
                'enabled' => $language->isEnabled(),
                'hreflang' => $language->getHreflang(),
            ],
            $languages,
        ));
    }
}

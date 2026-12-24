<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use TYPO3\CMS\Core\Database\Query\QueryBuilder;

/**
 * LIKE patterns for a literal term. `escapeLikeWildcards()` only escapes `%` and `_`, while LIKE also
 * reads a backslash as its escape character, so a literal one (a PHP namespace) needs doubling first.
 *
 * @internal
 */
class LikePattern
{
    public static function contains(QueryBuilder $queryBuilder, string $term): string
    {
        return '%' . self::startsWith($queryBuilder, $term);
    }

    public static function startsWith(QueryBuilder $queryBuilder, string $term): string
    {
        return $queryBuilder->escapeLikeWildcards(addcslashes($term, '\\')) . '%';
    }
}

<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tests\Unit\Service;

use MarekSkopal\MsMcpServer\Service\LikePattern;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;

#[CoversClass(LikePattern::class)]
final class LikePatternTest extends TestCase
{
    public function testEscapesWildcardsAndBackslashes(): void
    {
        $queryBuilder = $this->createStub(QueryBuilder::class);
        // What core's Connection::escapeLikeWildcards() does.
        $queryBuilder->method('escapeLikeWildcards')
            ->willReturnCallback(static fn (string $value): string => addcslashes($value, '_%'));

        self::assertSame('%Vendor\\\\My\\_Class 100\\%%', LikePattern::contains($queryBuilder, 'Vendor\\My_Class 100%'));
        self::assertSame('/user\\_upload/%', LikePattern::startsWith($queryBuilder, '/user_upload/'));
    }
}

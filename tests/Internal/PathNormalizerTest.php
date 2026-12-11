<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Internal;

use PhrameCms\Routing\Internal\PathNormalizer;
use PHPUnit\Framework\TestCase;

final class PathNormalizerTest extends TestCase
{
    public function testNormalizeMatchesRouterLeadingTrailingAndEmptyPathSemantics(): void
    {
        self::assertSame('/', PathNormalizer::normalize(''));
        self::assertSame('/', PathNormalizer::normalize('/'));
        self::assertSame('/', PathNormalizer::normalize('///'));
        self::assertSame('/admin', PathNormalizer::normalize('/admin'));
        self::assertSame('/admin', PathNormalizer::normalize('admin'));
        self::assertSame('/admin', PathNormalizer::normalize('/admin/'));
        self::assertSame('/admin', PathNormalizer::normalize('//admin///'));
        self::assertSame('/admin/delete', PathNormalizer::normalize('admin/delete'));
        self::assertSame('/admin/delete', PathNormalizer::normalize('//admin/delete/'));
        self::assertSame('/admin//delete', PathNormalizer::normalize('/admin//delete/'));
    }

    public function testMatchesPrefixEnforcesSegmentBoundaries(): void
    {
        self::assertTrue(PathNormalizer::matchesPrefix('/', '/'));
        self::assertTrue(PathNormalizer::matchesPrefix('/anything', '/'));
        self::assertTrue(PathNormalizer::matchesPrefix('/admin', '/admin'));
        self::assertTrue(PathNormalizer::matchesPrefix('/admin/delete', '/admin'));
        self::assertTrue(PathNormalizer::matchesPrefix('/admin/a/b', '/admin'));

        self::assertFalse(PathNormalizer::matchesPrefix('/', '/admin'));
        self::assertFalse(PathNormalizer::matchesPrefix('/admin-other', '/admin'));
        self::assertFalse(PathNormalizer::matchesPrefix('/admin-other/delete', '/admin'));
        self::assertFalse(PathNormalizer::matchesPrefix('/api/admin', '/admin'));
    }
}

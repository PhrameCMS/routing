<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Internal;

/**
 * Package-internal URL path normalization and prefix matching helpers shared by
 * {@see \PhrameCms\Routing\Router} and prefix-scoped routing middlewares.
 *
 * @internal
 */
final readonly class PathNormalizer
{
    private function __construct() {}

    /**
     * Normalizes a request, route, or prefix path to match {@see \PhrameCms\Routing\Router}
     * semantics: empty or slash-only paths become "/", and all other paths collapse
     * leading and trailing slashes to a single leading "/".
     */
    public static function normalize(string $path): string
    {
        $trimmed = trim($path, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed;
    }

    /**
     * Returns true when a normalized path matches a normalized prefix on a segment boundary.
     *
     * Both arguments MUST already be normalized via {@see self::normalize()}.
     */
    public static function matchesPrefix(string $normalizedPath, string $normalizedPrefix): bool
    {
        if ($normalizedPrefix === '/') {
            return true;
        }

        return $normalizedPath === $normalizedPrefix
            || str_starts_with($normalizedPath, $normalizedPrefix . '/');
    }
}

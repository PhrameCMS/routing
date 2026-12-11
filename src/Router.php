<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use InvalidArgumentException;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Internal\PathNormalizer;

/**
 * Deterministic route matcher supporting static and parameterized paths,
 * per-parameter regex constraints, trailing slash normalization, safe URL decoding,
 * and automatic HEAD fallback to GET.
 *
 * Precedence rules:
 * 1. Static routes always take precedence over parameterized routes.
 * 2. Within static routes (for the same normalized path) and within parameterized
 *    routes, matching is evaluated deterministically in registration order.
 * 3. For HEAD requests, explicit HEAD routes take precedence over GET fallback
 *    within the same precedence tier (static before parameterized).
 */
final class Router implements RouterInterface
{
    /** @var array<string, list<Route>> */
    private array $staticRoutes = [];

    /** @var list<array{route: Route, regex: string, groups: array<string, string>}> */
    private array $dynamicRoutes = [];

    private int $compiledCount = -1;

    public function __construct(
        private readonly RouteCollection $routes,
    ) {}

    public function match(string $method, string $path): RouteMatch
    {
        $normalizedMethod = strtoupper(trim($method));
        $normalizedPath = PathNormalizer::normalize($path);

        $this->compileRoutesIfNeeded();

        $matchedPathRoutes = [];

        $staticCandidates = $this->staticRoutes[$normalizedPath] ?? [];
        foreach ($staticCandidates as $route) {
            $matchedPathRoutes[] = $route;
            if (in_array($normalizedMethod, $route->methods, true)) {
                return new RouteMatch($route);
            }
        }

        if ($normalizedMethod === 'HEAD') {
            foreach ($staticCandidates as $route) {
                if (in_array('GET', $route->methods, true)) {
                    return new RouteMatch($route);
                }
            }
        }

        $headFallbackMatch = null;
        foreach ($this->dynamicRoutes as $compiled) {
            if (preg_match($compiled['regex'], $normalizedPath, $matches) !== 1) {
                continue;
            }

            $route = $compiled['route'];
            $matchedPathRoutes[] = $route;

            if (in_array($normalizedMethod, $route->methods, true)) {
                return new RouteMatch($route, self::extractParams($compiled['groups'], $matches));
            }

            if (
                $normalizedMethod === 'HEAD'
                && $headFallbackMatch === null
                && in_array('GET', $route->methods, true)
            ) {
                $headFallbackMatch = new RouteMatch($route, self::extractParams($compiled['groups'], $matches));
            }
        }

        if ($headFallbackMatch !== null) {
            return $headFallbackMatch;
        }

        if ($matchedPathRoutes !== []) {
            $allowedMethods = [];
            foreach ($matchedPathRoutes as $route) {
                foreach ($route->methods as $allowed) {
                    if (!in_array($allowed, $allowedMethods, true)) {
                        $allowedMethods[] = $allowed;
                    }
                }
            }

            throw MethodNotAllowedException::forRequest($normalizedMethod, $normalizedPath, $allowedMethods);
        }

        throw RouteNotFoundException::forRequest($normalizedMethod, $normalizedPath);
    }

    private function compileRoutesIfNeeded(): void
    {
        $allRoutes = $this->routes->all();
        $count = count($allRoutes);

        if ($this->compiledCount === $count) {
            return;
        }

        $staticRoutes = [];
        $dynamicRoutes = [];

        foreach ($allRoutes as $route) {
            $normalizedPath = PathNormalizer::normalize($route->path);

            if (!str_contains($normalizedPath, '{') && !str_contains($normalizedPath, '}')) {
                $staticRoutes[$normalizedPath][] = $route;
                continue;
            }

            $compiled = self::compileDynamicRoute($route, $normalizedPath);
            $dynamicRoutes[] = [
                'route' => $route,
                'regex' => $compiled['regex'],
                'groups' => $compiled['groups'],
            ];
        }

        $this->staticRoutes = $staticRoutes;
        $this->dynamicRoutes = $dynamicRoutes;
        $this->compiledCount = $count;
    }

    /**
     * @return array{regex: string, groups: array<string, string>}
     */
    private static function compileDynamicRoute(Route $route, string $normalizedPath): array
    {
        $length = strlen($normalizedPath);
        $offset = 0;
        $regex = '~\A';
        $groups = [];
        $seenParams = [];
        $paramIndex = 0;

        while ($offset < $length) {
            $openPos = strpos($normalizedPath, '{', $offset);
            $closePos = strpos($normalizedPath, '}', $offset);

            if ($closePos !== false && ($openPos === false || $closePos < $openPos)) {
                throw new InvalidArgumentException(sprintf(
                    'Unmatched "}" in route "%s" path "%s".',
                    $route->name,
                    $route->path,
                ));
            }

            if ($openPos === false) {
                $regex .= preg_quote(substr($normalizedPath, $offset), '~');
                break;
            }

            if ($openPos > $offset) {
                $regex .= preg_quote(substr($normalizedPath, $offset, $openPos - $offset), '~');
            }

            if ($closePos === false) {
                throw new InvalidArgumentException(sprintf(
                    'Unclosed "{" in route "%s" path "%s".',
                    $route->name,
                    $route->path,
                ));
            }

            $paramName = substr($normalizedPath, $openPos + 1, $closePos - $openPos - 1);

            if ($paramName === '' || str_contains($paramName, '{') || str_contains($paramName, '/')) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid parameter placeholder "{%s}" in route "%s" path "%s".',
                    $paramName,
                    $route->name,
                    $route->path,
                ));
            }

            if (isset($seenParams[$paramName])) {
                throw new InvalidArgumentException(sprintf(
                    'Duplicate route parameter "{%s}" in route "%s" path "%s".',
                    $paramName,
                    $route->name,
                    $route->path,
                ));
            }
            $seenParams[$paramName] = true;

            $requirement = $route->requirements[$paramName] ?? '[^/]+';
            if ($requirement === '') {
                throw new InvalidArgumentException(sprintf(
                    'Requirement for parameter "%s" in route "%s" must not be empty.',
                    $paramName,
                    $route->name,
                ));
            }

            $escapedRequirement = self::escapeDelimiter($requirement);

            $groupName = 'p' . $paramIndex;
            ++$paramIndex;
            $groups[$groupName] = $paramName;

            $regex .= sprintf('(?P<%s>%s)', $groupName, $escapedRequirement);
            $offset = $closePos + 1;
        }

        $regex .= '\z~';

        set_error_handler(static fn(): bool => true);
        try {
            $valid = preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }

        if (!$valid) {
            throw new InvalidArgumentException(sprintf(
                'Invalid route regex compiled for route "%s" path "%s".',
                $route->name,
                $route->path,
            ));
        }

        return [
            'regex' => $regex,
            'groups' => $groups,
        ];
    }

    private static function escapeDelimiter(string $requirement): string
    {
        $escaped = '';
        $isEscaped = false;
        $length = strlen($requirement);

        for ($index = 0; $index < $length; ++$index) {
            $char = $requirement[$index];

            if ($isEscaped) {
                $escaped .= $char;
                $isEscaped = false;
                continue;
            }

            if ($char === '\\') {
                $escaped .= $char;
                $isEscaped = true;
                continue;
            }

            if ($char === '~') {
                $escaped .= '\~';
                continue;
            }

            $escaped .= $char;
        }

        return $escaped;
    }

    /**
     * @param array<string, string> $groups
     * @param array<int|string, string> $matches
     * @return array<string, string>
     */
    private static function extractParams(array $groups, array $matches): array
    {
        $params = [];
        foreach ($groups as $groupName => $paramName) {
            if (isset($matches[$groupName])) {
                $params[$paramName] = rawurldecode($matches[$groupName]);
            }
        }

        return $params;
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use InvalidArgumentException;

/**
 * Safe-by-construction factory for session-authenticated HTTP routes.
 *
 * Always prepends the given session auth middleware service ID first in the
 * middleware stack and locks `meta['auth'] = 'session'`, preventing the footgun
 * where `meta['auth'] = 'session'` without a session auth middleware leaves a
 * route unauthenticated.
 */
final readonly class SessionRoute
{
    private function __construct() {}

    /**
     * Creates a session-authenticated GET route.
     *
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     */
    public static function get(
        string $name,
        string $path,
        callable|string $handler,
        string $sessionAuthMiddlewareId,
        array $middlewares = [],
        array $meta = [],
        array $requirements = [],
    ): Route {
        return self::session(
            name: $name,
            methods: ['GET'],
            path: $path,
            handler: $handler,
            sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
            middlewares: $middlewares,
            meta: $meta,
            requirements: $requirements,
        );
    }

    /**
     * Creates a session-authenticated POST route.
     *
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     */
    public static function post(
        string $name,
        string $path,
        callable|string $handler,
        string $sessionAuthMiddlewareId,
        array $middlewares = [],
        array $meta = [],
        array $requirements = [],
    ): Route {
        return self::session(
            name: $name,
            methods: ['POST'],
            path: $path,
            handler: $handler,
            sessionAuthMiddlewareId: $sessionAuthMiddlewareId,
            middlewares: $middlewares,
            meta: $meta,
            requirements: $requirements,
        );
    }

    /**
     * Creates a session-authenticated route for one or more HTTP methods.
     *
     * The session auth middleware is always placed first in the middleware stack
     * and `meta['auth']` is always locked to `'session'` (stripping any conflicting
     * `public` or `optional_auth` flags).
     *
     * @param list<string> $methods
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, mixed> $meta
     * @param array<string, string> $requirements
     */
    public static function session(
        string $name,
        array $methods,
        string $path,
        callable|string $handler,
        string $sessionAuthMiddlewareId,
        array $middlewares = [],
        array $meta = [],
        array $requirements = [],
    ): Route {
        $authMiddlewareId = trim($sessionAuthMiddlewareId);
        if ($authMiddlewareId === '') {
            throw new InvalidArgumentException('Session auth middleware service ID must not be empty.');
        }

        $resolvedMiddlewares = [$authMiddlewareId];
        foreach ($middlewares as $middleware) {
            if ($middleware === $authMiddlewareId) {
                continue;
            }

            $resolvedMiddlewares[] = $middleware;
        }

        $resolvedMeta = $meta;
        unset($resolvedMeta['public'], $resolvedMeta['optional_auth']);
        $resolvedMeta['auth'] = 'session';

        return new Route(
            name: $name,
            methods: $methods,
            path: $path,
            handler: $handler,
            middlewares: $resolvedMiddlewares,
            requirements: $requirements,
            meta: $resolvedMeta,
        );
    }
}

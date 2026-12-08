<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Closure;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use PhrameCms\Routing\SessionRoute;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SessionRouteTest extends TestCase
{
    public function testGetAlwaysEnforcesSessionAuthMiddlewareAndMeta(): void
    {
        $handler = static fn(ServerRequestInterface $request): ResponseInterface => new Response(200);

        $route = SessionRoute::get(
            name: 'portal.account.index',
            path: '/portal/account/{id}',
            handler: $handler,
            sessionAuthMiddlewareId: 'portal.session_auth',
            middlewares: ['portal.extra_middleware'],
            meta: ['feature' => 'account', 'public' => true, 'optional_auth' => true, 'auth' => 'bearer'],
            requirements: ['id' => '[a-z0-9]+'],
        );

        self::assertSame('portal.account.index', $route->name);
        self::assertSame(['GET'], $route->methods);
        self::assertSame('/portal/account/{id}', $route->path);
        self::assertInstanceOf(Closure::class, $route->handler);
        self::assertSame(['portal.session_auth', 'portal.extra_middleware'], $route->middlewares);
        self::assertSame(['feature' => 'account', 'auth' => 'session'], $route->meta);
        self::assertSame(['id' => '[a-z0-9]+'], $route->requirements);
        self::assertArrayNotHasKey('public', $route->meta);
        self::assertArrayNotHasKey('optional_auth', $route->meta);
    }

    public function testPostAlwaysEnforcesSessionAuthMiddlewareAndForwardsOptionalArguments(): void
    {
        $route = SessionRoute::post(
            name: 'portal.account.update',
            path: '/portal/account/{id}',
            handler: 'portal.account.controller',
            sessionAuthMiddlewareId: 'portal.session_auth',
            middlewares: ['portal.rate_limit'],
            meta: ['feature' => 'account', 'public' => true, 'optional_auth' => false],
            requirements: ['id' => '[0-9]+'],
        );

        self::assertSame('portal.account.update', $route->name);
        self::assertSame(['POST'], $route->methods);
        self::assertSame('/portal/account/{id}', $route->path);
        self::assertSame('portal.account.controller', $route->handler);
        self::assertSame(['portal.session_auth', 'portal.rate_limit'], $route->middlewares);
        self::assertSame(['feature' => 'account', 'auth' => 'session'], $route->meta);
        self::assertSame(['id' => '[0-9]+'], $route->requirements);
        self::assertArrayNotHasKey('public', $route->meta);
        self::assertArrayNotHasKey('optional_auth', $route->meta);
    }

    public function testSessionDeduplicatesSessionAuthMiddlewareAndPlacesItFirst(): void
    {
        $route = SessionRoute::session(
            name: 'portal.account.multi',
            methods: ['get', 'post'],
            path: '/portal/account/multi',
            handler: 'portal.account.controller',
            sessionAuthMiddlewareId: '  portal.session_auth  ',
            middlewares: ['first.mw', 'portal.session_auth', 'second.mw', 'portal.session_auth'],
            meta: ['scope' => 'member', 'public' => true, 'optional_auth' => true],
            requirements: ['section' => '[a-z]+'],
        );

        self::assertSame(['GET', 'POST'], $route->methods);
        self::assertSame(
            ['portal.session_auth', 'first.mw', 'second.mw'],
            $route->middlewares,
        );
        self::assertSame(['scope' => 'member', 'auth' => 'session'], $route->meta);
        self::assertSame(['section' => '[a-z]+'], $route->requirements);
    }

    public function testSessionUsesDefaultEmptyOptionalArguments(): void
    {
        $route = SessionRoute::get(
            name: 'portal.dashboard',
            path: '/portal',
            handler: 'portal.dashboard.controller',
            sessionAuthMiddlewareId: 'portal.session_auth',
        );

        self::assertSame(['portal.session_auth'], $route->middlewares);
        self::assertSame(['auth' => 'session'], $route->meta);
        self::assertSame([], $route->requirements);
    }

    public function testSessionRejectsEmptySessionAuthMiddlewareId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Session auth middleware service ID must not be empty.');

        SessionRoute::get(
            name: 'portal.invalid',
            path: '/portal/invalid',
            handler: 'portal.controller',
            sessionAuthMiddlewareId: '',
        );
    }

    public function testSessionRejectsWhitespaceOnlySessionAuthMiddlewareId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Session auth middleware service ID must not be empty.');

        SessionRoute::post(
            name: 'portal.invalid',
            path: '/portal/invalid',
            handler: 'portal.controller',
            sessionAuthMiddlewareId: '   ',
        );
    }
}

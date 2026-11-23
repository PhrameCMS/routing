<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Route;

final class RouteTest extends TestCase
{
    public function testConstructsWithServiceHandlerAndNormalizesMethods(): void
    {
        $route = new Route(
            name: 'content.show',
            methods: ['get', ' head '],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: 'api.controller.content.show',
            middlewares: ['auth.bearer', 'rate_limit'],
            requirements: ['id' => '[0-9a-f-]+'],
            meta: ['permission' => 'content.view', 'tags' => ['Content']],
        );

        self::assertSame('content.show', $route->name);
        self::assertSame(['GET', 'HEAD'], $route->methods);
        self::assertSame('/api/v1/content/{entity_type}/{bundle}/{id}', $route->path);
        self::assertSame('api.controller.content.show', $route->handler);
        self::assertSame(['auth.bearer', 'rate_limit'], $route->middlewares);
        self::assertSame(['id' => '[0-9a-f-]+'], $route->requirements);
        self::assertSame(['permission' => 'content.view', 'tags' => ['Content']], $route->meta);
    }

    public function testConstructsWithCallableHandlerAndDefaults(): void
    {
        $invokable = new class {
            public function __invoke(): string
            {
                return 'ok';
            }
        };

        $route = new Route(
            name: 'health',
            methods: ['GET'],
            path: '/health',
            handler: $invokable,
        );

        self::assertInstanceOf(Closure::class, $route->handler);
        self::assertSame('ok', ($route->handler)());
        self::assertSame([], $route->middlewares);
        self::assertSame([], $route->requirements);
        self::assertSame([], $route->meta);
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route name must not be empty.');

        new Route('   ', ['GET'], '/health', 'handler.service');
    }

    public function testRejectsEmptyPath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route path must not be empty.');

        new Route('health', ['GET'], '', 'handler.service');
    }

    public function testRejectsEmptyMethodsList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route must specify at least one HTTP method.');

        new Route('health', [], '/health', 'handler.service');
    }

    public function testRejectsEmptyMethodEntry(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route HTTP method must not be empty.');

        new Route('health', ['GET', '  '], '/health', 'handler.service');
    }

    public function testRejectsEmptyHandlerServiceId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route handler service ID must not be empty.');

        new Route('health', ['GET'], '/health', '   ');
    }
}

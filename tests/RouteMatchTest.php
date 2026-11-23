<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteMatch;

final class RouteMatchTest extends TestCase
{
    public function testHoldsMatchedRouteAndParams(): void
    {
        $route = new Route(
            name: 'user.show',
            methods: ['GET'],
            path: '/users/{id}',
            handler: 'user.show.handler',
        );

        $match = new RouteMatch($route, ['id' => '42']);

        self::assertSame($route, $match->route);
        self::assertSame(['id' => '42'], $match->params);
    }

    public function testDefaultsParamsToEmptyArray(): void
    {
        $route = new Route(
            name: 'home',
            methods: ['GET'],
            path: '/',
            handler: 'home.handler',
        );

        $match = new RouteMatch($route);

        self::assertSame([], $match->params);
    }
}

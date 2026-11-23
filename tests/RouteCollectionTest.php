<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;

final class RouteCollectionTest extends TestCase
{
    public function testAddGetHasAndAllPreserveRegistrationOrder(): void
    {
        $first = new Route('first', ['GET'], '/first', 'handler.first');
        $second = new Route('second', ['POST'], '/second', 'handler.second');

        $collection = new RouteCollection([$first]);
        $collection->add($second);

        self::assertTrue($collection->has('first'));
        self::assertTrue($collection->has('second'));
        self::assertFalse($collection->has('missing'));

        self::assertSame($first, $collection->get('first'));
        self::assertSame($second, $collection->get('second'));
        self::assertSame([$first, $second], $collection->all());
    }

    public function testRejectsDuplicateRouteNames(): void
    {
        $collection = new RouteCollection();
        $collection->add(new Route('users.index', ['GET'], '/users', 'handler.one'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate route name "users.index".');

        $collection->add(new Route('users.index', ['GET'], '/v2/users', 'handler.two'));
    }

    public function testThrowsWhenGettingUnknownRoute(): void
    {
        $collection = new RouteCollection();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route "missing" does not exist.');

        $collection->get('missing');
    }

    public function testRouteProviderRegistersRoutesIntoCollection(): void
    {
        $provider = new class implements RouteProviderInterface {
            public function registerRoutes(RouteCollection $routes): void
            {
                $routes->add(new Route('api.ping', ['GET'], '/api/ping', 'api.ping'));
            }
        };

        $collection = new RouteCollection();
        $provider->registerRoutes($collection);

        self::assertSame('phrame.route_provider', RouteProviderInterface::SERVICE_TAG);
        self::assertTrue($collection->has('api.ping'));
    }
}

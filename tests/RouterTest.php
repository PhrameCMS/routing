<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\Router;

final class RouterTest extends TestCase
{
    public function testMatchesStaticSingleParamMultiParamAndConstrainedRoutes(): void
    {
        $routes = new RouteCollection([
            new Route('home', ['GET'], '/', 'home.handler'),
            new Route('health', ['GET'], '/health', 'health.handler'),
            new Route('user.show', ['GET'], '/users/{id}', 'user.show'),
            new Route(
                name: 'content.show',
                methods: ['GET'],
                path: '/api/v1/content/{entity_type}/{bundle}/{id}',
                handler: 'content.show',
                requirements: ['id' => '[0-9a-f-]+'],
            ),
        ]);

        $router = new Router($routes);

        $home = $router->match('get', '/');
        self::assertSame('home', $home->route->name);
        self::assertSame([], $home->params);

        $health = $router->match('GET', '/health');
        self::assertSame('health', $health->route->name);
        self::assertSame([], $health->params);

        $user = $router->match('GET', '/users/alice');
        self::assertSame('user.show', $user->route->name);
        self::assertSame(['id' => 'alice'], $user->params);

        $content = $router->match('GET', '/api/v1/content/node/article/9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d');
        self::assertSame('content.show', $content->route->name);
        self::assertSame([
            'entity_type' => 'node',
            'bundle' => 'article',
            'id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d',
        ], $content->params);
    }

    public function testThrows404WhenRouteCollectionIsEmpty(): void
    {
        $router = new Router(new RouteCollection());

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('No route found for "GET /anything".');

        $router->match('GET', '/anything');
    }

    public function testMatchesParameterizedRouteWithStaticSuffix(): void
    {
        $routes = new RouteCollection([
            new Route('user.profile', ['GET'], '/users/{id}/profile', 'user.profile'),
        ]);

        $router = new Router($routes);
        $match = $router->match('GET', '/users/42/profile');

        self::assertSame('user.profile', $match->route->name);
        self::assertSame(['id' => '42'], $match->params);
    }

    public function testStaticRoutesTakePrecedenceOverParameterizedRoutesRegardlessOfOrder(): void
    {
        $routes = new RouteCollection([
            new Route('user.show', ['GET'], '/users/{id}', 'user.show'),
            new Route('user.me', ['GET'], '/users/me', 'user.me'),
        ]);

        $router = new Router($routes);
        $match = $router->match('GET', '/users/me');

        self::assertSame('user.me', $match->route->name);
        self::assertSame([], $match->params);
    }

    public function testDynamicRoutesMatchDeterministicallyInRegistrationOrder(): void
    {
        $routes = new RouteCollection([
            new Route('item.numeric', ['GET'], '/items/{id}', 'item.numeric', requirements: ['id' => '\d+']),
            new Route('item.slug', ['GET'], '/items/{slug}', 'item.slug'),
            new Route('item.fallback', ['GET'], '/items/{other}', 'item.fallback'),
        ]);

        $router = new Router($routes);

        $numericMatch = $router->match('GET', '/items/42');
        self::assertSame('item.numeric', $numericMatch->route->name);
        self::assertSame(['id' => '42'], $numericMatch->params);

        $slugMatch = $router->match('GET', '/items/hello-world');
        self::assertSame('item.slug', $slugMatch->route->name);
        self::assertSame(['slug' => 'hello-world'], $slugMatch->params);
    }

    public function testConstrainedParamRejectsNonMatchingInputWith404(): void
    {
        $routes = new RouteCollection([
            new Route(
                name: 'content.show',
                methods: ['GET'],
                path: '/api/v1/content/{entity_type}/{bundle}/{id}',
                handler: 'content.show',
                requirements: ['id' => '[0-9a-f-]+'],
            ),
        ]);

        $router = new Router($routes);

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('No route found for "GET /api/v1/content/node/article/NOT_HEX".');

        $router->match('GET', '/api/v1/content/node/article/NOT_HEX');
    }

    public function testEscapesStaticRegexMetacharactersInDynamicRoutes(): void
    {
        $routes = new RouteCollection([
            new Route('api.item', ['GET'], '/api/v1.0/items/{id}', 'api.item'),
        ]);

        $router = new Router($routes);

        self::assertSame('api.item', $router->match('GET', '/api/v1.0/items/7')->route->name);

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/api/v1X0/items/7');
    }

    public function testSupportsRequirementsContainingDelimiterTildeAndNestedGroups(): void
    {
        $routes = new RouteCollection([
            new Route(
                name: 'archive',
                methods: ['GET'],
                path: '/archive/{kind}/{range}',
                handler: 'archive.handler',
                requirements: [
                    'kind' => '(posts|pages)',
                    'range' => '[0-9]+~[0-9]+',
                ],
            ),
            new Route(
                name: 'tilde.leading',
                methods: ['GET'],
                path: '/leading/{val}',
                handler: 'tilde.leading',
                requirements: ['val' => '~[0-9]+'],
            ),
            new Route(
                name: 'tilde.already_escaped',
                methods: ['GET'],
                path: '/escaped/{val}',
                handler: 'tilde.already_escaped',
                requirements: ['val' => 'a\~b'],
            ),
            new Route(
                name: 'tilde.even_backslashes',
                methods: ['GET'],
                path: '/even/{val}',
                handler: 'tilde.even_backslashes',
                requirements: ['val' => 'a\\\\~b'],
            ),
            new Route(
                name: 'tilde.odd_backslashes',
                methods: ['GET'],
                path: '/odd/{val}',
                handler: 'tilde.odd_backslashes',
                requirements: ['val' => 'a\\\\\\~b'],
            ),
            new Route(
                name: 'tilde.four_backslashes',
                methods: ['GET'],
                path: '/four/{val}',
                handler: 'tilde.four_backslashes',
                requirements: ['val' => 'a\\\\\\\\~b'],
            ),
        ]);

        $router = new Router($routes);

        $match = $router->match('GET', '/archive/posts/2020~2026');
        self::assertSame('archive', $match->route->name);
        self::assertSame(['kind' => 'posts', 'range' => '2020~2026'], $match->params);

        $leading = $router->match('GET', '/leading/~42');
        self::assertSame('tilde.leading', $leading->route->name);
        self::assertSame(['val' => '~42'], $leading->params);

        $escaped = $router->match('GET', '/escaped/a~b');
        self::assertSame('tilde.already_escaped', $escaped->route->name);
        self::assertSame(['val' => 'a~b'], $escaped->params);

        $even = $router->match('GET', '/even/a\\~b');
        self::assertSame('tilde.even_backslashes', $even->route->name);
        self::assertSame(['val' => 'a\\~b'], $even->params);

        $odd = $router->match('GET', '/odd/a\\~b');
        self::assertSame('tilde.odd_backslashes', $odd->route->name);
        self::assertSame(['val' => 'a\\~b'], $odd->params);

        $four = $router->match('GET', '/four/a\\\\~b');
        self::assertSame('tilde.four_backslashes', $four->route->name);
        self::assertSame(['val' => 'a\\\\~b'], $four->params);

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/even/a~b');
    }

    public function testDynamicRouteAnchorsStartAndEndStrictly(): void
    {
        $routes = new RouteCollection([
            new Route(
                name: 'user.show',
                methods: ['GET'],
                path: '/users/{id}',
                handler: 'user.show',
                requirements: ['id' => '[0-9]+'],
            ),
        ]);

        $router = new Router($routes);

        self::assertSame(['id' => '42'], $router->match('GET', '/users/42')->params);

        foreach (["/users/42\n", "/extra/users/42", "\n/users/42"] as $invalidPath) {
            try {
                $router->match('GET', $invalidPath);
                self::fail(sprintf('Expected RouteNotFoundException for path %s.', json_encode($invalidPath, JSON_THROW_ON_ERROR)));
            } catch (RouteNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testNormalizesTrailingSlashesConsistently(): void
    {
        $routes = new RouteCollection([
            new Route('root', ['GET'], '/', 'root.handler'),
            new Route('users.index', ['GET'], '/users/', 'users.index'),
            new Route('users.show', ['GET'], 'users/{id}/', 'users.show'),
        ]);

        $router = new Router($routes);

        self::assertSame('root', $router->match('GET', '')->route->name);
        self::assertSame('root', $router->match('GET', '///')->route->name);
        self::assertSame('users.index', $router->match('GET', '/users')->route->name);
        self::assertSame('users.index', $router->match('GET', '/users///')->route->name);
        self::assertSame('users.index', $router->match('GET', 'users/')->route->name);

        $show = $router->match('GET', '/users/42/');
        self::assertSame('users.show', $show->route->name);
        self::assertSame(['id' => '42'], $show->params);
    }

    public function testUrlDecodesMatchedPathParametersSafely(): void
    {
        $routes = new RouteCollection([
            new Route('files.show', ['GET'], '/files/{folder}/{name}', 'files.show'),
        ]);

        $router = new Router($routes);

        $match = $router->match('GET', '/files/foo%2Fbar/hello%20world+v1%2B2.txt');

        self::assertSame('files.show', $match->route->name);
        self::assertSame([
            'folder' => 'foo/bar',
            'name' => 'hello world+v1+2.txt',
        ], $match->params);
    }

    public function testDifferentiates404And405WithAllAllowedMethods(): void
    {
        $routes = new RouteCollection([
            new Route('articles.list', ['GET', 'POST'], '/articles', 'articles.list'),
            new Route('articles.create', ['POST', 'PUT'], '/articles', 'articles.create'),
            new Route('articles.show', ['GET'], '/articles/{id}', 'articles.show'),
            new Route('articles.delete', ['DELETE'], '/articles/{id}', 'articles.delete'),
        ]);

        $router = new Router($routes);

        try {
            $router->match('PATCH', '/articles');
            self::fail('Expected MethodNotAllowedException for static route.');
        } catch (MethodNotAllowedException $exception) {
            self::assertSame(405, $exception->statusCode());
            self::assertSame(['GET', 'POST', 'PUT'], $exception->allowedMethods());
            self::assertSame(['Allow' => 'GET, POST, PUT'], $exception->headers());
            self::assertSame('PATCH', $exception->method());
            self::assertSame('/articles', $exception->path());
        }

        try {
            $router->match('POST', '/articles/42');
            self::fail('Expected MethodNotAllowedException for parameterized route.');
        } catch (MethodNotAllowedException $exception) {
            self::assertSame(405, $exception->statusCode());
            self::assertSame(['GET', 'DELETE'], $exception->allowedMethods());
            self::assertSame(['Allow' => 'GET, DELETE'], $exception->headers());
            self::assertSame('POST', $exception->method());
            self::assertSame('/articles/42', $exception->path());
        }

        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/unknown/path');
    }

    public function testHandlesHeadFallbackToGetAndExplicitHeadPrecedence(): void
    {
        $routes = new RouteCollection([
            new Route('ping.get', ['GET'], '/ping', 'ping.get'),
            new Route('custom.get', ['GET'], '/custom', 'custom.get'),
            new Route('custom.head', ['HEAD'], '/custom', 'custom.head'),
            new Route('items.get', ['GET'], '/items/{id}', 'items.get'),
            new Route('items.get.secondary', ['GET'], '/items/{slug}', 'items.get.secondary'),
            new Route('submit.post', ['POST'], '/submit', 'submit.post'),
        ]);

        $router = new Router($routes);

        self::assertSame('ping.get', $router->match(' head ', '/ping')->route->name);
        self::assertSame('custom.head', $router->match('HEAD', '/custom')->route->name);

        $dynamicHead = $router->match('HEAD', '/items/99');
        self::assertSame('items.get', $dynamicHead->route->name);
        self::assertSame(['id' => '99'], $dynamicHead->params);

        $this->expectException(MethodNotAllowedException::class);
        try {
            $router->match('HEAD', '/submit');
        } catch (MethodNotAllowedException $exception) {
            self::assertSame(['POST'], $exception->allowedMethods());
            throw $exception;
        }
    }

    public function testStaticHeadFallbackTakesPrecedenceOverDynamicExplicitHead(): void
    {
        $routes = new RouteCollection([
            new Route('items.dynamic.head', ['HEAD'], '/items/{id}', 'items.dynamic.head'),
            new Route('items.static.get', ['GET'], '/items/special', 'items.static.get'),
        ]);

        $router = new Router($routes);

        $match = $router->match('HEAD', '/items/special');
        self::assertSame('items.static.get', $match->route->name);
    }

    public function testReflectsRoutesAddedAfterRouterConstructionAndCachesAcrossMatches(): void
    {
        $firstRoute = new Route('first', ['GET'], '/first', 'first.handler');
        $otherRoute = new Route('other', ['GET'], '/other', 'other.handler');
        $routes = new RouteCollection([$firstRoute, $otherRoute]);

        $router = new Router($routes);
        self::assertSame($firstRoute, $router->match('GET', '/first')->route);
        self::assertSame($otherRoute, $router->match('GET', '/other')->route);

        $secondRoute = new Route('second', ['GET'], '/second/{id}', 'second.handler');
        $routes->add($secondRoute);

        $second = $router->match('GET', '/second/12');
        self::assertSame($secondRoute, $second->route);
        self::assertSame(['id' => '12'], $second->params);
    }

    public function testRejectsUnmatchedClosingBrace(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/id}', 'bad.handler'),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unmatched "}"');

        $router->match('GET', '/users/1');
    }

    public function testRejectsUnclosedOpeningBrace(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/{id', 'bad.handler'),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unclosed "{"');

        $router->match('GET', '/users/1');
    }

    public function testRejectsEmptyParameterPlaceholder(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/{}', 'bad.handler'),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid parameter placeholder "{}"');

        $router->match('GET', '/users/1');
    }

    public function testRejectsSlashInsideParameterPlaceholder(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/{a/b}', 'bad.handler'),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid parameter placeholder "{a/b}"');

        $router->match('GET', '/users/1');
    }

    public function testRejectsDuplicateParameterPlaceholder(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/{id}/posts/{id}', 'bad.handler'),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate route parameter "{id}"');

        $router->match('GET', '/users/1/posts/2');
    }

    public function testRejectsEmptyRequirementString(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/{id}', 'bad.handler', requirements: ['id' => '']),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Requirement for parameter "id" in route "bad" must not be empty.');

        $router->match('GET', '/users/1');
    }

    public function testRejectsInvalidRegexRequirement(): void
    {
        $router = new Router(new RouteCollection([
            new Route('bad', ['GET'], '/users/{id}', 'bad.handler', requirements: ['id' => '[unclosed']),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid route regex compiled for route "bad"');

        $router->match('GET', '/users/1');
    }
}

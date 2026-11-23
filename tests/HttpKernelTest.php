<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\Router;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use stdClass;

final class HttpKernelTest extends TestCase
{
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    public function testPublicSignaturesHaveNoNyholmCoupling(): void
    {
        $reflection = new ReflectionClass(HttpKernel::class);

        $handle = $reflection->getMethod('handle');
        $params = $handle->getParameters();
        self::assertCount(1, $params);
        self::assertInstanceOf(ReflectionNamedType::class, $params[0]->getType());
        self::assertSame(ServerRequestInterface::class, $params[0]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $handle->getReturnType());
        self::assertSame(ResponseInterface::class, $handle->getReturnType()->getName());
    }

    public function testEndToEndInProcessDispatchForAllStatusCodes(): void
    {
        $psr17 = $this->psr17;

        $routes = new RouteCollection([
            new Route(
                name: 'articles.show',
                methods: ['GET'],
                path: '/api/v1/articles/{id}',
                handler: static function (ServerRequestInterface $request) use ($psr17): ResponseInterface {
                    $route = $request->getAttribute(HttpKernel::ROUTE_ATTRIBUTE);
                    self::assertInstanceOf(Route::class, $route);
                    $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
                    self::assertIsArray($params);

                    $payload = json_encode([
                        'route' => $route->name,
                        'params' => $params,
                        'correlationId' => $request->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER),
                    ], JSON_THROW_ON_ERROR);

                    return $psr17->createResponse(200)
                        ->withHeader('Content-Type', 'application/json')
                        ->withBody($psr17->createStream($payload));
                },
            ),
            new Route(
                name: 'admin.secret',
                methods: ['POST'],
                path: '/api/v1/admin/secret',
                handler: static function (): ResponseInterface {
                    throw AuthorizationException::denied('actor:anon', 'admin.secret', ['admin.access']);
                },
            ),
            new Route(
                name: 'articles.create',
                methods: ['POST'],
                path: '/api/v1/articles',
                handler: static function (): ResponseInterface {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError('title', 'Title is required.', 'required'),
                    ]));
                },
            ),
            new Route(
                name: 'system.boom',
                methods: ['GET'],
                path: '/api/v1/boom',
                handler: static function (): ResponseInterface {
                    throw new RuntimeException('Internal connection string: postgres://user:pass@localhost/db');
                },
            ),
        ]);

        $router = new Router($routes);

        $kernelProd = new HttpKernel(
            router: $router,
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: false),
        );

        // 1. 200 JSON route
        $okResponse = $kernelProd->handle($psr17->createServerRequest('GET', '/api/v1/articles/42'));
        self::assertSame(200, $okResponse->getStatusCode());
        self::assertSame('application/json', $okResponse->getHeaderLine('Content-Type'));
        $okData = self::decodeJson((string) $okResponse->getBody());
        self::assertSame('articles.show', $okData['route']);
        self::assertSame(['id' => '42'], $okData['params']);
        self::assertNotSame('', $okResponse->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER));
        self::assertSame($okResponse->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER), $okData['correlationId']);

        // 2. 404 Not Found
        $notFoundResponse = $kernelProd->handle($psr17->createServerRequest('GET', '/api/v1/unknown'));
        self::assertSame(404, $notFoundResponse->getStatusCode());
        self::assertSame('application/problem+json', $notFoundResponse->getHeaderLine('Content-Type'));
        $notFoundData = self::decodeJson((string) $notFoundResponse->getBody());
        self::assertSame(404, $notFoundData['status']);
        self::assertSame('/api/v1/unknown', $notFoundData['instance']);

        // 3. 405 Method Not Allowed with Allow header
        $methodNotAllowedResponse = $kernelProd->handle($psr17->createServerRequest('DELETE', '/api/v1/articles/42'));
        self::assertSame(405, $methodNotAllowedResponse->getStatusCode());
        self::assertSame('application/problem+json', $methodNotAllowedResponse->getHeaderLine('Content-Type'));
        self::assertSame('GET', $methodNotAllowedResponse->getHeaderLine('Allow'));

        // 4. 403 AuthorizationException
        $forbiddenResponse = $kernelProd->handle($psr17->createServerRequest('POST', '/api/v1/admin/secret'));
        self::assertSame(403, $forbiddenResponse->getStatusCode());
        self::assertSame('application/problem+json', $forbiddenResponse->getHeaderLine('Content-Type'));
        $forbiddenData = self::decodeJson((string) $forbiddenResponse->getBody());
        self::assertSame(403, $forbiddenData['status']);
        self::assertSame('Forbidden', $forbiddenData['title']);

        // 5. 422 ValidationException with field errors
        $validationResponse = $kernelProd->handle($psr17->createServerRequest('POST', '/api/v1/articles'));
        self::assertSame(422, $validationResponse->getStatusCode());
        self::assertSame('application/problem+json', $validationResponse->getHeaderLine('Content-Type'));
        $validationData = self::decodeJson((string) $validationResponse->getBody());
        self::assertSame(422, $validationData['status']);
        self::assertSame([
            ['path' => 'title', 'message' => 'Title is required.', 'keyword' => 'required'],
        ], $validationData['errors']);

        // 6a. 500 with debug: false (masks internal details)
        $prodBoomResponse = $kernelProd->handle($psr17->createServerRequest('GET', '/api/v1/boom'));
        self::assertSame(500, $prodBoomResponse->getStatusCode());
        self::assertSame('application/problem+json', $prodBoomResponse->getHeaderLine('Content-Type'));
        $prodBoomBody = (string) $prodBoomResponse->getBody();
        self::assertStringNotContainsString('postgres://', $prodBoomBody);
        $prodBoomData = self::decodeJson($prodBoomBody);
        self::assertSame('An internal server error occurred.', $prodBoomData['detail']);
        self::assertArrayNotHasKey('trace', $prodBoomData);

        // 6b. 500 with debug: true (exposes exception message & trace)
        $kernelDebug = new HttpKernel(
            router: $router,
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: true),
        );
        $debugBoomResponse = $kernelDebug->handle($psr17->createServerRequest('GET', '/api/v1/boom'));
        self::assertSame(500, $debugBoomResponse->getStatusCode());
        $debugBoomData = self::decodeJson((string) $debugBoomResponse->getBody());
        self::assertSame('Internal connection string: postgres://user:pass@localhost/db', $debugBoomData['detail']);
        self::assertSame(RuntimeException::class, $debugBoomData['exception']);
        self::assertIsArray($debugBoomData['trace']);
    }

    public function testPropagatesIncomingCorrelationIdOrGeneratesValidUuid(): void
    {
        $psr17 = $this->psr17;
        $routes = new RouteCollection([
            new Route(
                name: 'ping',
                methods: ['GET'],
                path: '/ping',
                handler: static function (ServerRequestInterface $request) use ($psr17): ResponseInterface {
                    $correlationId = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
                    self::assertIsString($correlationId);

                    return $psr17->createResponse(200)
                        ->withBody($psr17->createStream($correlationId));
                },
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
        );

        // Incoming correlation ID is respected on 200 and 404
        $incomingRequest = $psr17->createServerRequest('GET', '/ping')
            ->withHeader('X-Correlation-Id', '  trace-abc-123  ');
        $responseWithIncoming = $kernel->handle($incomingRequest);
        self::assertSame('trace-abc-123', $responseWithIncoming->getHeaderLine('X-Correlation-Id'));
        self::assertSame('trace-abc-123', (string) $responseWithIncoming->getBody());

        $errorWithIncoming = $kernel->handle(
            $psr17->createServerRequest('GET', '/missing')->withHeader('X-Correlation-Id', 'err-corr-99'),
        );
        self::assertSame(404, $errorWithIncoming->getStatusCode());
        self::assertSame('err-corr-99', $errorWithIncoming->getHeaderLine('X-Correlation-Id'));

        // Missing or blank correlation ID generates a UUIDv4
        $generatedResponse = $kernel->handle($psr17->createServerRequest('GET', '/ping'));
        $generatedId = $generatedResponse->getHeaderLine('X-Correlation-Id');
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $generatedId,
        );
        self::assertSame($generatedId, (string) $generatedResponse->getBody());

        $blankResponse = $kernel->handle(
            $psr17->createServerRequest('GET', '/ping')->withHeader('X-Correlation-Id', '   '),
        );
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $blankResponse->getHeaderLine('X-Correlation-Id'),
        );
    }

    public function testExecutesGlobalAndRouteMiddlewaresAndResolvesContainerHandlers(): void
    {
        $psr17 = $this->psr17;

        $globalMiddleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $route = $request->getAttribute(HttpKernel::ROUTE_ATTRIBUTE);
                TestCase::assertInstanceOf(Route::class, $route);
                $response = $handler->handle($request->withAttribute('mw.order', ['global']));

                return $response->withHeader('X-Global', 'yes');
            }
        };

        $routeMiddleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                /** @var list<string> $order */
                $order = $request->getAttribute('mw.order', []);
                $order[] = 'route';
                $response = $handler->handle($request->withAttribute('mw.order', $order));

                return $response->withHeader('X-Route', 'yes');
            }
        };

        $psrHandler = new class ($psr17) implements RequestHandlerInterface {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                /** @var list<string> $order */
                $order = $request->getAttribute('mw.order', []);

                return $this->psr17->createResponse(200)
                    ->withBody($this->psr17->createStream(implode('>', $order)));
            }
        };

        $invokableHandler = new class ($psr17) {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function __invoke(ServerRequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(201)
                    ->withBody($this->psr17->createStream('invoked:' . $request->getUri()->getPath()));
            }
        };

        $builder = new ContainerBuilder();
        $builder->singleton('mw.route', static fn(): MiddlewareInterface => $routeMiddleware);
        $builder->singleton('handler.psr', static fn(): RequestHandlerInterface => $psrHandler);
        $builder->singleton('handler.invokable', static fn(): object => $invokableHandler);
        $container = $builder->build();

        $routes = new RouteCollection([
            new Route(
                name: 'psr.route',
                methods: ['GET'],
                path: '/psr',
                handler: 'handler.psr',
                middlewares: ['mw.route'],
            ),
            new Route(
                name: 'invokable.route',
                methods: ['POST'],
                path: '/invoke',
                handler: 'handler.invokable',
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
            container: $container,
            globalMiddlewares: [$globalMiddleware],
        );

        $psrResponse = $kernel->handle($psr17->createServerRequest('GET', '/psr'));
        self::assertSame(200, $psrResponse->getStatusCode());
        self::assertSame('global>route', (string) $psrResponse->getBody());
        self::assertSame('yes', $psrResponse->getHeaderLine('X-Global'));
        self::assertSame('yes', $psrResponse->getHeaderLine('X-Route'));

        $invokableResponse = $kernel->handle($psr17->createServerRequest('POST', '/invoke'));
        self::assertSame(201, $invokableResponse->getStatusCode());
        self::assertSame('invoked:/invoke', (string) $invokableResponse->getBody());
    }

    public function testHandlesInvalidContainerConfigurationAndBadHandlerReturnsAs500(): void
    {
        $psr17 = $this->psr17;

        $builder = new ContainerBuilder();
        $builder->singleton('bad.middleware', static fn(): object => new stdClass());
        $builder->singleton('bad.handler', static fn(): object => new stdClass());
        $container = $builder->build();

        $routes = new RouteCollection([
            new Route(name: 'bad.mw', methods: ['GET'], path: '/bad-mw', handler: static fn() => $psr17->createResponse(200), middlewares: ['bad.middleware']),
            new Route(name: 'bad.h', methods: ['GET'], path: '/bad-handler', handler: 'bad.handler'),
            new Route(
                name: 'bad.ret',
                methods: ['GET'],
                path: '/bad-return',
                handler: static fn(): string => 'not-a-response',
            ),
        ]);

        $kernelWithContainer = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: true),
            container: $container,
        );

        $res1 = $kernelWithContainer->handle($psr17->createServerRequest('GET', '/bad-mw'));
        self::assertSame(500, $res1->getStatusCode());
        self::assertStringContainsString('must implement', (string) $res1->getBody());

        $res2 = $kernelWithContainer->handle($psr17->createServerRequest('GET', '/bad-handler'));
        self::assertSame(500, $res2->getStatusCode());
        self::assertStringContainsString('must implement', (string) $res2->getBody());

        $res3 = $kernelWithContainer->handle($psr17->createServerRequest('GET', '/bad-return'));
        self::assertSame(500, $res3->getStatusCode());
        self::assertStringContainsString('must return an instance of', (string) $res3->getBody());

        $kernelWithoutContainer = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: true),
        );

        $res4 = $kernelWithoutContainer->handle($psr17->createServerRequest('GET', '/bad-mw'));
        self::assertSame(500, $res4->getStatusCode());
        self::assertStringContainsString('without a container', (string) $res4->getBody());

        $res5 = $kernelWithoutContainer->handle($psr17->createServerRequest('GET', '/bad-handler'));
        self::assertSame(500, $res5->getStatusCode());
        self::assertStringContainsString('without a container', (string) $res5->getBody());
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}

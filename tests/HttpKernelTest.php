<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Logging\AmbientLogContextStore;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RouteMatch;
use PhrameCms\Routing\Router;
use PhrameCms\Routing\Tests\Support\RecordingLoggerChannelFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use stdClass;
use Throwable;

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
        $methodNotAllowedData = self::decodeJson((string) $methodNotAllowedResponse->getBody());
        self::assertSame(['GET'], $methodNotAllowedData['allowed_methods']);
        self::assertArrayNotHasKey('allowedMethods', $methodNotAllowedData);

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
        self::assertSame([
            'title' => ['Title is required.'],
        ], $validationData['errors_by_path']);
        self::assertArrayNotHasKey('errorsByPath', $validationData);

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

    public function testConstructorLoggingParametersAreOptionalAndProperlyTyped(): void
    {
        $reflection = new ReflectionClass(HttpKernel::class);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);

        $params = $constructor->getParameters();
        self::assertCount(7, $params);

        self::assertSame('loggerFactory', $params[4]->getName());
        self::assertTrue($params[4]->isOptional());
        self::assertNull($params[4]->getDefaultValue());
        self::assertInstanceOf(ReflectionNamedType::class, $params[4]->getType());
        self::assertSame(LoggerChannelFactoryInterface::class, $params[4]->getType()->getName());
        self::assertTrue($params[4]->getType()->allowsNull());

        self::assertSame('logContext', $params[5]->getName());
        self::assertTrue($params[5]->isOptional());
        self::assertNull($params[5]->getDefaultValue());
        self::assertInstanceOf(ReflectionNamedType::class, $params[5]->getType());
        self::assertSame(LogContextStoreInterface::class, $params[5]->getType()->getName());
        self::assertTrue($params[5]->getType()->allowsNull());

        self::assertSame('logHttp4xx', $params[6]->getName());
        self::assertTrue($params[6]->isOptional());
        self::assertFalse($params[6]->getDefaultValue());
        self::assertInstanceOf(ReflectionNamedType::class, $params[6]->getType());
        self::assertSame('bool', $params[6]->getType()->getName());
    }

    public function testUnhandledRuntimeExceptionLogsErrorWithAmbientContextAndReturnsProblemDetails(): void
    {
        $psr17 = $this->psr17;
        $logContext = new AmbientLogContextStore();
        $factory = new RecordingLoggerChannelFactory($logContext);

        $boomException = new RuntimeException('Database connection failed');
        $unavailableException = new HttpException(503, 'Service unavailable');

        $routes = new RouteCollection([
            new Route(
                name: 'system.boom',
                methods: ['POST'],
                path: '/api/v1/boom',
                handler: static function () use ($boomException): ResponseInterface {
                    throw $boomException;
                },
            ),
            new Route(
                name: 'system.unavailable',
                methods: ['GET'],
                path: '/api/v1/unavailable',
                handler: static function () use ($unavailableException): ResponseInterface {
                    throw $unavailableException;
                },
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: false),
            loggerFactory: $factory,
            logContext: $logContext,
            logHttp4xx: true,
        );

        $response = $kernel->handle(
            $psr17->createServerRequest('POST', '/api/v1/boom')
                ->withHeader('X-Correlation-Id', 'corr-500'),
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('corr-500', $response->getHeaderLine('X-Correlation-Id'));
        self::assertAmbientContext([], $logContext);

        self::assertCount(2, $factory->entries);

        $errorEntry = $factory->entries[0];
        self::assertSame('routing', $errorEntry['channel']);
        self::assertSame('error', $errorEntry['level']);
        self::assertSame('Unhandled exception in HTTP request.', $errorEntry['message']);
        self::assertSame($boomException, $errorEntry['context']['exception']);
        self::assertSame(500, $errorEntry['context']['status']);
        self::assertSame('POST', $errorEntry['context']['http_method']);
        self::assertSame('/api/v1/boom', $errorEntry['context']['http_path']);
        self::assertSame('system.boom', $errorEntry['context']['route']);
        self::assertSame([
            'correlation_id' => 'corr-500',
            'transport' => 'http',
            'http_method' => 'POST',
            'http_path' => '/api/v1/boom',
            'route' => 'system.boom',
        ], $errorEntry['ambient']);

        $completionEntry = $factory->entries[1];
        self::assertSame('routing', $completionEntry['channel']);
        self::assertSame('debug', $completionEntry['level']);
        self::assertSame('HTTP request completed.', $completionEntry['message']);
        self::assertSame(500, $completionEntry['context']['status']);
        self::assertIsFloat($completionEntry['context']['duration_ms']);
        self::assertGreaterThanOrEqual(0.0, $completionEntry['context']['duration_ms']);
        self::assertLessThan(60_000.0, $completionEntry['context']['duration_ms']);
        self::assertSame($errorEntry['ambient'], $completionEntry['ambient']);

        // 503 HttpException also logs at error and does not emit info even when logHttp4xx is true
        $factory->reset();
        $res503 = $kernel->handle(
            $psr17->createServerRequest('GET', '/api/v1/unavailable')
                ->withHeader('X-Correlation-Id', 'corr-503'),
        );
        self::assertSame(503, $res503->getStatusCode());
        self::assertCount(2, $factory->entries);
        self::assertSame('error', $factory->entries[0]['level']);
        self::assertSame($unavailableException, $factory->entries[0]['context']['exception']);
        self::assertSame(503, $factory->entries[0]['context']['status']);
        self::assertSame('system.unavailable', $factory->entries[0]['context']['route']);
        self::assertSame('debug', $factory->entries[1]['level']);
        self::assertSame(503, $factory->entries[1]['context']['status']);

        // Pre-match exception from Router logs error with route = null and active ambient context
        $factory->reset();
        $preMatchException = new RuntimeException('Router exploded');
        $failingRouter = new class ($preMatchException) implements RouterInterface {
            public function __construct(private readonly RuntimeException $exception) {}

            public function match(string $method, string $path): RouteMatch
            {
                throw $this->exception;
            }
        };

        $failingKernel = new HttpKernel(
            router: $failingRouter,
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
            loggerFactory: $factory,
            logContext: $logContext,
        );

        $preMatchResponse = $failingKernel->handle(
            $psr17->createServerRequest('GET', '/pre-match-fail')
                ->withHeader('X-Correlation-Id', 'corr-pre'),
        );
        self::assertSame(500, $preMatchResponse->getStatusCode());
        self::assertCount(2, $factory->entries);
        self::assertSame('error', $factory->entries[0]['level']);
        self::assertSame($preMatchException, $factory->entries[0]['context']['exception']);
        self::assertNull($factory->entries[0]['context']['route']);
        self::assertSame([
            'correlation_id' => 'corr-pre',
            'transport' => 'http',
            'http_method' => 'GET',
            'http_path' => '/pre-match-fail',
        ], $factory->entries[0]['ambient']);
        self::assertAmbientContext([], $logContext);
    }

    public function test404And405RetainAmbientContextAndDoNotLogAtError(): void
    {
        $psr17 = $this->psr17;
        $logContext = new AmbientLogContextStore();
        $factory = new RecordingLoggerChannelFactory($logContext);

        $badRequestException = new HttpException(400, 'Malformed payload');

        $routes = new RouteCollection([
            new Route(
                name: 'articles.show',
                methods: ['GET'],
                path: '/api/v1/articles/{id}',
                handler: static fn(): ResponseInterface => $psr17->createResponse(200),
            ),
            new Route(
                name: 'client.bad_request',
                methods: ['POST'],
                path: '/api/v1/bad-request',
                handler: static function () use ($badRequestException): ResponseInterface {
                    throw $badRequestException;
                },
            ),
            new Route(
                name: 'client.unauth',
                methods: ['GET'],
                path: '/api/v1/unauth',
                handler: static function (): ResponseInterface {
                    throw new HttpException(401, 'Unauthorized');
                },
            ),
            new Route(
                name: 'client.not_acceptable',
                methods: ['GET'],
                path: '/api/v1/not-acceptable',
                handler: static function (): ResponseInterface {
                    throw new HttpException(406, 'Not acceptable');
                },
            ),
            new Route(
                name: 'client.499',
                methods: ['GET'],
                path: '/api/v1/client-499',
                handler: static function (): ResponseInterface {
                    throw new HttpException(499, 'Client closed');
                },
            ),
            new Route(
                name: 'client.399',
                methods: ['GET'],
                path: '/api/v1/client-399',
                handler: static function (): ResponseInterface {
                    throw new HttpException(399, 'Redirect edge');
                },
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
            loggerFactory: $factory,
            logContext: $logContext,
            logHttp4xx: false,
        );

        // 404 RouteNotFoundException: retains ambient context, no error/info log, only debug completion
        $res404 = $kernel->handle(
            $psr17->createServerRequest('GET', '/api/v1/missing')
                ->withHeader('X-Correlation-Id', 'corr-404'),
        );
        self::assertSame(404, $res404->getStatusCode());
        self::assertCount(1, $factory->entries);
        self::assertSame('routing', $factory->entries[0]['channel']);
        self::assertSame('debug', $factory->entries[0]['level']);
        self::assertSame('HTTP request completed.', $factory->entries[0]['message']);
        self::assertSame(404, $factory->entries[0]['context']['status']);
        self::assertIsFloat($factory->entries[0]['context']['duration_ms']);
        self::assertSame([
            'correlation_id' => 'corr-404',
            'transport' => 'http',
            'http_method' => 'GET',
            'http_path' => '/api/v1/missing',
        ], $factory->entries[0]['ambient']);
        self::assertAmbientContext([], $logContext);

        // 405 MethodNotAllowedException: logs at debug (not error, not info), retains ambient context
        $factory->reset();
        $res405 = $kernel->handle(
            $psr17->createServerRequest('DELETE', '/api/v1/articles/42')
                ->withHeader('X-Correlation-Id', 'corr-405'),
        );
        self::assertSame(405, $res405->getStatusCode());
        self::assertCount(2, $factory->entries);

        self::assertSame('routing', $factory->entries[0]['channel']);
        self::assertSame('debug', $factory->entries[0]['level']);
        self::assertSame('HTTP client error exception.', $factory->entries[0]['message']);
        self::assertInstanceOf(MethodNotAllowedException::class, $factory->entries[0]['context']['exception']);
        self::assertSame(405, $factory->entries[0]['context']['status']);
        self::assertSame('DELETE', $factory->entries[0]['context']['http_method']);
        self::assertSame('/api/v1/articles/42', $factory->entries[0]['context']['http_path']);
        self::assertNull($factory->entries[0]['context']['route']);
        self::assertSame([
            'correlation_id' => 'corr-405',
            'transport' => 'http',
            'http_method' => 'DELETE',
            'http_path' => '/api/v1/articles/42',
        ], $factory->entries[0]['ambient']);

        self::assertSame('debug', $factory->entries[1]['level']);
        self::assertSame('HTTP request completed.', $factory->entries[1]['message']);
        self::assertSame(405, $factory->entries[1]['context']['status']);
        self::assertSame($factory->entries[0]['ambient'], $factory->entries[1]['ambient']);
        self::assertAmbientContext([], $logContext);

        // 400 HttpException: logs at debug (not error, not info) with matched route
        $factory->reset();
        $res400 = $kernel->handle(
            $psr17->createServerRequest('POST', '/api/v1/bad-request')
                ->withHeader('X-Correlation-Id', 'corr-400'),
        );
        self::assertSame(400, $res400->getStatusCode());
        self::assertCount(2, $factory->entries);
        self::assertSame('debug', $factory->entries[0]['level']);
        self::assertSame('HTTP client error exception.', $factory->entries[0]['message']);
        self::assertSame($badRequestException, $factory->entries[0]['context']['exception']);
        self::assertSame(400, $factory->entries[0]['context']['status']);
        self::assertSame('POST', $factory->entries[0]['context']['http_method']);
        self::assertSame('/api/v1/bad-request', $factory->entries[0]['context']['http_path']);
        self::assertSame('client.bad_request', $factory->entries[0]['context']['route']);
        self::assertSame('debug', $factory->entries[1]['level']);
        self::assertSame(400, $factory->entries[1]['context']['status']);

        // Boundary client/non-400/405 exceptions (399, 401, 406, 499) emit only completion debug when logHttp4xx is false
        foreach ([
            '/api/v1/client-399' => 399,
            '/api/v1/unauth' => 401,
            '/api/v1/not-acceptable' => 406,
            '/api/v1/client-499' => 499,
        ] as $path => $expectedStatus) {
            $factory->reset();
            $res = $kernel->handle($psr17->createServerRequest('GET', $path));
            self::assertSame($expectedStatus, $res->getStatusCode());
            self::assertCount(1, $factory->entries, sprintf('Expected only completion log for status %d.', $expectedStatus));
            self::assertSame('debug', $factory->entries[0]['level']);
            self::assertSame('HTTP request completed.', $factory->entries[0]['message']);
            self::assertSame($expectedStatus, $factory->entries[0]['context']['status']);
        }
    }

    public function testLogHttp4xxFlagControlsInfoLoggingFor4xxExceptionsAndResponses(): void
    {
        $psr17 = $this->psr17;
        $logContext = new AmbientLogContextStore();
        $factory = new RecordingLoggerChannelFactory($logContext);

        $badRequestException = new HttpException(400, 'Invalid syntax');

        $routes = new RouteCollection([
            new Route(
                name: 'articles.show',
                methods: ['GET'],
                path: '/api/v1/articles/{id}',
                handler: static fn(): ResponseInterface => $psr17->createResponse(200),
            ),
            new Route(
                name: 'err.400',
                methods: ['POST'],
                path: '/api/v1/err-400',
                handler: static function () use ($badRequestException): ResponseInterface {
                    throw $badRequestException;
                },
            ),
            new Route(
                name: 'err.403',
                methods: ['POST'],
                path: '/api/v1/err-403',
                handler: static function (): ResponseInterface {
                    throw AuthorizationException::denied('actor:1', 'op.test', ['perm.x']);
                },
            ),
            new Route(
                name: 'err.422',
                methods: ['POST'],
                path: '/api/v1/err-422',
                handler: static function (): ResponseInterface {
                    throw ValidationException::fromResult(ValidationResult::invalid([
                        new ValidationError('field', 'Required.', 'required'),
                    ]));
                },
            ),
            new Route(
                name: 'direct.399',
                methods: ['GET'],
                path: '/api/v1/direct-399',
                handler: static fn(): ResponseInterface => $psr17->createResponse(399),
            ),
            new Route(
                name: 'direct.400',
                methods: ['GET'],
                path: '/api/v1/direct-400',
                handler: static fn(): ResponseInterface => $psr17->createResponse(400),
            ),
            new Route(
                name: 'direct.499',
                methods: ['GET'],
                path: '/api/v1/direct-499',
                handler: static fn(): ResponseInterface => $psr17->createResponse(499),
            ),
            new Route(
                name: 'direct.500',
                methods: ['GET'],
                path: '/api/v1/direct-500',
                handler: static fn(): ResponseInterface => $psr17->createResponse(500),
            ),
        ]);

        $router = new Router($routes);
        $responder = new ProblemDetailsResponder($psr17, $psr17);

        // When logHttp4xx = true
        $kernelLog4xx = new HttpKernel(
            router: $router,
            problemDetailsResponder: $responder,
            loggerFactory: $factory,
            logContext: $logContext,
            logHttp4xx: true,
        );

        // 404 -> 1 info + 1 debug completion
        $factory->reset();
        $kernelLog4xx->handle($psr17->createServerRequest('GET', '/api/v1/not-here')->withHeader('X-Correlation-Id', 'c-404'));
        self::assertCount(2, $factory->entries);
        self::assertSame('info', $factory->entries[0]['level']);
        self::assertSame('HTTP client error response.', $factory->entries[0]['message']);
        self::assertSame([
            'status' => 404,
            'http_method' => 'GET',
            'http_path' => '/api/v1/not-here',
            'route' => null,
        ], $factory->entries[0]['context']);
        self::assertSame('c-404', $factory->entries[0]['ambient']['correlation_id']);
        self::assertSame('debug', $factory->entries[1]['level']);

        // 405 -> exactly 1 info (with exception, NOT double-logged) + 1 debug completion
        $factory->reset();
        $kernelLog4xx->handle($psr17->createServerRequest('DELETE', '/api/v1/articles/9')->withHeader('X-Correlation-Id', 'c-405'));
        self::assertCount(2, $factory->entries);
        self::assertSame('info', $factory->entries[0]['level']);
        self::assertSame('HTTP client error exception.', $factory->entries[0]['message']);
        self::assertInstanceOf(MethodNotAllowedException::class, $factory->entries[0]['context']['exception']);
        self::assertSame(405, $factory->entries[0]['context']['status']);
        self::assertSame('DELETE', $factory->entries[0]['context']['http_method']);
        self::assertSame('/api/v1/articles/9', $factory->entries[0]['context']['http_path']);
        self::assertNull($factory->entries[0]['context']['route']);
        self::assertSame('debug', $factory->entries[1]['level']);

        // 400 exception -> exactly 1 info (with exception) + 1 debug completion
        $factory->reset();
        $kernelLog4xx->handle($psr17->createServerRequest('POST', '/api/v1/err-400'));
        self::assertCount(2, $factory->entries);
        self::assertSame('info', $factory->entries[0]['level']);
        self::assertSame('HTTP client error exception.', $factory->entries[0]['message']);
        self::assertSame($badRequestException, $factory->entries[0]['context']['exception']);
        self::assertSame(400, $factory->entries[0]['context']['status']);
        self::assertSame('err.400', $factory->entries[0]['context']['route']);
        self::assertSame('debug', $factory->entries[1]['level']);

        // Direct 400 and 499 responses -> 1 info + 1 debug completion
        foreach (['/api/v1/direct-400' => [400, 'direct.400'], '/api/v1/direct-499' => [499, 'direct.499']] as $path => [$status, $routeName]) {
            $factory->reset();
            $kernelLog4xx->handle($psr17->createServerRequest('GET', $path));
            self::assertCount(2, $factory->entries);
            self::assertSame('info', $factory->entries[0]['level']);
            self::assertSame('HTTP client error response.', $factory->entries[0]['message']);
            self::assertSame([
                'status' => $status,
                'http_method' => 'GET',
                'http_path' => $path,
                'route' => $routeName,
            ], $factory->entries[0]['context']);
            self::assertSame('debug', $factory->entries[1]['level']);
        }

        // 403 and 422 exceptions -> 1 info + 1 debug completion
        foreach (['/api/v1/err-403' => [403, 'err.403'], '/api/v1/err-422' => [422, 'err.422']] as $path => [$status, $routeName]) {
            $factory->reset();
            $kernelLog4xx->handle($psr17->createServerRequest('POST', $path));
            self::assertCount(2, $factory->entries);
            self::assertSame('info', $factory->entries[0]['level']);
            self::assertSame($status, $factory->entries[0]['context']['status']);
            self::assertSame($routeName, $factory->entries[0]['context']['route']);
            self::assertSame('debug', $factory->entries[1]['level']);
        }

        // Non-4xx responses (200, 399, direct 500) -> 0 info, only 1 debug completion
        foreach (['/api/v1/articles/1' => 200, '/api/v1/direct-399' => 399, '/api/v1/direct-500' => 500] as $path => $status) {
            $factory->reset();
            $kernelLog4xx->handle($psr17->createServerRequest('GET', $path));
            self::assertCount(1, $factory->entries, sprintf('Status %d must not log info.', $status));
            self::assertSame('debug', $factory->entries[0]['level']);
            self::assertSame($status, $factory->entries[0]['context']['status']);
        }

        // When logHttp4xx = false -> 4xx responses/403/422 do NOT log at info
        $kernelSilent4xx = new HttpKernel(
            router: $router,
            problemDetailsResponder: $responder,
            loggerFactory: $factory,
            logContext: $logContext,
            logHttp4xx: false,
        );

        foreach ([
            ['GET', '/api/v1/direct-400'],
            ['POST', '/api/v1/err-403'],
            ['POST', '/api/v1/err-422'],
            ['GET', '/api/v1/not-here'],
        ] as [$method, $path]) {
            $factory->reset();
            $kernelSilent4xx->handle($psr17->createServerRequest($method, $path));
            self::assertCount(1, $factory->entries);
            self::assertSame('debug', $factory->entries[0]['level']);
        }
    }

    public function testRequestCompletionEmitsDebugTimingAndPreservesAmbientContextInMiddlewareAndHandler(): void
    {
        $psr17 = $this->psr17;
        $logContext = new AmbientLogContextStore();
        $factory = new RecordingLoggerChannelFactory($logContext);

        /** @var array<string, string|int|float|bool> $middlewareAmbient */
        $middlewareAmbient = [];
        /** @var array<string, string|int|float|bool> $handlerAmbient */
        $handlerAmbient = [];

        $globalMiddleware = new class ($logContext, $middlewareAmbient) implements MiddlewareInterface {
            /**
             * @param array<string, string|int|float|bool> $captured
             */
            public function __construct(
                private readonly LogContextStoreInterface $logContext,
                private array &$captured,
            ) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $this->captured = $this->logContext->all();

                return $handler->handle($request);
            }
        };

        $routes = new RouteCollection([
            new Route(
                name: 'timing.test',
                methods: ['GET'],
                path: '/api/v1/timing',
                handler: static function () use ($psr17, $logContext, &$handlerAmbient): ResponseInterface {
                    $handlerAmbient = $logContext->all();
                    usleep(1000);

                    return $psr17->createResponse(200);
                },
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
            globalMiddlewares: [$globalMiddleware],
            loggerFactory: $factory,
            logContext: $logContext,
        );

        $response = $kernel->handle(
            $psr17->createServerRequest('GET', '/api/v1/timing')
                ->withHeader('X-Correlation-Id', 'corr-timing'),
        );

        self::assertSame(200, $response->getStatusCode());

        $expectedAmbient = [
            'correlation_id' => 'corr-timing',
            'transport' => 'http',
            'http_method' => 'GET',
            'http_path' => '/api/v1/timing',
            'route' => 'timing.test',
        ];
        self::assertSame($expectedAmbient, $middlewareAmbient);
        self::assertSame($expectedAmbient, $handlerAmbient);
        self::assertAmbientContext([], $logContext);

        self::assertCount(1, $factory->entries);
        $completion = $factory->entries[0];
        self::assertSame('routing', $completion['channel']);
        self::assertSame('debug', $completion['level']);
        self::assertSame('HTTP request completed.', $completion['message']);
        self::assertSame(200, $completion['context']['status']);
        self::assertIsFloat($completion['context']['duration_ms']);
        self::assertGreaterThanOrEqual(0.5, $completion['context']['duration_ms']);
        self::assertLessThan(5_000.0, $completion['context']['duration_ms']);
        self::assertSame($expectedAmbient, $completion['ambient']);
    }

    public function testAmbientContextIsRestoredWithZeroLeakageAcrossSequentialAndPrePopulatedScopes(): void
    {
        $psr17 = $this->psr17;
        $logContext = new AmbientLogContextStore();
        $factory = new RecordingLoggerChannelFactory($logContext);

        $routes = new RouteCollection([
            new Route(
                name: 'articles.show',
                methods: ['GET'],
                path: '/api/v1/articles/{id}',
                handler: static fn(): ResponseInterface => $psr17->createResponse(200),
            ),
            new Route(
                name: 'system.boom',
                methods: ['GET'],
                path: '/api/v1/boom',
                handler: static function (): ResponseInterface {
                    throw new RuntimeException('Boom');
                },
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
            loggerFactory: $factory,
            logContext: $logContext,
        );

        // Sequential request 1: matched route sets 'route'
        $kernel->handle($psr17->createServerRequest('GET', '/api/v1/articles/1')->withHeader('X-Correlation-Id', 'req-1'));
        self::assertAmbientContext([], $logContext);

        // Sequential request 2: unmatched 404 must NOT inherit 'route' or 'correlation_id' from request 1
        $factory->reset();
        $kernel->handle($psr17->createServerRequest('GET', '/unknown')->withHeader('X-Correlation-Id', 'req-2'));
        self::assertAmbientContext([], $logContext);
        self::assertCount(1, $factory->entries);
        self::assertSame([
            'correlation_id' => 'req-2',
            'transport' => 'http',
            'http_method' => 'GET',
            'http_path' => '/unknown',
        ], $factory->entries[0]['ambient']);

        // Pre-existing outer context is restored verbatim after both 200 and 500 requests
        $logContext->set('transport', 'cli');
        $logContext->set('correlation_id', 'outer-corr');
        $logContext->set('custom_key', 'preserve-me');

        $expectedOuter = [
            'transport' => 'cli',
            'correlation_id' => 'outer-corr',
            'custom_key' => 'preserve-me',
        ];

        $kernel->handle($psr17->createServerRequest('GET', '/api/v1/articles/2')->withHeader('X-Correlation-Id', 'inner-200'));
        self::assertAmbientContext($expectedOuter, $logContext);

        $kernel->handle($psr17->createServerRequest('GET', '/api/v1/boom')->withHeader('X-Correlation-Id', 'inner-500'));
        self::assertAmbientContext($expectedOuter, $logContext);
    }

    public function testSensitiveHeadersAreNeverLoggedOrStoredInAmbientContext(): void
    {
        $psr17 = $this->psr17;
        $logContext = new AmbientLogContextStore();
        $factory = new RecordingLoggerChannelFactory($logContext);

        $routes = new RouteCollection([
            new Route(
                name: 'secure.ok',
                methods: ['GET'],
                path: '/api/v1/secure',
                handler: static fn(): ResponseInterface => $psr17->createResponse(200),
            ),
            new Route(
                name: 'secure.fail',
                methods: ['GET'],
                path: '/api/v1/secure-fail',
                handler: static function (): ResponseInterface {
                    throw new RuntimeException('Safe error');
                },
            ),
        ]);

        $kernel = new HttpKernel(
            router: new Router($routes),
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17),
            loggerFactory: $factory,
            logContext: $logContext,
            logHttp4xx: true,
        );

        foreach (['/api/v1/secure', '/api/v1/secure-fail', '/api/v1/missing'] as $path) {
            $request = $psr17->createServerRequest('GET', $path)
                ->withHeader('Authorization', 'Bearer super-secret-jwt-token')
                ->withHeader('Cookie', 'phrame_session=super-secret-cookie');

            $kernel->handle($request);
        }

        self::assertNotEmpty($factory->entries);
        foreach ($factory->entries as $entry) {
            $serialized = json_encode([
                'message' => $entry['message'],
                'context' => array_map(
                    static fn(mixed $v): mixed => $v instanceof Throwable ? $v->getMessage() : $v,
                    $entry['context'],
                ),
                'ambient' => $entry['ambient'],
            ], JSON_THROW_ON_ERROR);

            self::assertStringNotContainsString('super-secret-jwt-token', $serialized);
            self::assertStringNotContainsString('super-secret-cookie', $serialized);
            self::assertStringNotContainsString('Authorization', $serialized);
            self::assertStringNotContainsString('Cookie', $serialized);
        }
    }

    /**
     * @param array<string, string|int|float|bool> $expected
     */
    private static function assertAmbientContext(array $expected, LogContextStoreInterface $logContext): void
    {
        self::assertSame($expected, $logContext->all());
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

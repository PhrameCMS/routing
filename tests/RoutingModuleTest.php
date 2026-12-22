<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Routing\Contract\NotFoundHandlerInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Routing\Tests\Support\RecordingLoggerChannelFactory;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use stdClass;

final class RoutingModuleTest extends TestCase
{
    public function testBootsInsideKernelAndDiscoversMultipleRouteProvidersAndGlobalMiddlewares(): void
    {
        $psr17 = new Psr17Factory();

        $providerOne = new class ($psr17) implements RouteProviderInterface {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function registerRoutes(RouteCollection $routes): void
            {
                $routes->add(new Route(
                    name: 'health.check',
                    methods: ['GET'],
                    path: '/health',
                    handler: fn(): ResponseInterface => $this->psr17->createResponse(200)
                        ->withHeader('Content-Type', 'application/json')
                        ->withBody($this->psr17->createStream('{"status":"ok"}')),
                ));
            }
        };

        $providerTwo = new class ($psr17) implements RouteProviderInterface {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function registerRoutes(RouteCollection $routes): void
            {
                $routes->add(new Route(
                    name: 'content.item',
                    methods: ['GET'],
                    path: '/api/v1/content/{type}/{id}',
                    handler: function (ServerRequestInterface $request): ResponseInterface {
                        /** @var array<string, string> $params */
                        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, []);
                        $payload = json_encode($params, JSON_THROW_ON_ERROR);

                        return $this->psr17->createResponse(200)
                            ->withHeader('Content-Type', 'application/json')
                            ->withBody($this->psr17->createStream($payload));
                    },
                ));
            }
        };

        $highPriorityMiddleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $response = $handler->handle($request);
                $trace = $response->getHeaderLine('X-MW-Order');

                return $response->withHeader('X-MW-Order', $trace === '' ? 'high' : $trace . ',high');
            }
        };

        $lowPriorityMiddleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $response = $handler->handle($request);
                $trace = $response->getHeaderLine('X-MW-Order');

                return $response->withHeader('X-MW-Order', $trace === '' ? 'low' : $trace . ',low');
            }
        };

        $appModule = new class ($providerOne, $providerTwo, $highPriorityMiddleware, $lowPriorityMiddleware) implements ModuleInterface {
            public function __construct(
                private readonly RouteProviderInterface $providerOne,
                private readonly RouteProviderInterface $providerTwo,
                private readonly MiddlewareInterface $highPriorityMiddleware,
                private readonly MiddlewareInterface $lowPriorityMiddleware,
            ) {}

            public function name(): string
            {
                return 'test.app';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('route.provider.1', fn(): RouteProviderInterface => $this->providerOne, [RouteProviderInterface::SERVICE_TAG]);
                $builder->singleton('route.provider.2', fn(): RouteProviderInterface => $this->providerTwo, [RouteProviderInterface::SERVICE_TAG]);
                $builder->singleton('mw.low', fn(): MiddlewareInterface => $this->lowPriorityMiddleware);
                $builder->tag('mw.low', HttpKernel::MIDDLEWARE_TAG, priority: 10);
                $builder->singleton('mw.high', fn(): MiddlewareInterface => $this->highPriorityMiddleware);
                $builder->tag('mw.high', HttpKernel::MIDDLEWARE_TAG, priority: 100);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $routingModule = new RoutingModule();
        self::assertSame('phrame.routing', $routingModule->name());
        self::assertSame([], $routingModule->dependencies());

        $kernel = new Kernel([$appModule, $routingModule]);
        $kernel->boot();

        $container = $kernel->container();
        self::assertInstanceOf(Psr17Factory::class, $container->get(ResponseFactoryInterface::class));
        self::assertInstanceOf(Psr17Factory::class, $container->get(StreamFactoryInterface::class));
        self::assertInstanceOf(Psr17Factory::class, $container->get(ServerRequestFactoryInterface::class));
        self::assertInstanceOf(Psr17Factory::class, $container->get(UriFactoryInterface::class));
        self::assertInstanceOf(RouterInterface::class, $container->get(RouterInterface::class));
        self::assertInstanceOf(ProblemDetailsResponder::class, $container->get(ProblemDetailsResponder::class));

        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $requestFactory = $container->get(ServerRequestFactoryInterface::class);
        self::assertInstanceOf(ServerRequestFactoryInterface::class, $requestFactory);

        $healthResponse = $httpKernel->handle($requestFactory->createServerRequest('GET', '/health'));
        self::assertSame(200, $healthResponse->getStatusCode());
        self::assertSame('{"status":"ok"}', (string) $healthResponse->getBody());
        self::assertSame('low,high', $healthResponse->getHeaderLine('X-MW-Order'));

        $contentResponse = $httpKernel->handle($requestFactory->createServerRequest('GET', '/api/v1/content/article/99'));
        self::assertSame(200, $contentResponse->getStatusCode());
        self::assertSame('{"type":"article","id":"99"}', (string) $contentResponse->getBody());
    }

    public function testCustomPsr17FactoryOverrideIsRespectedByProblemDetailsResponder(): void
    {
        $psr17 = new Psr17Factory();

        $customResponseFactory = new class ($psr17) implements ResponseFactoryInterface {
            public int $calls = 0;

            public function __construct(private readonly Psr17Factory $inner) {}

            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
            {
                $this->calls++;

                return $this->inner->createResponse($code, $reasonPhrase)->withHeader('X-Custom-Factory', 'active');
            }
        };

        $customStreamFactory = new class ($psr17) implements StreamFactoryInterface {
            public int $calls = 0;

            public function __construct(private readonly Psr17Factory $inner) {}

            public function createStream(string $content = ''): StreamInterface
            {
                $this->calls++;

                return $this->inner->createStream($content);
            }

            public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
            {
                return $this->inner->createStreamFromFile($filename, $mode);
            }

            public function createStreamFromResource($resource): StreamInterface
            {
                return $this->inner->createStreamFromResource($resource);
            }
        };

        $overrideModule = new class ($customResponseFactory, $customStreamFactory) implements ModuleInterface {
            public function __construct(
                private readonly ResponseFactoryInterface $responseFactory,
                private readonly StreamFactoryInterface $streamFactory,
            ) {}

            public function name(): string
            {
                return 'test.psr17_override';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(ResponseFactoryInterface::class, fn(): ResponseFactoryInterface => $this->responseFactory);
                $builder->singleton(StreamFactoryInterface::class, fn(): StreamFactoryInterface => $this->streamFactory);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new RoutingModule(), $overrideModule]);
        $kernel->boot();

        $container = $kernel->container();
        self::assertSame($customResponseFactory, $container->get(ResponseFactoryInterface::class));
        self::assertSame($customStreamFactory, $container->get(StreamFactoryInterface::class));
        self::assertInstanceOf(Psr17Factory::class, $container->get(ServerRequestFactoryInterface::class));

        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $response = $httpKernel->handle($psr17->createServerRequest('GET', '/nonexistent'));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('active', $response->getHeaderLine('X-Custom-Factory'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame(1, $customResponseFactory->calls);
        self::assertSame(1, $customStreamFactory->calls);
    }

    public function testModuleRejectsInvalidTaggedRouteProviderAndMiddlewareAndSupportsDebugFlag(): void
    {
        $badProviderModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_provider';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('invalid.provider', static fn(): object => new stdClass(), [RouteProviderInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel1 = new Kernel([new RoutingModule(), $badProviderModule]);
        $kernel1->boot();

        try {
            $kernel1->container()->get(RouteCollection::class);
            self::fail('Expected ContainerException wrapping RuntimeException for invalid route provider.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertStringContainsString(RouteProviderInterface::class, $e->getPrevious()->getMessage());
        }

        $badMiddlewareModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_mw';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('invalid.mw', static fn(): object => new stdClass(), [HttpKernel::MIDDLEWARE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel2 = new Kernel([new RoutingModule(debug: true), $badMiddlewareModule]);
        $kernel2->boot();

        try {
            $kernel2->container()->get(HttpKernel::class);
            self::fail('Expected ContainerException wrapping RuntimeException for invalid middleware.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertStringContainsString(MiddlewareInterface::class, $e->getPrevious()->getMessage());
        }
    }

    public function testWiresLoggerChannelFactoryLogContextStoreAndLogHttp4xxIntoHttpKernel(): void
    {
        $psr17 = new Psr17Factory();

        $loggingOverrideModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.logging_override';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    LoggerChannelFactoryInterface::class,
                    static function (ContainerInterface $container): RecordingLoggerChannelFactory {
                        $logContext = $container->get(LogContextStoreInterface::class);
                        TestCase::assertInstanceOf(LogContextStoreInterface::class, $logContext);

                        return new RecordingLoggerChannelFactory($logContext);
                    },
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        // 1. With logHttp4xx: true
        $kernelLog4xx = new Kernel([new RoutingModule(logHttp4xx: true), $loggingOverrideModule]);
        $kernelLog4xx->boot();

        $factory = $kernelLog4xx->container()->get(LoggerChannelFactoryInterface::class);
        self::assertInstanceOf(RecordingLoggerChannelFactory::class, $factory);

        $httpKernel = $kernelLog4xx->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $response404 = $httpKernel->handle(
            $psr17->createServerRequest('GET', '/wired-missing')
                ->withHeader('X-Correlation-Id', 'wired-corr-404'),
        );
        self::assertSame(404, $response404->getStatusCode());
        self::assertCount(2, $factory->entries);
        self::assertSame('routing', $factory->entries[0]['channel']);
        self::assertSame('info', $factory->entries[0]['level']);
        self::assertSame(404, $factory->entries[0]['context']['status']);
        self::assertSame([
            'correlation_id' => 'wired-corr-404',
            'transport' => 'http',
            'http_method' => 'GET',
            'http_path' => '/wired-missing',
        ], $factory->entries[0]['ambient']);
        self::assertSame('debug', $factory->entries[1]['level']);

        $logContext = $kernelLog4xx->container()->get(LogContextStoreInterface::class);
        self::assertInstanceOf(LogContextStoreInterface::class, $logContext);
        self::assertSame([], $logContext->all());

        // 2. With default logHttp4xx: false
        $kernelDefault = new Kernel([new RoutingModule(), $loggingOverrideModule]);
        $kernelDefault->boot();

        $defaultFactory = $kernelDefault->container()->get(LoggerChannelFactoryInterface::class);
        self::assertInstanceOf(RecordingLoggerChannelFactory::class, $defaultFactory);

        $defaultHttpKernel = $kernelDefault->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $defaultHttpKernel);

        $defaultHttpKernel->handle($psr17->createServerRequest('GET', '/wired-missing'));
        self::assertCount(1, $defaultFactory->entries);
        self::assertSame('debug', $defaultFactory->entries[0]['level']);
    }

    public function testSupportsStandaloneContainerWithoutLoggingBindingsAndRejectsInvalidOnes(): void
    {
        $psr17 = new Psr17Factory();

        // Standalone ContainerBuilder without Kernel (no LoggerChannelFactoryInterface / LogContextStoreInterface)
        $builder = new ContainerBuilder();
        (new RoutingModule())->register($builder);
        $standaloneContainer = $builder->build();

        $standaloneKernel = $standaloneContainer->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $standaloneKernel);
        self::assertSame(404, $standaloneKernel->handle($psr17->createServerRequest('GET', '/standalone'))->getStatusCode());

        // Invalid LoggerChannelFactoryInterface binding fails loudly
        $badLoggerModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_logger_factory';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(LoggerChannelFactoryInterface::class, static fn(): object => new stdClass());
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernelBadLogger = new Kernel([new RoutingModule(), $badLoggerModule]);
        $kernelBadLogger->boot();

        try {
            $kernelBadLogger->container()->get(HttpKernel::class);
            self::fail('Expected ContainerException wrapping RuntimeException for invalid LoggerChannelFactoryInterface.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertStringContainsString(LoggerChannelFactoryInterface::class, $e->getPrevious()->getMessage());
        }

        // Invalid LogContextStoreInterface binding fails loudly
        $badContextModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_log_context';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(LogContextStoreInterface::class, static fn(): object => new stdClass());
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernelBadContext = new Kernel([new RoutingModule(), $badContextModule]);
        $kernelBadContext->boot();

        try {
            $kernelBadContext->container()->get(HttpKernel::class);
            self::fail('Expected ContainerException wrapping RuntimeException for invalid LogContextStoreInterface.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertStringContainsString(LogContextStoreInterface::class, $e->getPrevious()->getMessage());
        }
    }

    public function testDiscoversTaggedNotFoundHandlersInDescendingPriorityOrderWithFifoTies(): void
    {
        $psr17 = new Psr17Factory();
        /** @var list<string> $calls */
        $calls = [];

        $makeHandler = static function (string $label, ?string $matchPath = null) use ($psr17, &$calls): NotFoundHandlerInterface {
            return new class ($psr17, $calls, $label, $matchPath) implements NotFoundHandlerInterface {
                /** @param list<string> $calls */
                public function __construct(
                    private readonly Psr17Factory $psr17,
                    private array &$calls,
                    private readonly string $label,
                    private readonly ?string $matchPath,
                ) {}

                public function handleNotFound(ServerRequestInterface $request, RouteNotFoundException $exception): ?ResponseInterface
                {
                    $this->calls[] = $this->label;

                    if ($this->matchPath !== null && $request->getUri()->getPath() === $this->matchPath) {
                        return $this->psr17->createResponse(404)
                            ->withHeader('Content-Type', 'text/html; charset=utf-8')
                            ->withHeader('X-Handled-By', $this->label)
                            ->withBody($this->psr17->createStream('<h1>404 from ' . $this->label . '</h1>'));
                    }

                    return null;
                }
            };
        };

        $lowHandler = $makeHandler('low');
        $highFirstHandler = $makeHandler('high_first');
        $highSecondHandler = $makeHandler('high_second', '/missing-page');
        $midHandler = $makeHandler('mid', '/missing-page');

        $siteModule = new class ($lowHandler, $highFirstHandler, $highSecondHandler, $midHandler) implements ModuleInterface {
            public function __construct(
                private readonly NotFoundHandlerInterface $lowHandler,
                private readonly NotFoundHandlerInterface $highFirstHandler,
                private readonly NotFoundHandlerInterface $highSecondHandler,
                private readonly NotFoundHandlerInterface $midHandler,
            ) {}

            public function name(): string
            {
                return 'test.site_not_found';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('nf.low', fn(): NotFoundHandlerInterface => $this->lowHandler);
                $builder->tag('nf.low', NotFoundHandlerInterface::SERVICE_TAG, priority: 10);

                $builder->singleton('nf.high_first', fn(): NotFoundHandlerInterface => $this->highFirstHandler);
                $builder->tag('nf.high_first', NotFoundHandlerInterface::SERVICE_TAG, priority: 100);

                $builder->singleton('nf.high_second', fn(): NotFoundHandlerInterface => $this->highSecondHandler);
                $builder->tag('nf.high_second', NotFoundHandlerInterface::SERVICE_TAG, priority: 100);

                $builder->singleton('nf.mid', fn(): NotFoundHandlerInterface => $this->midHandler);
                $builder->tag('nf.mid', NotFoundHandlerInterface::SERVICE_TAG, priority: 50);

                $builder->singleton(
                    'mw.security_headers',
                    static fn(): MiddlewareInterface => new SecurityHeadersMiddleware(
                        pathPrefix: '/',
                        excludePrefixes: ['/api', '/mcp', '/admin'],
                    ),
                );
                $builder->tag('mw.security_headers', HttpKernel::MIDDLEWARE_TAG, priority: 190);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new RoutingModule(), $siteModule]);
        $kernel->boot();

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        // 1. All handlers return null for /api/v1/unknown -> strict priority + FIFO tie order, RFC 9457 fallback
        $jsonResponse = $httpKernel->handle($psr17->createServerRequest('GET', '/api/v1/unknown'));
        self::assertSame(404, $jsonResponse->getStatusCode());
        self::assertSame('application/problem+json', $jsonResponse->getHeaderLine('Content-Type'));
        self::assertSame('', $jsonResponse->getHeaderLine('X-Frame-Options'));
        self::assertSame(['high_first', 'high_second', 'mid', 'low'], $calls);

        // 2. high_second handles /missing-page -> mid and low are not invoked, global SecurityHeadersMiddleware applies
        $calls = [];
        $htmlResponse = $httpKernel->handle($psr17->createServerRequest('GET', '/missing-page'));
        self::assertSame(404, $htmlResponse->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $htmlResponse->getHeaderLine('Content-Type'));
        self::assertSame('high_second', $htmlResponse->getHeaderLine('X-Handled-By'));
        self::assertSame('<h1>404 from high_second</h1>', (string) $htmlResponse->getBody());
        self::assertSame('DENY', $htmlResponse->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $htmlResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY, $htmlResponse->getHeaderLine('Content-Security-Policy'));
        self::assertNotSame('', $htmlResponse->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER));
        self::assertSame(['high_first', 'high_second'], $calls);
    }

    public function testModuleRejectsInvalidTaggedNotFoundHandler(): void
    {
        $badNotFoundModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.bad_not_found';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('invalid.not_found', static fn(): object => new stdClass(), [NotFoundHandlerInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new RoutingModule(), $badNotFoundModule]);
        $kernel->boot();

        try {
            $kernel->container()->get(HttpKernel::class);
            self::fail('Expected ContainerException wrapping RuntimeException for invalid not-found handler.');
        } catch (ContainerException $e) {
            self::assertInstanceOf(RuntimeException::class, $e->getPrevious());
            self::assertStringContainsString(NotFoundHandlerInterface::SERVICE_TAG, $e->getPrevious()->getMessage());
            self::assertStringContainsString(NotFoundHandlerInterface::class, $e->getPrevious()->getMessage());
        }
    }
}

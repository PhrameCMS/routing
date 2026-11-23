<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\ContainerException;
use PhrameCms\Core\Kernel;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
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
}

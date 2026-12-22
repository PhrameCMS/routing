<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Routing\Contract\NotFoundHandlerInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use RuntimeException;

final class RoutingModule implements ModuleInterface
{
    public const string NAME = 'phrame.routing';

    public function __construct(
        private readonly bool $debug = false,
        private readonly bool $logHttp4xx = false,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(Psr17Factory::class, Psr17Factory::class);
        $builder->alias(ResponseFactoryInterface::class, Psr17Factory::class);
        $builder->alias(StreamFactoryInterface::class, Psr17Factory::class);
        $builder->alias(ServerRequestFactoryInterface::class, Psr17Factory::class);
        $builder->alias(UriFactoryInterface::class, Psr17Factory::class);

        $builder->singleton(
            RouteCollection::class,
            static function (ContainerInterface $container): RouteCollection {
                if (!$container instanceof TaggedContainerInterface) {
                    throw new RuntimeException(sprintf(
                        'Container must implement %s to resolve tagged "%s" services.',
                        TaggedContainerInterface::class,
                        RouteProviderInterface::SERVICE_TAG,
                    ));
                }

                $routes = new RouteCollection();

                foreach ($container->tagged(RouteProviderInterface::SERVICE_TAG) as $provider) {
                    if (!$provider instanceof RouteProviderInterface) {
                        throw new RuntimeException(sprintf(
                            'Service tagged "%s" must implement %s, got %s.',
                            RouteProviderInterface::SERVICE_TAG,
                            RouteProviderInterface::class,
                            get_debug_type($provider),
                        ));
                    }

                    $provider->registerRoutes($routes);
                }

                return $routes;
            },
        );

        $builder->singleton(
            Router::class,
            static fn(ContainerInterface $container): Router => new Router(
                self::resolveTypedService($container, RouteCollection::class),
            ),
        );
        $builder->alias(RouterInterface::class, Router::class);

        $debug = $this->debug;
        $builder->singleton(
            ProblemDetailsResponder::class,
            static fn(ContainerInterface $container): ProblemDetailsResponder => new ProblemDetailsResponder(
                responseFactory: self::resolveTypedService($container, ResponseFactoryInterface::class),
                streamFactory: self::resolveTypedService($container, StreamFactoryInterface::class),
                debug: $debug,
            ),
        );

        $logHttp4xx = $this->logHttp4xx;
        $builder->singleton(
            HttpKernel::class,
            static function (ContainerInterface $container) use ($logHttp4xx): HttpKernel {
                $globalMiddlewares = [];
                $notFoundHandlers = [];
                if ($container instanceof TaggedContainerInterface) {
                    foreach ($container->tagged(HttpKernel::MIDDLEWARE_TAG) as $middleware) {
                        if (!$middleware instanceof MiddlewareInterface) {
                            throw new RuntimeException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                HttpKernel::MIDDLEWARE_TAG,
                                MiddlewareInterface::class,
                                get_debug_type($middleware),
                            ));
                        }

                        $globalMiddlewares[] = $middleware;
                    }

                    foreach ($container->tagged(NotFoundHandlerInterface::SERVICE_TAG) as $notFoundHandler) {
                        if (!$notFoundHandler instanceof NotFoundHandlerInterface) {
                            throw new RuntimeException(sprintf(
                                'Service tagged "%s" must implement %s, got %s.',
                                NotFoundHandlerInterface::SERVICE_TAG,
                                NotFoundHandlerInterface::class,
                                get_debug_type($notFoundHandler),
                            ));
                        }

                        $notFoundHandlers[] = $notFoundHandler;
                    }
                }

                $loggerFactory = $container->has(LoggerChannelFactoryInterface::class)
                    ? self::resolveTypedService($container, LoggerChannelFactoryInterface::class)
                    : null;

                $logContext = $container->has(LogContextStoreInterface::class)
                    ? self::resolveTypedService($container, LogContextStoreInterface::class)
                    : null;

                return new HttpKernel(
                    router: self::resolveTypedService($container, RouterInterface::class),
                    problemDetailsResponder: self::resolveTypedService($container, ProblemDetailsResponder::class),
                    container: $container,
                    globalMiddlewares: $globalMiddlewares,
                    loggerFactory: $loggerFactory,
                    logContext: $logContext,
                    logHttp4xx: $logHttp4xx,
                    notFoundHandlers: $notFoundHandlers,
                );
            },
        );
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTypedService(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new RuntimeException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}

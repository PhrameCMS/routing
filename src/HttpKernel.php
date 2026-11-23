<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use Closure;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Middleware\MiddlewarePipeline;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

final class HttpKernel implements RequestHandlerInterface
{
    public const string ROUTE_ATTRIBUTE = 'phrame.route';
    public const string ROUTE_PARAMS_ATTRIBUTE = 'phrame.route_params';
    public const string CORRELATION_ID_ATTRIBUTE = 'phrame.correlation_id';
    public const string CORRELATION_ID_HEADER = 'X-Correlation-Id';
    public const string MIDDLEWARE_TAG = 'phrame.http_middleware';

    /** @var list<MiddlewareInterface> */
    private readonly array $globalMiddlewares;

    /**
     * @param iterable<MiddlewareInterface> $globalMiddlewares
     */
    public function __construct(
        private readonly RouterInterface $router,
        private readonly ProblemDetailsResponder $problemDetailsResponder,
        private readonly ?ContainerInterface $container = null,
        iterable $globalMiddlewares = [],
    ) {
        $normalized = [];
        foreach ($globalMiddlewares as $middleware) {
            $normalized[] = $middleware;
        }
        $this->globalMiddlewares = $normalized;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $correlationId = trim($request->getHeaderLine(self::CORRELATION_ID_HEADER));
        if ($correlationId === '') {
            $correlationId = self::generateCorrelationId();
        }

        $request = $request
            ->withHeader(self::CORRELATION_ID_HEADER, $correlationId)
            ->withAttribute(self::CORRELATION_ID_ATTRIBUTE, $correlationId);

        try {
            $match = $this->router->match($request->getMethod(), $request->getUri()->getPath());

            $request = $request
                ->withAttribute(self::ROUTE_ATTRIBUTE, $match->route)
                ->withAttribute(self::ROUTE_PARAMS_ATTRIBUTE, $match->params);

            $pipeline = new MiddlewarePipeline(
                handler: $this->resolveRouteHandler($match->route),
                globalMiddlewares: $this->globalMiddlewares,
                routeMiddlewares: $this->resolveRouteMiddlewares($match->route),
            );

            $response = $pipeline->handle($request);
        } catch (Throwable $exception) {
            $response = $this->problemDetailsResponder->respond($exception, $request);
        }

        if ($response->getHeaderLine(self::CORRELATION_ID_HEADER) === '') {
            $response = $response->withHeader(self::CORRELATION_ID_HEADER, $correlationId);
        }

        return $response;
    }

    /**
     * @return list<MiddlewareInterface>
     */
    private function resolveRouteMiddlewares(Route $route): array
    {
        if ($route->middlewares === []) {
            return [];
        }

        if ($this->container === null) {
            throw new RuntimeException(sprintf(
                'Cannot resolve middleware for route "%s" without a container.',
                $route->name,
            ));
        }

        $resolved = [];
        foreach ($route->middlewares as $middlewareId) {
            $service = $this->container->get($middlewareId);
            if (!$service instanceof MiddlewareInterface) {
                throw new RuntimeException(sprintf(
                    'Route middleware "%s" on route "%s" must implement %s, got %s.',
                    $middlewareId,
                    $route->name,
                    MiddlewareInterface::class,
                    get_debug_type($service),
                ));
            }

            $resolved[] = $service;
        }

        return $resolved;
    }

    private function resolveRouteHandler(Route $route): RequestHandlerInterface
    {
        $handler = $route->handler;

        if ($handler instanceof Closure) {
            return self::wrapCallable($route->name, $handler);
        }

        if ($this->container === null) {
            throw new RuntimeException(sprintf(
                'Cannot resolve handler service "%s" for route "%s" without a container.',
                $handler,
                $route->name,
            ));
        }

        $service = $this->container->get($handler);

        if ($service instanceof RequestHandlerInterface) {
            return $service;
        }

        if (is_callable($service)) {
            return self::wrapCallable($route->name, Closure::fromCallable($service));
        }

        throw new RuntimeException(sprintf(
            'Route handler "%s" for route "%s" must implement %s or be callable, got %s.',
            $handler,
            $route->name,
            RequestHandlerInterface::class,
            get_debug_type($service),
        ));
    }

    private static function wrapCallable(string $routeName, Closure $callable): RequestHandlerInterface
    {
        return new class ($routeName, $callable) implements RequestHandlerInterface {
            public function __construct(
                private readonly string $routeName,
                private readonly Closure $callable,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $result = ($this->callable)($request);
                if (!$result instanceof ResponseInterface) {
                    throw new RuntimeException(sprintf(
                        'Route "%s" handler callable must return an instance of %s, got %s.',
                        $this->routeName,
                        ResponseInterface::class,
                        get_debug_type($result),
                    ));
                }

                return $result;
            }
        };
    }

    private static function generateCorrelationId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

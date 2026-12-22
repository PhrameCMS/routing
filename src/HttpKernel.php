<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use Closure;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Routing\Contract\NotFoundHandlerInterface;
use PhrameCms\Routing\Contract\RouterInterface;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Middleware\MiddlewarePipeline;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

final class HttpKernel implements RequestHandlerInterface
{
    public const string ROUTE_ATTRIBUTE = 'phrame.route';
    public const string ROUTE_PARAMS_ATTRIBUTE = 'phrame.route_params';
    public const string CORRELATION_ID_ATTRIBUTE = 'phrame.correlation_id';
    public const string CORRELATION_ID_HEADER = 'X-Correlation-Id';
    public const string MIDDLEWARE_TAG = 'phrame.http_middleware';
    public const string LOG_CHANNEL = 'routing';
    private const string NOT_FOUND_ROUTE_NAME = 'phrame.not_found';

    /** @var list<MiddlewareInterface> */
    private readonly array $globalMiddlewares;

    /** @var list<NotFoundHandlerInterface> */
    private readonly array $notFoundHandlers;

    /**
     * @param iterable<MiddlewareInterface> $globalMiddlewares
     * @param iterable<NotFoundHandlerInterface> $notFoundHandlers
     */
    public function __construct(
        private readonly RouterInterface $router,
        private readonly ProblemDetailsResponder $problemDetailsResponder,
        private readonly ?ContainerInterface $container = null,
        iterable $globalMiddlewares = [],
        private readonly ?LoggerChannelFactoryInterface $loggerFactory = null,
        private readonly ?LogContextStoreInterface $logContext = null,
        private readonly bool $logHttp4xx = false,
        iterable $notFoundHandlers = [],
    ) {
        $normalized = [];
        foreach ($globalMiddlewares as $middleware) {
            $normalized[] = $middleware;
        }
        $this->globalMiddlewares = $normalized;

        $normalizedNotFoundHandlers = [];
        foreach ($notFoundHandlers as $notFoundHandler) {
            $normalizedNotFoundHandlers[] = $notFoundHandler;
        }
        $this->notFoundHandlers = $normalizedNotFoundHandlers;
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

        $method = $request->getMethod();
        $path = $request->getUri()->getPath();

        $run = fn(): ResponseInterface => $this->handleWithinScope($request, $correlationId, $method, $path);

        if ($this->logContext === null) {
            return $run();
        }

        return $this->logContext->with([
            'correlation_id' => $correlationId,
            'transport' => 'http',
            'http_method' => $method,
            'http_path' => $path,
        ], $run);
    }

    private function handleWithinScope(
        ServerRequestInterface $request,
        string $correlationId,
        string $method,
        string $path,
    ): ResponseInterface {
        $startedAt = hrtime(true);
        $routeName = null;
        $loggedClientError = false;
        $logger = $this->routingLogger();

        try {
            $matchOrResponse = $this->matchOrHandleNotFound($request, $method, $path);

            if ($matchOrResponse instanceof ResponseInterface) {
                $response = $matchOrResponse;
            } else {
                $routeName = $matchOrResponse->route->name;
                $this->logContext?->set('route', $routeName);

                $request = $request
                    ->withAttribute(self::ROUTE_ATTRIBUTE, $matchOrResponse->route)
                    ->withAttribute(self::ROUTE_PARAMS_ATTRIBUTE, $matchOrResponse->params);

                $pipeline = new MiddlewarePipeline(
                    handler: $this->resolveRouteHandler($matchOrResponse->route),
                    globalMiddlewares: $this->globalMiddlewares,
                    routeMiddlewares: $this->resolveRouteMiddlewares($matchOrResponse->route),
                );

                $response = $pipeline->handle($request);
            }
        } catch (Throwable $exception) {
            $response = $this->problemDetailsResponder->respond($exception, $request);
            $status = $response->getStatusCode();

            if ($logger !== null) {
                if ($status >= 500) {
                    $logger->error('Unhandled exception in HTTP request.', [
                        'exception' => $exception,
                        'status' => $status,
                        'http_method' => $method,
                        'http_path' => $path,
                        'route' => $routeName,
                    ]);
                } elseif ($status === 400 || $status === 405) {
                    $exceptionContext = [
                        'exception' => $exception,
                        'status' => $status,
                        'http_method' => $method,
                        'http_path' => $path,
                        'route' => $routeName,
                    ];

                    if ($this->logHttp4xx) {
                        $logger->info('HTTP client error exception.', $exceptionContext);
                        $loggedClientError = true;
                    } else {
                        $logger->debug('HTTP client error exception.', $exceptionContext);
                    }
                }
            }
        }

        if ($response->getHeaderLine(self::CORRELATION_ID_HEADER) === '') {
            $response = $response->withHeader(self::CORRELATION_ID_HEADER, $correlationId);
        }

        if ($logger !== null) {
            $status = $response->getStatusCode();

            if ($this->logHttp4xx && !$loggedClientError && $status >= 400 && $status < 500) {
                $logger->info('HTTP client error response.', [
                    'status' => $status,
                    'http_method' => $method,
                    'http_path' => $path,
                    'route' => $routeName,
                ]);
            }

            $durationMs = (hrtime(true) - $startedAt) / 1_000_000.0;
            $logger->debug('HTTP request completed.', [
                'status' => $status,
                'duration_ms' => $durationMs,
            ]);
        }

        return $response;
    }

    private function matchOrHandleNotFound(
        ServerRequestInterface $request,
        string $method,
        string $path,
    ): RouteMatch|ResponseInterface {
        try {
            return $this->router->match($method, $path);
        } catch (RouteNotFoundException $exception) {
            $notFoundResponse = $this->handleRouteNotFound($request, $method, $path, $exception);
            if ($notFoundResponse !== null) {
                return $notFoundResponse;
            }

            throw $exception;
        }
    }

    private function handleRouteNotFound(
        ServerRequestInterface $request,
        string $method,
        string $path,
        RouteNotFoundException $exception,
    ): ?ResponseInterface {
        $notFoundResponse = null;

        foreach ($this->notFoundHandlers as $notFoundHandler) {
            $candidate = $notFoundHandler->handleNotFound($request, $exception);
            if ($candidate !== null) {
                $notFoundResponse = $candidate;
                break;
            }
        }

        if ($notFoundResponse === null) {
            return null;
        }

        $syntheticRoute = new Route(
            name: self::NOT_FOUND_ROUTE_NAME,
            methods: [trim($method) !== '' ? $method : 'GET'],
            path: $path !== '' ? $path : '/',
            handler: static fn(): ResponseInterface => $notFoundResponse,
            meta: ['public' => true],
        );

        $notFoundRequest = $request
            ->withAttribute(self::ROUTE_ATTRIBUTE, $syntheticRoute)
            ->withAttribute(self::ROUTE_PARAMS_ATTRIBUTE, []);

        $terminalHandler = new class ($notFoundResponse) implements RequestHandlerInterface {
            public function __construct(
                private readonly ResponseInterface $response,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        $pipeline = new MiddlewarePipeline(
            handler: $terminalHandler,
            globalMiddlewares: $this->globalMiddlewares,
        );

        return $pipeline->handle($notFoundRequest);
    }

    private function routingLogger(): ?LoggerInterface
    {
        return $this->loggerFactory?->channel(self::LOG_CHANNEL);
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

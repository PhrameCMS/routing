<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class MiddlewarePipeline implements RequestHandlerInterface
{
    /** @var list<MiddlewareInterface> */
    private array $globalMiddlewares;

    /** @var list<MiddlewareInterface> */
    private array $routeMiddlewares;

    /**
     * @param iterable<MiddlewareInterface> $globalMiddlewares
     * @param iterable<MiddlewareInterface> $routeMiddlewares
     */
    public function __construct(
        private RequestHandlerInterface $handler,
        iterable $globalMiddlewares = [],
        iterable $routeMiddlewares = [],
    ) {
        $this->globalMiddlewares = self::normalizeMiddlewares($globalMiddlewares);
        $this->routeMiddlewares = self::normalizeMiddlewares($routeMiddlewares);
    }

    public function withGlobalMiddlewares(MiddlewareInterface ...$middlewares): self
    {
        return new self(
            $this->handler,
            [...$this->globalMiddlewares, ...$middlewares],
            $this->routeMiddlewares,
        );
    }

    public function withRouteMiddlewares(MiddlewareInterface ...$middlewares): self
    {
        return new self(
            $this->handler,
            $this->globalMiddlewares,
            [...$this->routeMiddlewares, ...$middlewares],
        );
    }

    public function withHandler(RequestHandlerInterface $handler): self
    {
        return new self(
            $handler,
            $this->globalMiddlewares,
            $this->routeMiddlewares,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $stack = [...$this->globalMiddlewares, ...$this->routeMiddlewares];
        $next = $this->handler;

        for ($i = count($stack) - 1; $i >= 0; $i--) {
            $middleware = $stack[$i];
            $currentNext = $next;
            $next = new class ($middleware, $currentNext) implements RequestHandlerInterface {
                public function __construct(
                    private readonly MiddlewareInterface $middleware,
                    private readonly RequestHandlerInterface $next,
                ) {}

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->middleware->process($request, $this->next);
                }
            };
        }

        return $next->handle($request);
    }

    /**
     * @param iterable<MiddlewareInterface> $middlewares
     * @return list<MiddlewareInterface>
     */
    private static function normalizeMiddlewares(iterable $middlewares): array
    {
        $list = [];
        foreach ($middlewares as $middleware) {
            $list[] = $middleware;
        }

        return $list;
    }
}

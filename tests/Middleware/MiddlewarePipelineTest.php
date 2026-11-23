<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Middleware;

use ArrayObject;
use Generator;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Middleware\MiddlewarePipeline;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class MiddlewarePipelineTest extends TestCase
{
    public function testDelegatesDirectlyToHandlerWhenNoMiddlewareConfigured(): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['X-Handler' => 'reached'], 'direct');
            }
        };

        $pipeline = new MiddlewarePipeline($handler);
        $response = $pipeline->handle(new ServerRequest('GET', '/health'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('reached', $response->getHeaderLine('X-Handler'));
        self::assertSame('direct', (string) $response->getBody());
    }

    public function testExecutesGlobalThenRouteMiddlewareThenHandlerInOnionOrder(): void
    {
        /** @var ArrayObject<int, string> $trace */
        $trace = new ArrayObject();

        $makeMiddleware = static function (string $name) use ($trace): MiddlewareInterface {
            return new class ($name, $trace) implements MiddlewareInterface {
                /**
                 * @param ArrayObject<int, string> $trace
                 */
                public function __construct(
                    private readonly string $name,
                    private readonly ArrayObject $trace,
                ) {}

                public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
                {
                    $this->trace->append($this->name . ':before');
                    /** @var list<string> $trail */
                    $trail = $request->getAttribute('trail', []);
                    $trail[] = $this->name;

                    $response = $handler->handle($request->withAttribute('trail', $trail));

                    $this->trace->append($this->name . ':after');
                    $existing = $response->getHeaderLine('X-Trace');
                    $updated = $existing === '' ? $this->name : $existing . ',' . $this->name;

                    return $response->withHeader('X-Trace', $updated);
                }
            };
        };

        $handler = new class ($trace) implements RequestHandlerInterface {
            /**
             * @param ArrayObject<int, string> $trace
             */
            public function __construct(private readonly ArrayObject $trace) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->trace->append('handler');
                /** @var list<string> $trail */
                $trail = $request->getAttribute('trail', []);

                return new Response(200, ['X-Trail' => implode('>', $trail)], 'ok');
            }
        };

        $pipeline = new MiddlewarePipeline(
            handler: $handler,
            globalMiddlewares: [$makeMiddleware('g1'), $makeMiddleware('g2')],
            routeMiddlewares: [$makeMiddleware('r1'), $makeMiddleware('r2')],
        );

        $response = $pipeline->handle(new ServerRequest('GET', '/api/v1/content'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('g1>g2>r1>r2', $response->getHeaderLine('X-Trail'));
        self::assertSame('r2,r1,g2,g1', $response->getHeaderLine('X-Trace'));
        self::assertSame([
            'g1:before',
            'g2:before',
            'r1:before',
            'r2:before',
            'handler',
            'r2:after',
            'r1:after',
            'g2:after',
            'g1:after',
        ], $trace->getArrayCopy());
    }

    public function testSupportsEarlyShortCircuitWithoutInvokingDownstreamMiddlewareOrHandler(): void
    {
        /** @var ArrayObject<int, string> $trace */
        $trace = new ArrayObject();

        $outerGlobal = new class ($trace) implements MiddlewareInterface {
            /**
             * @param ArrayObject<int, string> $trace
             */
            public function __construct(private readonly ArrayObject $trace) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $this->trace->append('outer:before');
                $response = $handler->handle($request);
                $this->trace->append('outer:after');

                return $response->withHeader('X-Correlation-Id', 'req-123');
            }
        };

        $authShortCircuit = new class ($trace) implements MiddlewareInterface {
            /**
             * @param ArrayObject<int, string> $trace
             */
            public function __construct(private readonly ArrayObject $trace) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $this->trace->append('auth:short-circuit');

                return new Response(401, ['Content-Type' => 'application/problem+json'], '{"status":401}');
            }
        };

        $routeMiddleware = new class ($trace) implements MiddlewareInterface {
            /**
             * @param ArrayObject<int, string> $trace
             */
            public function __construct(private readonly ArrayObject $trace) {}

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $this->trace->append('route:should-not-run');

                return $handler->handle($request);
            }
        };

        $handler = new class ($trace) implements RequestHandlerInterface {
            /**
             * @param ArrayObject<int, string> $trace
             */
            public function __construct(private readonly ArrayObject $trace) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->trace->append('handler:should-not-run');

                return new Response(200);
            }
        };

        $pipeline = new MiddlewarePipeline(
            handler: $handler,
            globalMiddlewares: [$outerGlobal, $authShortCircuit],
            routeMiddlewares: [$routeMiddleware],
        );

        $response = $pipeline->handle(new ServerRequest('GET', '/admin'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('req-123', $response->getHeaderLine('X-Correlation-Id'));
        self::assertSame([
            'outer:before',
            'auth:short-circuit',
            'outer:after',
        ], $trace->getArrayCopy());
    }

    public function testIsImmutableAcrossRepeatedAndReEntrantDispatchesAndWithers(): void
    {
        $appendHeader = static function (string $header, string $value): MiddlewareInterface {
            return new class ($header, $value) implements MiddlewareInterface {
                public function __construct(
                    private readonly string $header,
                    private readonly string $value,
                ) {}

                public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
                {
                    return $handler->handle($request)->withAddedHeader($this->header, $this->value);
                }
            };
        };

        $generator = (static function () use ($appendHeader): Generator {
            yield $appendHeader('X-Steps', 'g1');
        })();

        $baseHandler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], (string) $request->getUri());
            }
        };

        $altHandler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(201, [], 'alt');
            }
        };

        $basePipeline = new MiddlewarePipeline($baseHandler, $generator);
        $withGlobal = $basePipeline->withGlobalMiddlewares($appendHeader('X-Steps', 'g2'));
        $withRoute = $withGlobal->withRouteMiddlewares($appendHeader('X-Steps', 'r1'));
        $withAltHandler = $withRoute->withHandler($altHandler);

        // Repeated dispatches on base pipeline must work even though initialized from a Generator.
        $first = $basePipeline->handle(new ServerRequest('GET', '/one'));
        $second = $basePipeline->handle(new ServerRequest('GET', '/two'));

        self::assertSame(['g1'], $first->getHeader('X-Steps'));
        self::assertSame('/one', (string) $first->getBody());
        self::assertSame(['g1'], $second->getHeader('X-Steps'));
        self::assertSame('/two', (string) $second->getBody());

        // Derived immutable pipelines do not mutate earlier instances.
        $globalRes = $withGlobal->handle(new ServerRequest('GET', '/g'));
        self::assertSame(['g2', 'g1'], $globalRes->getHeader('X-Steps'));

        $routeRes = $withRoute->handle(new ServerRequest('GET', '/r'));
        self::assertSame(200, $routeRes->getStatusCode());
        self::assertSame(['r1', 'g2', 'g1'], $routeRes->getHeader('X-Steps'));

        $altRes = $withAltHandler->handle(new ServerRequest('GET', '/alt'));
        self::assertSame(201, $altRes->getStatusCode());
        self::assertSame('alt', (string) $altRes->getBody());
        self::assertSame(['r1', 'g2', 'g1'], $altRes->getHeader('X-Steps'));
    }

    public function testSupportsRetryMiddlewareInvokingNextMultipleTimes(): void
    {
        $retryMiddleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $first = $handler->handle($request->withAttribute('attempt', 1));
                if ($first->getStatusCode() >= 500) {
                    return $handler->handle($request->withAttribute('attempt', 2));
                }

                return $first;
            }
        };

        $routeTagMiddleware = new class implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request)->withHeader('X-Route', 'ok');
            }
        };

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $attempt = $request->getAttribute('attempt');

                return $attempt === 1
                    ? new Response(503, [], 'retry')
                    : new Response(200, [], 'recovered');
            }
        };

        $pipeline = new MiddlewarePipeline($handler, [$retryMiddleware], [$routeTagMiddleware]);
        $response = $pipeline->handle(new ServerRequest('GET', '/flaky'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', $response->getHeaderLine('X-Route'));
        self::assertSame('recovered', (string) $response->getBody());
    }
}

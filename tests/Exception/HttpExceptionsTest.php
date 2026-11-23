<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Exception;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use RuntimeException;

final class HttpExceptionsTest extends TestCase
{
    public function testHttpExceptionExposesStatusCodeAndHeaders(): void
    {
        $previous = new RuntimeException('inner');
        $exception = new HttpException(
            statusCode: 429,
            message: 'Too many requests.',
            headers: ['Retry-After' => '60'],
            code: 99,
            previous: $previous,
        );

        self::assertSame(429, $exception->statusCode());
        self::assertSame('Too many requests.', $exception->getMessage());
        self::assertSame(['Retry-After' => '60'], $exception->headers());
        self::assertSame(99, $exception->getCode());
        self::assertSame($previous, $exception->getPrevious());
    }

    public function testRouteNotFoundExceptionDefaultsTo404AndCapturesRequest(): void
    {
        $default = new RouteNotFoundException();
        self::assertSame(404, $default->statusCode());
        self::assertSame('Route not found.', $default->getMessage());
        self::assertNull($default->method());
        self::assertNull($default->path());

        $forRequest = RouteNotFoundException::forRequest('get', '/missing/path');
        self::assertSame(404, $forRequest->statusCode());
        self::assertSame('No route found for "GET /missing/path".', $forRequest->getMessage());
        self::assertSame('GET', $forRequest->method());
        self::assertSame('/missing/path', $forRequest->path());
    }

    public function testMethodNotAllowedExceptionPreservesNormalizedAllowedMethodsAndAllowHeader(): void
    {
        $exception = new MethodNotAllowedException(['get', 'post', 'GET', '  ']);

        self::assertSame(405, $exception->statusCode());
        self::assertSame(['GET', 'POST'], $exception->allowedMethods);
        self::assertSame(['GET', 'POST'], $exception->allowedMethods());
        self::assertSame(['Allow' => 'GET, POST'], $exception->headers());
        self::assertSame('Method not allowed. Allowed methods: GET, POST.', $exception->getMessage());
        self::assertNull($exception->method());
        self::assertNull($exception->path());
    }

    public function testMethodNotAllowedExceptionForRequestCapturesRequestDetails(): void
    {
        $exception = MethodNotAllowedException::forRequest('delete', '/api/v1/users', ['get', 'post']);

        self::assertSame(405, $exception->statusCode());
        self::assertSame(['GET', 'POST'], $exception->allowedMethods);
        self::assertSame(['Allow' => 'GET, POST'], $exception->headers());
        self::assertSame('DELETE', $exception->method());
        self::assertSame('/api/v1/users', $exception->path());
        self::assertSame(
            'Method "DELETE" is not allowed for "/api/v1/users". Allowed methods: GET, POST.',
            $exception->getMessage(),
        );
    }

    public function testMethodNotAllowedExceptionRejectsEmptyAllowedMethods(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('MethodNotAllowedException requires at least one allowed HTTP method.');

        new MethodNotAllowedException(['', '   ']);
    }
}

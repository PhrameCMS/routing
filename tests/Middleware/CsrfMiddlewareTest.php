<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Middleware;

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Uri;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Routing\Contract\CsrfFailureResponderInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Http\ProblemType;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\Router;
use PhrameCms\Routing\RoutingModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionNamedType;

final class CsrfMiddlewareTest extends TestCase
{
    private static function validToken(): string
    {
        return str_repeat('a0', 32);
    }

    public function testPublicSignaturesUseOnlyPsrInterfaces(): void
    {
        $reflection = new ReflectionClass(CsrfMiddleware::class);

        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        $constructorParams = $constructor->getParameters();
        self::assertCount(11, $constructorParams);
        self::assertInstanceOf(ReflectionNamedType::class, $constructorParams[0]->getType());
        self::assertSame(ResponseFactoryInterface::class, $constructorParams[0]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $constructorParams[1]->getType());
        self::assertSame(StreamFactoryInterface::class, $constructorParams[1]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $constructorParams[10]->getType());
        self::assertSame(CsrfFailureResponderInterface::class, $constructorParams[10]->getType()->getName());
        self::assertTrue($constructorParams[10]->allowsNull());
        self::assertTrue($constructorParams[10]->isDefaultValueAvailable());
        self::assertNull($constructorParams[10]->getDefaultValue());

        $responderReflection = new ReflectionClass(CsrfFailureResponderInterface::class);
        $respond = $responderReflection->getMethod('respond');
        $respondParams = $respond->getParameters();
        self::assertCount(1, $respondParams);
        self::assertInstanceOf(ReflectionNamedType::class, $respondParams[0]->getType());
        self::assertSame(ServerRequestInterface::class, $respondParams[0]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $respond->getReturnType());
        self::assertSame(ResponseInterface::class, $respond->getReturnType()->getName());

        $process = $reflection->getMethod('process');
        $processParams = $process->getParameters();
        self::assertCount(2, $processParams);
        self::assertInstanceOf(ReflectionNamedType::class, $processParams[0]->getType());
        self::assertSame(ServerRequestInterface::class, $processParams[0]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $processParams[1]->getType());
        self::assertSame(RequestHandlerInterface::class, $processParams[1]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $process->getReturnType());
        self::assertSame(ResponseInterface::class, $process->getReturnType()->getName());

        $clearCookie = $reflection->getMethod('clearCookieHeader');
        self::assertInstanceOf(ReflectionNamedType::class, $clearCookie->getReturnType());
        self::assertSame('string', $clearCookie->getReturnType()->getName());
    }

    public function testSafeMethodsWithoutCookieIssueTokenAttributeAndPreserveSiblingSetCookieHeaders(): void
    {
        $middleware = $this->createMiddleware();

        foreach (['GET', 'HEAD', 'OPTIONS', 'get'] as $method) {
            $capturedToken = null;
            $response = $middleware->process(
                new ServerRequest($method, 'https://example.com/admin/login'),
                $this->capturingHandler(
                    new Response(200, ['Set-Cookie' => 'theme=dark; Path=/']),
                    static function (ServerRequestInterface $request) use (&$capturedToken): void {
                        $capturedToken = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                    },
                ),
            );

            self::assertSame(200, $response->getStatusCode());
            self::assertIsString($capturedToken);
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $capturedToken);

            $setCookies = $response->getHeader('Set-Cookie');
            self::assertCount(2, $setCookies);
            self::assertSame('theme=dark; Path=/', $setCookies[0]);
            self::assertSame(
                sprintf('phrame_csrf=%s; Path=/; HttpOnly; SameSite=Lax; Secure', $capturedToken),
                $setCookies[1],
            );
        }
    }

    public function testSafeMethodWithValidCookieReusesTokenWithoutEmittingDuplicateSetCookie(): void
    {
        $middleware = $this->createMiddleware();

        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $capturedToken = null;
            $request = (new ServerRequest($method, 'https://example.com/contact'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]);

            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function (ServerRequestInterface $req) use (&$capturedToken): void {
                        $capturedToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                    },
                ),
            );

            self::assertSame(200, $response->getStatusCode());
            self::assertSame(self::validToken(), $capturedToken);
            self::assertSame([], $response->getHeader('Set-Cookie'));
        }
    }

    public function testSafeMethodRotatesInvalidShortLongUppercaseNonHexOrNonStringCookie(): void
    {
        $middleware = $this->createMiddleware();

        $invalidCookies = [
            '',
            str_repeat('a', 63),
            str_repeat('a', 65),
            str_repeat('A', 64),
            str_repeat('g', 64),
            ['nested'],
        ];

        foreach ($invalidCookies as $invalidCookie) {
            $capturedToken = null;
            $request = (new ServerRequest('GET', 'http://example.com/contact'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $invalidCookie]);

            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function (ServerRequestInterface $req) use (&$capturedToken): void {
                        $capturedToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                    },
                ),
            );

            self::assertSame(200, $response->getStatusCode());
            self::assertIsString($capturedToken);
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $capturedToken);
            self::assertNotSame($invalidCookie, $capturedToken);
            self::assertSame(
                [sprintf('phrame_csrf=%s; Path=/; HttpOnly; SameSite=Lax', $capturedToken)],
                $response->getHeader('Set-Cookie'),
            );
        }
    }

    public function testMutatingMethodsSucceedWithParsedBodyRawFormBodyOrHeader(): void
    {
        $middleware = $this->createMiddleware();

        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'post'] as $method) {
            $capturedToken = null;
            $request = (new ServerRequest($method, 'https://example.com/contact'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200, [], 'ok'),
                    static function (ServerRequestInterface $req) use (&$capturedToken): void {
                        $capturedToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                    },
                ),
            );

            self::assertSame(200, $response->getStatusCode(), "Expected 200 for {$method} parsed body");
            self::assertSame(self::validToken(), $capturedToken);
        }

        // Raw application/x-www-form-urlencoded body without parsed body.
        $capturedRawToken = null;
        $rawBodyRequest = (new ServerRequest(
            'POST',
            'https://example.com/admin/login',
            ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'],
            http_build_query(['_csrf' => self::validToken(), 'email' => 'admin@example.com']),
        ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]);

        $rawResponse = $middleware->process(
            $rawBodyRequest,
            $this->capturingHandler(
                new Response(204),
                static function (ServerRequestInterface $req) use (&$capturedRawToken): void {
                    $capturedRawToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                },
            ),
        );
        self::assertSame(204, $rawResponse->getStatusCode());
        self::assertSame(self::validToken(), $capturedRawToken);

        // X-CSRF-Token header fallback (with surrounding whitespace).
        $capturedHeaderToken = null;
        $headerRequest = (new ServerRequest(
            'POST',
            'https://example.com/comments',
            [
                'Content-Type' => 'application/json',
                CsrfMiddleware::CSRF_HEADER => '  ' . self::validToken() . '  ',
            ],
            '{"body":"hello"}',
        ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]);

        $headerResponse = $middleware->process(
            $headerRequest,
            $this->capturingHandler(
                new Response(201),
                static function (ServerRequestInterface $req) use (&$capturedHeaderToken): void {
                    $capturedHeaderToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                },
            ),
        );
        self::assertSame(201, $headerResponse->getStatusCode());
        self::assertSame(self::validToken(), $capturedHeaderToken);
    }

    public function testMutatingMethodsRejectMissingInvalidOrMismatchedTokensWithProblemDetails(): void
    {
        $middleware = $this->createMiddleware();
        $otherToken = str_repeat('b1', 32);

        $cases = [
            'missing cookie' => (new ServerRequest('POST', 'https://example.com/admin/login'))
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'non-hex cookie matching body' => (new ServerRequest('POST', 'https://example.com/admin/login'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => str_repeat('z', 64)])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => str_repeat('z', 64)]),
            'missing candidate' => (new ServerRequest('POST', 'https://example.com/admin/login'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]),
            'mismatched form token' => (new ServerRequest('POST', 'https://example.com/admin/login'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => $otherToken]),
            'empty form token does not fall back to header' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                [CsrfMiddleware::CSRF_HEADER => self::validToken()],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => '']),
            'non-string form token does not fall back to header' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                [CsrfMiddleware::CSRF_HEADER => self::validToken()],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => [self::validToken()]]),
            'mismatched header token' => (new ServerRequest(
                'DELETE',
                'https://example.com/admin/login',
                [CsrfMiddleware::CSRF_HEADER => $otherToken],
            ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]),
        ];

        foreach ($cases as $label => $request) {
            $handlerCalled = false;
            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function () use (&$handlerCalled): void {
                        $handlerCalled = true;
                    },
                ),
            );

            self::assertFalse($handlerCalled, "Handler must not run for case: {$label}");
            $this->assertForbiddenProblemDetails($response, '/admin/login', $label);
        }

        // Empty URI path omits "instance" from Problem Details payload.
        $emptyPathResponse = $middleware->process(
            new ServerRequest('POST', 'https://example.com'),
            $this->stubHandler(new Response(200)),
        );
        $this->assertForbiddenProblemDetails($emptyPathResponse, null, 'empty path');
    }

    public function testStripsIncomingSpoofedTokenAttributeBeforeHandling(): void
    {
        $middleware = $this->createMiddleware();

        // Spoofed attribute on GET without cookie is replaced with fresh 64-char hex token.
        $capturedOnFreshGet = null;
        $middleware->process(
            (new ServerRequest('GET', 'https://example.com/login'))
                ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'spoofed-token'),
            $this->capturingHandler(
                new Response(200),
                static function (ServerRequestInterface $req) use (&$capturedOnFreshGet): void {
                    $capturedOnFreshGet = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                },
            ),
        );
        self::assertIsString($capturedOnFreshGet);
        self::assertNotSame('spoofed-token', $capturedOnFreshGet);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $capturedOnFreshGet);

        // Spoofed attribute on GET with valid cookie is replaced with cookie token.
        $capturedOnReuseGet = null;
        $middleware->process(
            (new ServerRequest('GET', 'https://example.com/login'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'spoofed-token'),
            $this->capturingHandler(
                new Response(200),
                static function (ServerRequestInterface $req) use (&$capturedOnReuseGet): void {
                    $capturedOnReuseGet = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                },
            ),
        );
        self::assertSame(self::validToken(), $capturedOnReuseGet);

        // Spoofed attribute on POST with valid token is replaced with verified cookie token.
        $capturedOnPost = null;
        $middleware->process(
            (new ServerRequest('POST', 'https://example.com/login'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()])
                ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'spoofed-token'),
            $this->capturingHandler(
                new Response(200),
                static function (ServerRequestInterface $req) use (&$capturedOnPost): void {
                    $capturedOnPost = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                },
            ),
        );
        self::assertSame(self::validToken(), $capturedOnPost);
    }

    public function testSecFetchSiteEnforcement(): void
    {
        $middleware = $this->createMiddleware();

        foreach (['same-origin', '  SAME-ORIGIN  ', ''] as $allowedValue) {
            $headers = $allowedValue === '' ? ['Sec-Fetch-Site' => '   '] : ['Sec-Fetch-Site' => $allowedValue];
            $request = (new ServerRequest('POST', 'https://example.com/login', $headers))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

            $response = $middleware->process($request, $this->stubHandler(new Response(200)));
            self::assertSame(200, $response->getStatusCode(), "Expected 200 for Sec-Fetch-Site '{$allowedValue}'");
        }

        foreach (['cross-site', 'same-site', 'none', 'unknown', 'same-origin, cross-site'] as $rejectedValue) {
            $request = (new ServerRequest('POST', 'https://example.com/login', ['Sec-Fetch-Site' => $rejectedValue]))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

            $response = $middleware->process($request, $this->stubHandler(new Response(200)));
            $this->assertForbiddenProblemDetails($response, '/login', "Sec-Fetch-Site={$rejectedValue}");
        }
    }

    public function testOriginHeaderValidationPortNormalizationAndEnforceOriginCheckFlag(): void
    {
        $middleware = $this->createMiddleware();

        $allowedCases = [
            'exact https' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'https://example.com']),
            'https explicit default port 443' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'https://example.com:443']),
            'http explicit default port 80' => new ServerRequest('POST', 'http://example.com/login', ['Origin' => 'http://example.com:80']),
            'case insensitive scheme and host' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'HTTPS://EXAMPLE.COM:443']),
            'custom port match' => new ServerRequest('POST', 'https://example.com:8443/login', ['Origin' => 'https://example.com:8443']),
            'ipv6 host match' => new ServerRequest('POST', 'https://[::1]:8443/login', ['Origin' => 'https://[::1]:8443']),
            'min valid port 1' => new ServerRequest('POST', 'http://example.com:1/login', ['Origin' => 'http://example.com:1']),
            'max valid port 65535' => new ServerRequest('POST', 'http://example.com:65535/login', ['Origin' => 'http://example.com:65535']),
            'host header fallback default port' => new ServerRequest('POST', '/login', ['Host' => 'example.com', 'Origin' => 'http://example.com:80']),
            'host header fallback custom port' => new ServerRequest('POST', '/login', ['Host' => 'example.com:8080', 'Origin' => 'http://example.com:8080']),
            'scheme with empty uri host uses host header' => new ServerRequest('POST', (new Uri('/login'))->withScheme('https'), ['Host' => 'example.com', 'Origin' => 'https://example.com:443']),
            'both headers valid' => new ServerRequest('POST', 'https://example.com/login', ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://example.com']),
        ];

        foreach ($allowedCases as $label => $request) {
            $authenticatedRequest = $request
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

            $response = $middleware->process($authenticatedRequest, $this->stubHandler(new Response(200)));
            self::assertSame(200, $response->getStatusCode(), "Expected 200 for origin case: {$label}");
        }

        $rejectedCases = [
            'origin null' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'null']),
            'origin NULL uppercase' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'NULL']),
            'mismatched host' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'https://evil.example']),
            'mismatched scheme' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'http://example.com']),
            'mismatched port' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'https://example.com:8443']),
            'http with port 443' => new ServerRequest('POST', 'http://example.com/login', ['Origin' => 'http://example.com:443']),
            'origin with trailing slash' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'https://example.com/']),
            'origin with userinfo' => new ServerRequest('POST', 'https://example.com/login', ['Origin' => 'https://user@example.com']),
            'origin with port 0' => new ServerRequest('POST', 'http://example.com/login', ['Origin' => 'http://example.com:0']),
            'origin with port 65536' => new ServerRequest('POST', 'http://example.com/login', ['Origin' => 'http://example.com:65536']),
            'relative uri without host header' => new ServerRequest('POST', '/login', ['Origin' => 'http://example.com']),
            'relative uri with invalid host header' => new ServerRequest('POST', '/login', ['Host' => 'example.com/evil', 'Origin' => 'http://example.com']),
            'relative uri scheme mismatch' => new ServerRequest('POST', '/login', ['Host' => 'example.com', 'Origin' => 'https://example.com']),
            'valid Sec-Fetch-Site with bad Origin' => new ServerRequest('POST', 'https://example.com/login', ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'https://evil.example']),
            'valid Origin with bad Sec-Fetch-Site' => new ServerRequest('POST', 'https://example.com/login', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://example.com']),
        ];

        foreach ($rejectedCases as $label => $request) {
            $authenticatedRequest = $request
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

            $response = $middleware->process($authenticatedRequest, $this->stubHandler(new Response(200)));
            $this->assertForbiddenProblemDetails($response, '/login', "origin case: {$label}");
        }

        // enforceOriginCheck: false skips Layer 1 while still enforcing Layer 2.
        $noOriginCheck = $this->createMiddleware(enforceOriginCheck: false);

        $crossOriginValidToken = (new ServerRequest(
            'POST',
            'https://example.com/login',
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example'],
        ))
            ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
            ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

        self::assertSame(200, $noOriginCheck->process($crossOriginValidToken, $this->stubHandler(new Response(200)))->getStatusCode());

        $crossOriginMissingToken = new ServerRequest(
            'POST',
            'https://example.com/login',
            ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example'],
        );
        $this->assertForbiddenProblemDetails(
            $noOriginCheck->process($crossOriginMissingToken, $this->stubHandler(new Response(200))),
            '/login',
            'enforceOriginCheck=false still enforces Layer 2',
        );
    }

    public function testOriginNullRequiresSameOriginSecFetchSiteAndValidLayerTwoToken(): void
    {
        $middleware = $this->createMiddleware();
        $otherToken = str_repeat('b1', 32);

        $allowedCases = [
            'origin null with same-origin and form token' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'origin NULL with Same-Origin case variations' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                ['Origin' => 'NULL', 'Sec-Fetch-Site' => 'Same-Origin'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'origin Null with padded whitespace and SAME-ORIGIN' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                ['Origin' => '  Null  ', 'Sec-Fetch-Site' => '  SAME-ORIGIN  '],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'origin null with same-origin and header token' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                [
                    'Origin' => 'null',
                    'Sec-Fetch-Site' => 'same-origin',
                    CsrfMiddleware::CSRF_HEADER => self::validToken(),
                ],
            ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]),
        ];

        foreach ($allowedCases as $label => $request) {
            $capturedToken = null;
            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function (ServerRequestInterface $req) use (&$capturedToken): void {
                        $capturedToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                    },
                ),
            );

            self::assertSame(200, $response->getStatusCode(), "Expected 200 for case: {$label}");
            self::assertSame(self::validToken(), $capturedToken, "Expected verified token attribute for case: {$label}");
        }

        $rejectedLayerOneCases = [
            'origin null with omitted Sec-Fetch-Site' => ['Origin' => 'null'],
            'origin null with whitespace-only Sec-Fetch-Site' => ['Origin' => 'null', 'Sec-Fetch-Site' => '   '],
            'origin null with same-site' => ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-site'],
            'origin null with cross-site' => ['Origin' => 'null', 'Sec-Fetch-Site' => 'cross-site'],
            'origin null with none' => ['Origin' => 'null', 'Sec-Fetch-Site' => 'none'],
            'origin NULL with omitted Sec-Fetch-Site' => ['Origin' => 'NULL'],
            'origin NULL with same-site' => ['Origin' => 'NULL', 'Sec-Fetch-Site' => 'Same-Site'],
            'origin NULL with cross-site' => ['Origin' => 'NULL', 'Sec-Fetch-Site' => 'Cross-Site'],
            'origin NULL with none' => ['Origin' => 'NULL', 'Sec-Fetch-Site' => 'None'],
            'origin list containing null with same-origin' => ['Origin' => 'null, https://example.com', 'Sec-Fetch-Site' => 'same-origin'],
        ];

        foreach ($rejectedLayerOneCases as $label => $headers) {
            $handlerCalled = false;
            $request = (new ServerRequest('POST', 'https://example.com/admin/login/one-time', $headers))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]);

            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function () use (&$handlerCalled): void {
                        $handlerCalled = true;
                    },
                ),
            );

            self::assertFalse($handlerCalled, "Handler must not run for case: {$label}");
            $this->assertForbiddenProblemDetails($response, '/admin/login/one-time', $label);
        }

        $rejectedLayerTwoCases = [
            'origin null + same-origin + missing cookie' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'],
            ))->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'origin null + same-origin + missing candidate token' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'],
            ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]),
            'origin null + same-origin + mismatched form token' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => $otherToken]),
            'origin NULL + Same-Origin + mismatched header token' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login/one-time',
                [
                    'Origin' => 'NULL',
                    'Sec-Fetch-Site' => 'Same-Origin',
                    CsrfMiddleware::CSRF_HEADER => $otherToken,
                ],
            ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]),
        ];

        foreach ($rejectedLayerTwoCases as $label => $request) {
            $handlerCalled = false;
            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function () use (&$handlerCalled): void {
                        $handlerCalled = true;
                    },
                ),
            );

            self::assertFalse($handlerCalled, "Handler must not run for case: {$label}");
            $this->assertForbiddenProblemDetails($response, '/admin/login/one-time', $label);
        }
    }

    public function testCustomFailureResponderInvokedOnLayerOneAndLayerTwoFailuresWithDefaultFallback(): void
    {
        $customResponse = new Response(
            403,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Custom-Csrf' => '1',
            ],
            '<h1>403 Forbidden</h1>',
        );

        /** @var list<ServerRequestInterface> $capturedRequests */
        $capturedRequests = [];
        $responder = new class ($customResponse, $capturedRequests) implements CsrfFailureResponderInterface {
            /**
             * @param list<ServerRequestInterface> $capturedRequests
             */
            public function __construct(
                private readonly ResponseInterface $response,
                public array &$capturedRequests,
            ) {}

            public function respond(ServerRequestInterface $request): ResponseInterface
            {
                $this->capturedRequests[] = $request;

                return $this->response;
            }
        };

        $middleware = $this->createMiddleware(failureResponder: $responder);
        $otherToken = str_repeat('c2', 32);

        $failingRequests = [
            'layer 1 cross-site' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                ['Sec-Fetch-Site' => 'cross-site', 'Accept' => 'text/html'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()])
                ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'spoofed'),
            'layer 1 origin null without Sec-Fetch-Site' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                ['Origin' => 'null', 'Accept' => 'text/html'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'layer 2 missing cookie' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                ['Accept' => 'text/html'],
            ))->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            'layer 2 missing candidate' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                ['Accept' => 'text/html'],
            ))->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()]),
            'layer 2 mismatched token' => (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                ['Accept' => 'text/html'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => $otherToken]),
        ];

        $expectedCount = 0;
        foreach ($failingRequests as $label => $request) {
            $handlerCalled = false;
            $response = $middleware->process(
                $request,
                $this->capturingHandler(
                    new Response(200),
                    static function () use (&$handlerCalled): void {
                        $handlerCalled = true;
                    },
                ),
            );

            $expectedCount++;
            self::assertFalse($handlerCalled, "Handler must not run for case: {$label}");
            self::assertSame($customResponse, $response, "Expected custom response for case: {$label}");
            self::assertCount($expectedCount, $capturedRequests);
            self::assertSame('/admin/login', $capturedRequests[$expectedCount - 1]->getUri()->getPath());
            self::assertSame('text/html', $capturedRequests[$expectedCount - 1]->getHeaderLine('Accept'));
            self::assertNull(
                $capturedRequests[$expectedCount - 1]->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE),
                "Spoofed token attribute must be stripped before custom responder runs ({$label})",
            );
        }

        // Custom responder is not invoked on safe or valid mutating requests.
        $safeResponse = $middleware->process(
            new ServerRequest('GET', 'https://example.com/admin/login'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame(200, $safeResponse->getStatusCode());

        $validPostResponse = $middleware->process(
            (new ServerRequest(
                'POST',
                'https://example.com/admin/login',
                ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin'],
            ))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => self::validToken()])
                ->withParsedBody([CsrfMiddleware::CSRF_FIELD => self::validToken()]),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame(200, $validPostResponse->getStatusCode());
        self::assertCount($expectedCount, $capturedRequests);

        // Default fallback (failureResponder: null) returns RFC 9457 Problem Details on Layer 1 & Layer 2.
        $defaultMiddleware = $this->createMiddleware(failureResponder: null);
        foreach ($failingRequests as $label => $request) {
            $response = $defaultMiddleware->process($request, $this->stubHandler(new Response(200)));
            $this->assertForbiddenProblemDetails($response, '/admin/login', "default fallback ({$label})");
        }
    }

    public function testOptionalPathPrefixScoping(): void
    {
        $scoped = $this->createMiddleware(pathPrefix: '/admin/login/');

        // Matching paths are protected on GET and POST.
        foreach (['/admin/login', '/admin/login/', '/admin/login/one-time'] as $matchingPath) {
            $getResponse = $scoped->process(
                new ServerRequest('GET', $matchingPath),
                $this->stubHandler(new Response(200)),
            );
            self::assertCount(1, $getResponse->getHeader('Set-Cookie'), "Expected Set-Cookie on {$matchingPath}");

            $postResponse = $scoped->process(
                new ServerRequest('POST', $matchingPath),
                $this->stubHandler(new Response(200)),
            );
            $this->assertForbiddenProblemDetails($postResponse, $matchingPath, "scoped POST {$matchingPath}");
        }

        // Non-matching paths (including prefix collisions) pass through untouched.
        foreach (['/', '/admin', '/admin/login-other', '/admin/login-other/x', '/api/v1/content'] as $nonMatchingPath) {
            $capturedAttr = null;
            $getResponse = $scoped->process(
                (new ServerRequest('GET', $nonMatchingPath))
                    ->withAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE, 'untouched'),
                $this->capturingHandler(
                    new Response(200),
                    static function (ServerRequestInterface $req) use (&$capturedAttr): void {
                        $capturedAttr = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                    },
                ),
            );
            self::assertSame([], $getResponse->getHeader('Set-Cookie'), "Unexpected Set-Cookie on {$nonMatchingPath}");
            self::assertSame('untouched', $capturedAttr);

            $postResponse = $scoped->process(
                new ServerRequest('POST', $nonMatchingPath),
                $this->stubHandler(new Response(200)),
            );
            self::assertSame(200, $postResponse->getStatusCode(), "Expected pass-through on {$nonMatchingPath}");
        }

        // Root prefix "/" (normalized from "///") matches all paths including empty URI path "".
        $rootScoped = $this->createMiddleware(pathPrefix: '///');
        $rootGet = $rootScoped->process(new ServerRequest('GET', '/contact'), $this->stubHandler(new Response(200)));
        self::assertCount(1, $rootGet->getHeader('Set-Cookie'));

        $emptyPathGet = $rootScoped->process(new ServerRequest('GET', 'https://example.test'), $this->stubHandler(new Response(200)));
        self::assertCount(1, $emptyPathGet->getHeader('Set-Cookie'));

        $emptyPathPost = $this->createMiddleware(pathPrefix: '/')->process(
            new ServerRequest('POST', 'https://example.test'),
            $this->stubHandler(new Response(200)),
        );
        $this->assertForbiddenProblemDetails($emptyPathPost, null, 'root-scoped POST with empty path');
    }

    public function testPathPrefixNormalizationMatchesRouterForEmptyMissingAndRepeatedSlashes(): void
    {
        $routes = new RouteCollection();
        $routes->add(new Route(
            name: 'home.submit',
            methods: ['POST'],
            path: '/',
            handler: static fn(): ResponseInterface => new Response(200),
        ));
        $routes->add(new Route(
            name: 'admin.delete',
            methods: ['POST'],
            path: '/admin/delete',
            handler: static fn(): ResponseInterface => new Response(200),
        ));
        $router = new Router($routes);

        // Empty path matches Router::match('POST', '') -> '/' and is rejected by CsrfMiddleware(pathPrefix: '/').
        self::assertSame('home.submit', $router->match('POST', '')->route->name);
        $rootResponse = $this->createMiddleware(pathPrefix: '/')->process(
            new ServerRequest('POST', 'https://example.test'),
            $this->stubHandler(new Response(200)),
        );
        $this->assertForbiddenProblemDetails($rootResponse, null, 'empty path root POST');

        // Repeated leading/trailing slashes on configured pathPrefix are collapsed identically to Router.
        $adminScoped = $this->createMiddleware(pathPrefix: '//admin///');

        $rawPaths = [
            'missing leading slash' => 'admin/delete',
            'repeated leading slashes' => '//admin/delete',
            'trailing slash' => '/admin/delete/',
            'exact prefix missing leading slash' => 'admin',
            'exact prefix repeated leading slashes' => '///admin///',
        ];

        foreach ($rawPaths as $label => $rawPath) {
            if (str_contains($rawPath, 'delete')) {
                self::assertSame('admin.delete', $router->match('POST', $rawPath)->route->name, "Router parity for {$label}");
            }

            $request = $this->requestWithRawPath('POST', $rawPath);
            self::assertSame($rawPath, $request->getUri()->getPath(), "Stub URI must preserve raw path for {$label}");

            $response = $adminScoped->process($request, $this->stubHandler(new Response(200)));
            $this->assertForbiddenProblemDetails($response, $rawPath, $label);
        }

        // Prefix collision with missing/repeated leading slashes still passes through untouched.
        foreach (['admin-other/delete', '//admin-other/delete', ''] as $nonMatchingRawPath) {
            $request = $this->requestWithRawPath('POST', $nonMatchingRawPath);
            $response = $adminScoped->process($request, $this->stubHandler(new Response(200)));
            self::assertSame(200, $response->getStatusCode(), "Expected pass-through for raw path '{$nonMatchingRawPath}'");
        }
    }

    public function testCookieOptionsAndClearCookieHeader(): void
    {
        // Auto-detected Secure on http vs https (case-insensitive).
        $auto = $this->createMiddleware();
        $httpSetCookie = $auto->process(new ServerRequest('GET', 'http://example.com/form'), $this->stubHandler(new Response(200)))->getHeaderLine('Set-Cookie');
        self::assertStringNotContainsString('; Secure', $httpSetCookie);

        $httpsSetCookie = $auto->process(new ServerRequest('GET', 'HTTPS://example.com/form'), $this->stubHandler(new Response(200)))->getHeaderLine('Set-Cookie');
        self::assertStringEndsWith('; Secure', $httpsSetCookie);

        // Explicit secureCookie: true on http.
        $forcedSecure = $this->createMiddleware(secureCookie: true);
        $forcedSecureHeader = $forcedSecure->process(new ServerRequest('GET', 'http://example.com/form'), $this->stubHandler(new Response(200)))->getHeaderLine('Set-Cookie');
        self::assertStringEndsWith('; Secure', $forcedSecureHeader);

        // Explicit secureCookie: false on https.
        $forcedInsecure = $this->createMiddleware(secureCookie: false);
        $forcedInsecureHeader = $forcedInsecure->process(new ServerRequest('GET', 'https://example.com/form'), $this->stubHandler(new Response(200)))->getHeaderLine('Set-Cookie');
        self::assertStringNotContainsString('; Secure', $forcedInsecureHeader);

        // SameSite=None with secureCookie: null forces Secure even on http.
        $sameSiteNone = $this->createMiddleware(sameSite: 'None', secureCookie: null);
        $sameSiteNoneHeader = $sameSiteNone->process(new ServerRequest('GET', 'http://example.com/form'), $this->stubHandler(new Response(200)))->getHeaderLine('Set-Cookie');
        self::assertStringEndsWith('; SameSite=None; Secure', $sameSiteNoneHeader);

        // Custom cookie name, path, httpOnly: false, maxAgeSeconds: 0 and 3600, sameSite: Strict.
        $customZeroAge = $this->createMiddleware(
            cookieName: 'custom_csrf',
            cookiePath: '/admin',
            secureCookie: false,
            sameSite: 'Strict',
            httpOnly: false,
            maxAgeSeconds: 0,
        );
        $capturedCustomToken = null;
        $customResponse = $customZeroAge->process(
            new ServerRequest('GET', 'https://example.com/admin/login'),
            $this->capturingHandler(
                new Response(200),
                static function (ServerRequestInterface $req) use (&$capturedCustomToken): void {
                    $capturedCustomToken = $req->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
                },
            ),
        );
        self::assertIsString($capturedCustomToken);
        self::assertSame(
            sprintf('custom_csrf=%s; Path=/admin; Max-Age=0; SameSite=Strict', $capturedCustomToken),
            $customResponse->getHeaderLine('Set-Cookie'),
        );

        $customMaxAge = $this->createMiddleware(maxAgeSeconds: 3600, secureCookie: true);
        $customMaxAgeHeader = $customMaxAge->process(new ServerRequest('GET', 'http://example.com/form'), $this->stubHandler(new Response(200)))->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('; Max-Age=3600; HttpOnly; SameSite=Lax; Secure', $customMaxAgeHeader);

        // clearCookieHeader defaults and custom options.
        self::assertSame(
            'phrame_csrf=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/; HttpOnly; SameSite=Lax; Secure',
            CsrfMiddleware::clearCookieHeader(),
        );
        self::assertSame(
            'custom_csrf=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/admin; SameSite=Strict',
            CsrfMiddleware::clearCookieHeader(
                name: 'custom_csrf',
                path: '/admin',
                secure: false,
                sameSite: 'Strict',
                httpOnly: false,
            ),
        );
        self::assertSame(
            'phrame_csrf=; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; Path=/; HttpOnly; SameSite=None; Secure',
            CsrfMiddleware::clearCookieHeader(sameSite: 'None', secure: true),
        );
    }

    public function testConstructorAndClearCookieHeaderValidationGuards(): void
    {
        foreach (['', 'bad name', 'bad;name', "bad\r\nname", 'bad=name'] as $invalidName) {
            try {
                $this->createMiddleware(cookieName: $invalidName);
                self::fail("Expected InvalidArgumentException for cookieName '{$invalidName}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid CSRF cookie name.', $exception->getMessage());
            }

            try {
                CsrfMiddleware::clearCookieHeader(name: $invalidName);
                self::fail("Expected InvalidArgumentException in clearCookieHeader for name '{$invalidName}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid CSRF cookie name.', $exception->getMessage());
            }
        }

        foreach (['', 'admin', '/bad;path', "/bad\npath", "/bad\x7Fpath"] as $invalidPath) {
            try {
                $this->createMiddleware(cookiePath: $invalidPath);
                self::fail("Expected InvalidArgumentException for cookiePath '{$invalidPath}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid CSRF cookie path.', $exception->getMessage());
            }

            try {
                CsrfMiddleware::clearCookieHeader(path: $invalidPath);
                self::fail("Expected InvalidArgumentException in clearCookieHeader for path '{$invalidPath}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid CSRF cookie path.', $exception->getMessage());
            }
        }

        foreach (['', 'lax', 'strict', 'none', 'Invalid'] as $invalidSameSite) {
            try {
                $this->createMiddleware(sameSite: $invalidSameSite);
                self::fail("Expected InvalidArgumentException for sameSite '{$invalidSameSite}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid CSRF cookie SameSite attribute.', $exception->getMessage());
            }

            try {
                CsrfMiddleware::clearCookieHeader(sameSite: $invalidSameSite);
                self::fail("Expected InvalidArgumentException in clearCookieHeader for sameSite '{$invalidSameSite}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid CSRF cookie SameSite attribute.', $exception->getMessage());
            }
        }

        try {
            $this->createMiddleware(sameSite: 'None', secureCookie: false);
            self::fail('Expected InvalidArgumentException for SameSite=None with secureCookie=false.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('SameSite=None cookies require the Secure attribute.', $exception->getMessage());
        }

        try {
            CsrfMiddleware::clearCookieHeader(sameSite: 'None', secure: false);
            self::fail('Expected InvalidArgumentException in clearCookieHeader for SameSite=None with secure=false.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('SameSite=None cookies require the Secure attribute.', $exception->getMessage());
        }

        try {
            $this->createMiddleware(maxAgeSeconds: -1);
            self::fail('Expected InvalidArgumentException for negative maxAgeSeconds.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Cookie Max-Age must be null or a non-negative integer.', $exception->getMessage());
        }

        foreach (['', 'admin', 'relative/path'] as $invalidPrefix) {
            try {
                $this->createMiddleware(pathPrefix: $invalidPrefix);
                self::fail("Expected InvalidArgumentException for pathPrefix '{$invalidPrefix}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Path prefix must start with "/".', $exception->getMessage());
            }
        }
    }

    public function testRoutingModuleDoesNotAutoRegisterCsrfMiddleware(): void
    {
        $psr17 = new Psr17Factory();

        $provider = new class ($psr17) implements RouteProviderInterface {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function registerRoutes(RouteCollection $routes): void
            {
                $routes->add(new Route(
                    name: 'api.submit',
                    methods: ['GET', 'POST'],
                    path: '/api/submit',
                    handler: fn(ServerRequestInterface $request): ResponseInterface => $this->psr17->createResponse(200)
                        ->withHeader('Content-Type', 'application/json')
                        ->withBody($this->psr17->createStream(
                            json_encode(['hasToken' => $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE) !== null], JSON_THROW_ON_ERROR),
                        )),
                ));
            }
        };

        $module = new class ($provider) implements ModuleInterface {
            public function __construct(private readonly RouteProviderInterface $provider) {}

            public function name(): string
            {
                return 'test.csrf_opt_in';
            }

            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('test.provider', fn(): RouteProviderInterface => $this->provider, [RouteProviderInterface::SERVICE_TAG]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([new RoutingModule(), $module]);
        $kernel->boot();

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $getResponse = $httpKernel->handle($psr17->createServerRequest('GET', '/api/submit'));
        self::assertSame(200, $getResponse->getStatusCode());
        self::assertSame([], $getResponse->getHeader('Set-Cookie'));
        self::assertSame('{"hasToken":false}', (string) $getResponse->getBody());

        $postResponse = $httpKernel->handle($psr17->createServerRequest('POST', '/api/submit'));
        self::assertSame(200, $postResponse->getStatusCode());
        self::assertSame('{"hasToken":false}', (string) $postResponse->getBody());
    }

    private function createMiddleware(
        string $cookieName = CsrfMiddleware::DEFAULT_COOKIE_NAME,
        string $cookiePath = CsrfMiddleware::DEFAULT_COOKIE_PATH,
        ?bool $secureCookie = null,
        string $sameSite = CsrfMiddleware::DEFAULT_SAME_SITE,
        bool $httpOnly = true,
        ?int $maxAgeSeconds = null,
        bool $enforceOriginCheck = true,
        ?string $pathPrefix = null,
        ?CsrfFailureResponderInterface $failureResponder = null,
    ): CsrfMiddleware {
        $psr17 = new Psr17Factory();

        return new CsrfMiddleware(
            responseFactory: $psr17,
            streamFactory: $psr17,
            cookieName: $cookieName,
            cookiePath: $cookiePath,
            secureCookie: $secureCookie,
            sameSite: $sameSite,
            httpOnly: $httpOnly,
            maxAgeSeconds: $maxAgeSeconds,
            enforceOriginCheck: $enforceOriginCheck,
            pathPrefix: $pathPrefix,
            failureResponder: $failureResponder,
        );
    }

    private function assertForbiddenProblemDetails(ResponseInterface $response, ?string $expectedInstance, string $context): void
    {
        self::assertSame(403, $response->getStatusCode(), "Expected 403 for {$context}");
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'), "Expected problem+json for {$context}");
        self::assertSame(CsrfMiddleware::CACHE_CONTROL_NO_STORE, $response->getHeaderLine('Cache-Control'), "Expected no-store for {$context}");

        self::assertSame(ProblemType::FORBIDDEN, CsrfMiddleware::FORBIDDEN_TYPE);
        self::assertSame('https://phramecms.org/problems/forbidden', CsrfMiddleware::FORBIDDEN_TYPE);

        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $expected = [
            'type' => 'https://phramecms.org/problems/forbidden',
            'title' => 'Forbidden',
            'status' => 403,
            'detail' => 'Invalid or missing CSRF token.',
        ];
        if ($expectedInstance !== null) {
            $expected['instance'] = $expectedInstance;
        }

        self::assertSame($expected, $decoded, "Unexpected Problem Details payload for {$context}");
    }

    private function requestWithRawPath(string $method, string $rawPath): ServerRequestInterface
    {
        $baseUri = new Uri('https://example.test');
        $rawUri = new class ($baseUri, $rawPath) implements UriInterface {
            public function __construct(
                private readonly UriInterface $inner,
                private readonly string $rawPath,
            ) {}

            public function getScheme(): string
            {
                return $this->inner->getScheme();
            }

            public function getAuthority(): string
            {
                return $this->inner->getAuthority();
            }

            public function getUserInfo(): string
            {
                return $this->inner->getUserInfo();
            }

            public function getHost(): string
            {
                return $this->inner->getHost();
            }

            public function getPort(): ?int
            {
                return $this->inner->getPort();
            }

            public function getPath(): string
            {
                return $this->rawPath;
            }

            public function getQuery(): string
            {
                return $this->inner->getQuery();
            }

            public function getFragment(): string
            {
                return $this->inner->getFragment();
            }

            public function withScheme(string $scheme): UriInterface
            {
                return new self($this->inner->withScheme($scheme), $this->rawPath);
            }

            public function withUserInfo(string $user, ?string $password = null): UriInterface
            {
                return new self($this->inner->withUserInfo($user, $password), $this->rawPath);
            }

            public function withHost(string $host): UriInterface
            {
                return new self($this->inner->withHost($host), $this->rawPath);
            }

            public function withPort(?int $port): UriInterface
            {
                return new self($this->inner->withPort($port), $this->rawPath);
            }

            public function withPath(string $path): UriInterface
            {
                return new self($this->inner, $path);
            }

            public function withQuery(string $query): UriInterface
            {
                return new self($this->inner->withQuery($query), $this->rawPath);
            }

            public function withFragment(string $fragment): UriInterface
            {
                return new self($this->inner->withFragment($fragment), $this->rawPath);
            }

            public function __toString(): string
            {
                return $this->inner->getScheme() . '://' . $this->inner->getHost() . $this->rawPath;
            }
        };

        return (new ServerRequest($method, 'https://example.test'))->withUri($rawUri);
    }

    private function stubHandler(ResponseInterface $response): RequestHandlerInterface
    {
        return new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };
    }

    /**
     * @param callable(ServerRequestInterface): void $onRequest
     */
    private function capturingHandler(ResponseInterface $response, callable $onRequest): RequestHandlerInterface
    {
        return new class ($response, $onRequest) implements RequestHandlerInterface {
            /**
             * @param callable(ServerRequestInterface): void $onRequest
             */
            public function __construct(
                private readonly ResponseInterface $response,
                private readonly mixed $onRequest,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ($this->onRequest)($request);

                return $this->response;
            }
        };
    }
}

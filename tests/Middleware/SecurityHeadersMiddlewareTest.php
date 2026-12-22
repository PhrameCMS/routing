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
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\Router;
use PhrameCms\Routing\RoutingModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionNamedType;

final class SecurityHeadersMiddlewareTest extends TestCase
{
    public function testPublicSignaturesUseOnlyPsrInterfaces(): void
    {
        $reflection = new ReflectionClass(SecurityHeadersMiddleware::class);
        $process = $reflection->getMethod('process');
        $params = $process->getParameters();

        self::assertCount(2, $params);
        self::assertInstanceOf(ReflectionNamedType::class, $params[0]->getType());
        self::assertSame(ServerRequestInterface::class, $params[0]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $params[1]->getType());
        self::assertSame(RequestHandlerInterface::class, $params[1]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $process->getReturnType());
        self::assertSame(ResponseInterface::class, $process->getReturnType()->getName());
    }

    public function testDefaultConfigurationAppliesStrictSecurityHeadersAndNoStoreOnAllPaths(): void
    {
        $middleware = new SecurityHeadersMiddleware();

        foreach (['/', '/posts/hello', '/assets/app.css'] as $path) {
            $response = $middleware->process(
                new ServerRequest('GET', $path),
                $this->stubHandler(new Response(200, [
                    'Content-Type' => 'text/html; charset=utf-8',
                    'Cache-Control' => 'public, max-age=60',
                ], '<h1>Hello</h1>')),
            );

            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY,
                $response->getHeaderLine('Content-Security-Policy'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_X_FRAME_OPTIONS,
                $response->getHeaderLine('X-Frame-Options'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_X_CONTENT_TYPE_OPTIONS,
                $response->getHeaderLine('X-Content-Type-Options'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_REFERRER_POLICY,
                $response->getHeaderLine('Referrer-Policy'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_HTML_CACHE_CONTROL,
                $response->getHeaderLine('Cache-Control'),
            );
        }

        // Empty URI path normalizes to "/" and receives full security headers.
        foreach (['GET', 'POST'] as $method) {
            $emptyPathResponse = $middleware->process(
                new ServerRequest($method, 'https://example.test'),
                $this->stubHandler(new Response(200)),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY,
                $emptyPathResponse->getHeaderLine('Content-Security-Policy'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_X_FRAME_OPTIONS,
                $emptyPathResponse->getHeaderLine('X-Frame-Options'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_X_CONTENT_TYPE_OPTIONS,
                $emptyPathResponse->getHeaderLine('X-Content-Type-Options'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_REFERRER_POLICY,
                $emptyPathResponse->getHeaderLine('Referrer-Policy'),
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_HTML_CACHE_CONTROL,
                $emptyPathResponse->getHeaderLine('Cache-Control'),
            );
        }
    }

    public function testPathAndAssetsPrefixNormalizationMatchesRouterForMissingAndRepeatedSlashes(): void
    {
        $routes = new RouteCollection();
        $routes->add(new Route(
            name: 'admin.delete',
            methods: ['POST'],
            path: '/admin/delete',
            handler: static fn(): ResponseInterface => new Response(200),
        ));
        $router = new Router($routes);

        $middleware = new SecurityHeadersMiddleware(
            pathPrefix: '//admin///',
            assetsPrefix: '//admin/assets///',
        );

        foreach (['admin/delete', '//admin/delete', '/admin/delete/'] as $rawPath) {
            self::assertSame('admin.delete', $router->match('POST', $rawPath)->route->name);

            $request = $this->requestWithRawPath('POST', $rawPath);
            self::assertSame($rawPath, $request->getUri()->getPath());

            $response = $middleware->process($request, $this->stubHandler(new Response(200)));
            self::assertSame(SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY, $response->getHeaderLine('Content-Security-Policy'));
            self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        }

        foreach (['admin/assets/app.css', '//admin/assets/app.css', '/admin/assets/app.css'] as $rawAssetPath) {
            $request = $this->requestWithRawPath('GET', $rawAssetPath);
            $response = $middleware->process($request, $this->stubHandler(new Response(200)));
            self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
            self::assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
        }

        foreach (['', 'admin-other/delete', '//admin-other/delete'] as $nonMatchingRawPath) {
            $request = $this->requestWithRawPath('GET', $nonMatchingRawPath);
            $response = $middleware->process($request, $this->stubHandler(new Response(200)));
            self::assertFalse($response->hasHeader('Content-Security-Policy'));
            self::assertFalse($response->hasHeader('Cache-Control'));
        }
    }

    public function testPrefixMatchingHandlesExactNestedAndCollisionPaths(): void
    {
        $middleware = new SecurityHeadersMiddleware(pathPrefix: '/admin/');

        foreach (['/admin', '/admin/', '/admin/content/node/article'] as $matchingPath) {
            $response = $middleware->process(
                new ServerRequest('GET', $matchingPath),
                $this->stubHandler(new Response(200)),
            );

            self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'), "Missing header on {$matchingPath}");
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), "Missing Cache-Control on {$matchingPath}");
        }

        foreach (['/', '/api/v1/content', '/admin-other', '/admin-other/page', '/administrator'] as $nonMatchingPath) {
            $response = $middleware->process(
                new ServerRequest('GET', $nonMatchingPath),
                $this->stubHandler(new Response(200, ['Content-Type' => 'application/json'], '{}')),
            );

            self::assertFalse($response->hasHeader('Content-Security-Policy'), "Unexpected CSP on {$nonMatchingPath}");
            self::assertFalse($response->hasHeader('X-Frame-Options'), "Unexpected X-Frame-Options on {$nonMatchingPath}");
            self::assertFalse($response->hasHeader('X-Content-Type-Options'), "Unexpected X-Content-Type-Options on {$nonMatchingPath}");
            self::assertFalse($response->hasHeader('Referrer-Policy'), "Unexpected Referrer-Policy on {$nonMatchingPath}");
            self::assertFalse($response->hasHeader('Cache-Control'), "Unexpected Cache-Control on {$nonMatchingPath}");
        }
    }

    public function testAssetsPrefixAppliesAssetCacheControlOn2xxAnd3xxAndPreservesExistingHeader(): void
    {
        $middleware = new SecurityHeadersMiddleware(
            pathPrefix: '/admin',
            assetsPrefix: '/admin/assets',
        );

        // 200 asset response without Cache-Control receives default asset cache control.
        $okAsset = $middleware->process(
            new ServerRequest('GET', '/admin/assets/admin.css'),
            $this->stubHandler(new Response(200, ['Content-Type' => 'text/css'], 'body{}')),
        );
        self::assertSame('public, max-age=3600', $okAsset->getHeaderLine('Cache-Control'));
        self::assertSame('DENY', $okAsset->getHeaderLine('X-Frame-Options'));

        // 304 and 399 asset responses preserve handler Cache-Control or receive asset default.
        $notModifiedAsset = $middleware->process(
            new ServerRequest('GET', '/admin/assets/admin.js'),
            $this->stubHandler(new Response(304, ['Cache-Control' => 'public, max-age=7200'])),
        );
        self::assertSame('public, max-age=7200', $notModifiedAsset->getHeaderLine('Cache-Control'));

        $upper3xxAsset = $middleware->process(
            new ServerRequest('GET', '/admin/assets/redirect.js'),
            $this->stubHandler(new Response(399)),
        );
        self::assertSame('public, max-age=3600', $upper3xxAsset->getHeaderLine('Cache-Control'));

        // Non-2xx/3xx status codes fall back to htmlCacheControl.
        foreach ([199, 400, 404, 500] as $statusCode) {
            $errorAsset = $middleware->process(
                new ServerRequest('GET', '/admin/assets/missing.css'),
                $this->stubHandler(new Response($statusCode, ['Cache-Control' => 'public, max-age=60'])),
            );
            self::assertSame(
                'no-store',
                $errorAsset->getHeaderLine('Cache-Control'),
                "Expected no-store fallback for asset status {$statusCode}",
            );
            self::assertSame('DENY', $errorAsset->getHeaderLine('X-Frame-Options'));
        }

        // Prefix collision on assetsPrefix does NOT get asset cache treatment.
        $collisionAsset = $middleware->process(
            new ServerRequest('GET', '/admin/assets-other/file.css'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame('no-store', $collisionAsset->getHeaderLine('Cache-Control'));
    }

    public function testHtmlCacheControlNullLeavesCacheControlUntouched(): void
    {
        $middleware = new SecurityHeadersMiddleware(
            pathPrefix: '/',
            assetsPrefix: '/assets/',
            htmlCacheControl: null,
        );

        $withoutHeader = $middleware->process(
            new ServerRequest('GET', '/blog/welcome'),
            $this->stubHandler(new Response(200, ['Content-Type' => 'text/html'])),
        );
        self::assertFalse($withoutHeader->hasHeader('Cache-Control'));
        self::assertSame('DENY', $withoutHeader->getHeaderLine('X-Frame-Options'));

        $withHandlerCacheControl = $middleware->process(
            new ServerRequest('GET', '/blog/welcome'),
            $this->stubHandler(new Response(200, ['Cache-Control' => 'public, max-age=300'])),
        );
        self::assertSame('public, max-age=300', $withHandlerCacheControl->getHeaderLine('Cache-Control'));

        // 404 on asset also leaves Cache-Control untouched when htmlCacheControl is null.
        $missingAsset = $middleware->process(
            new ServerRequest('GET', '/assets/missing.css'),
            $this->stubHandler(new Response(404)),
        );
        self::assertFalse($missingAsset->hasHeader('Cache-Control'));
    }

    public function testPreservesNoReferrerPolicyAndNormalizesWeakerPolicies(): void
    {
        $middleware = new SecurityHeadersMiddleware();

        $exactNoReferrer = $middleware->process(
            new ServerRequest('GET', '/login/one-time/secret'),
            $this->stubHandler(new Response(200, ['Referrer-Policy' => 'no-referrer'])),
        );
        self::assertSame('no-referrer', $exactNoReferrer->getHeaderLine('Referrer-Policy'));

        $mixedCaseNoReferrer = $middleware->process(
            new ServerRequest('GET', '/login/one-time/secret'),
            $this->stubHandler(new Response(200, ['Referrer-Policy' => '  NO-REFERRER  '])),
        );
        self::assertSame('no-referrer', $mixedCaseNoReferrer->getHeaderLine('Referrer-Policy'));

        $weakerPolicy = $middleware->process(
            new ServerRequest('GET', '/login'),
            $this->stubHandler(new Response(200, ['Referrer-Policy' => 'unsafe-url'])),
        );
        self::assertSame('same-origin', $weakerPolicy->getHeaderLine('Referrer-Policy'));
    }

    public function testSupportsCustomHeaderValuesAndRootPrefixNormalization(): void
    {
        $middleware = new SecurityHeadersMiddleware(
            pathPrefix: '///',
            assetsPrefix: '/static/',
            contentSecurityPolicy: "default-src 'self'; img-src https:",
            xFrameOptions: 'SAMEORIGIN',
            xContentTypeOptions: 'nosniff',
            referrerPolicy: 'strict-origin-when-cross-origin',
            htmlCacheControl: 'private, max-age=60',
            assetCacheControl: 'public, max-age=86400, immutable',
        );

        $htmlResponse = $middleware->process(
            new ServerRequest('GET', '/about'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame("default-src 'self'; img-src https:", $htmlResponse->getHeaderLine('Content-Security-Policy'));
        self::assertSame('SAMEORIGIN', $htmlResponse->getHeaderLine('X-Frame-Options'));
        self::assertSame('nosniff', $htmlResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('strict-origin-when-cross-origin', $htmlResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('private, max-age=60', $htmlResponse->getHeaderLine('Cache-Control'));

        $assetResponse = $middleware->process(
            new ServerRequest('GET', '/static/theme.css'),
            $this->stubHandler(new Response(200)),
        );
        self::assertSame('public, max-age=86400, immutable', $assetResponse->getHeaderLine('Cache-Control'));
    }

    public function testPreservesExistingContentSecurityPolicyHeaderFromDownstreamResponder(): void
    {
        $svgCsp = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

        // Public site mount on "/" with theme assets prefix preserves sandboxed SVG CSP.
        $themeMiddleware = new SecurityHeadersMiddleware(
            pathPrefix: '/',
            assetsPrefix: '/theme/assets',
        );
        $themeSvgResponse = $themeMiddleware->process(
            new ServerRequest('GET', '/theme/assets/favicon.svg'),
            $this->stubHandler(new Response(200, [
                'Content-Type' => 'image/svg+xml',
                'Content-Security-Policy' => $svgCsp,
                'Cache-Control' => 'public, max-age=86400',
            ], '<svg/>')),
        );
        self::assertSame($svgCsp, $themeSvgResponse->getHeaderLine('Content-Security-Policy'));
        self::assertSame(SecurityHeadersMiddleware::DEFAULT_X_FRAME_OPTIONS, $themeSvgResponse->getHeaderLine('X-Frame-Options'));
        self::assertSame(SecurityHeadersMiddleware::DEFAULT_X_CONTENT_TYPE_OPTIONS, $themeSvgResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(SecurityHeadersMiddleware::DEFAULT_REFERRER_POLICY, $themeSvgResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('public, max-age=86400', $themeSvgResponse->getHeaderLine('Cache-Control'));

        // Admin prefix mount (mirroring AdminSecurityHeadersMiddleware) preserves sandboxed SVG CSP.
        $adminMiddleware = new SecurityHeadersMiddleware(
            pathPrefix: '/admin',
            assetsPrefix: '/admin/assets/',
        );
        foreach (['/admin/assets/favicon.svg', '/admin/assets/logo.svg'] as $adminSvgPath) {
            $adminSvgResponse = $adminMiddleware->process(
                new ServerRequest('GET', $adminSvgPath),
                $this->stubHandler(new Response(200, [
                    'Content-Type' => 'image/svg+xml',
                    'content-security-policy' => $svgCsp,
                ], '<svg/>')),
            );
            self::assertSame($svgCsp, $adminSvgResponse->getHeaderLine('Content-Security-Policy'));
            self::assertSame(SecurityHeadersMiddleware::DEFAULT_X_FRAME_OPTIONS, $adminSvgResponse->getHeaderLine('X-Frame-Options'));
            self::assertSame(SecurityHeadersMiddleware::DEFAULT_X_CONTENT_TYPE_OPTIONS, $adminSvgResponse->getHeaderLine('X-Content-Type-Options'));
            self::assertSame(SecurityHeadersMiddleware::DEFAULT_REFERRER_POLICY, $adminSvgResponse->getHeaderLine('Referrer-Policy'));
            self::assertSame(SecurityHeadersMiddleware::DEFAULT_ASSET_CACHE_CONTROL, $adminSvgResponse->getHeaderLine('Cache-Control'));
        }

        // Responses without an existing Content-Security-Policy still receive the configured default.
        $htmlResponse = $themeMiddleware->process(
            new ServerRequest('GET', '/posts/hello'),
            $this->stubHandler(new Response(200, ['Content-Type' => 'text/html; charset=utf-8'])),
        );
        self::assertSame(
            SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY,
            $htmlResponse->getHeaderLine('Content-Security-Policy'),
        );
    }

    public function testExcludePrefixesSkipsHeaderInjectionOnMatchingPathsAndPreservesNonExcludedDefaultBehavior(): void
    {
        $middleware = new SecurityHeadersMiddleware(
            pathPrefix: '/',
            assetsPrefix: '/theme/assets',
            excludePrefixes: ['//api///', '/mcp/', '/admin'],
        );

        foreach (['/api', '/api/', '/api/v1/content', '/mcp', '/mcp/rpc', '/admin', '/admin/assets/favicon.svg'] as $excludedPath) {
            $originalResponse = new Response(200, ['Content-Type' => 'application/json'], '{}');
            $response = $middleware->process(
                new ServerRequest('GET', $excludedPath),
                $this->stubHandler($originalResponse),
            );

            self::assertSame($originalResponse, $response, "Expected unchanged response on {$excludedPath}");
            self::assertFalse($response->hasHeader('Content-Security-Policy'), "Unexpected CSP on {$excludedPath}");
            self::assertFalse($response->hasHeader('X-Frame-Options'), "Unexpected X-Frame-Options on {$excludedPath}");
            self::assertFalse($response->hasHeader('X-Content-Type-Options'), "Unexpected X-Content-Type-Options on {$excludedPath}");
            self::assertFalse($response->hasHeader('Referrer-Policy'), "Unexpected Referrer-Policy on {$excludedPath}");
            self::assertFalse($response->hasHeader('Cache-Control'), "Unexpected Cache-Control on {$excludedPath}");
        }

        // Unnormalized raw request paths matching normalized excludePrefixes are also excluded.
        foreach (['api/v1/content', '//api/v1/content', 'mcp', '//mcp/rpc/'] as $rawExcludedPath) {
            $originalResponse = new Response(200, ['Content-Type' => 'application/json'], '{}');
            $response = $middleware->process(
                $this->requestWithRawPath('GET', $rawExcludedPath),
                $this->stubHandler($originalResponse),
            );

            self::assertSame($originalResponse, $response, "Expected unchanged response on raw path {$rawExcludedPath}");
        }

        // Non-excluded paths — including segment-boundary collision paths — still receive headers.
        foreach (['/', '/posts/hello', '/api-docs', '/api-docs/v1', '/mcp-status', '/administrator'] as $includedPath) {
            $response = $middleware->process(
                new ServerRequest('GET', $includedPath),
                $this->stubHandler(new Response(200, ['Content-Type' => 'text/html'])),
            );

            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY,
                $response->getHeaderLine('Content-Security-Policy'),
                "Missing CSP on {$includedPath}",
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_X_FRAME_OPTIONS,
                $response->getHeaderLine('X-Frame-Options'),
                "Missing X-Frame-Options on {$includedPath}",
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_X_CONTENT_TYPE_OPTIONS,
                $response->getHeaderLine('X-Content-Type-Options'),
                "Missing X-Content-Type-Options on {$includedPath}",
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_REFERRER_POLICY,
                $response->getHeaderLine('Referrer-Policy'),
                "Missing Referrer-Policy on {$includedPath}",
            );
            self::assertSame(
                SecurityHeadersMiddleware::DEFAULT_HTML_CACHE_CONTROL,
                $response->getHeaderLine('Cache-Control'),
                "Missing Cache-Control on {$includedPath}",
            );
        }

        // Root excludePrefix ("///") normalizes to "/" and excludes all paths.
        $excludeAllMiddleware = new SecurityHeadersMiddleware(excludePrefixes: ['///']);
        $originalRootResponse = new Response(200);
        self::assertSame(
            $originalRootResponse,
            $excludeAllMiddleware->process(new ServerRequest('GET', '/about'), $this->stubHandler($originalRootResponse)),
        );
    }

    public function testRejectsEmptyOrRelativeExcludePrefix(): void
    {
        foreach ([[''], ['api'], ['relative/path'], ['/api', 'mcp']] as $invalidExcludePrefixes) {
            try {
                new SecurityHeadersMiddleware(pathPrefix: '/', excludePrefixes: $invalidExcludePrefixes);
                self::fail('Expected InvalidArgumentException for invalid excludePrefixes.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Exclude prefix must start with "/".', $exception->getMessage());
            }
        }
    }

    public function testRejectsEmptyOrRelativePathPrefix(): void
    {
        foreach (['', 'admin', 'relative/path'] as $invalidPathPrefix) {
            try {
                new SecurityHeadersMiddleware(pathPrefix: $invalidPathPrefix);
                self::fail("Expected InvalidArgumentException for pathPrefix '{$invalidPathPrefix}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Path prefix must start with "/".', $exception->getMessage());
            }
        }
    }

    public function testRejectsEmptyOrRelativeAssetsPrefix(): void
    {
        foreach (['', 'assets', 'admin/assets'] as $invalidAssetsPrefix) {
            try {
                new SecurityHeadersMiddleware(pathPrefix: '/admin', assetsPrefix: $invalidAssetsPrefix);
                self::fail("Expected InvalidArgumentException for assetsPrefix '{$invalidAssetsPrefix}'.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Assets prefix must start with "/".', $exception->getMessage());
            }
        }
    }

    public function testRoutingModuleDoesNotAutoRegisterSecurityHeadersMiddleware(): void
    {
        $psr17 = new Psr17Factory();

        $provider = new class ($psr17) implements RouteProviderInterface {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function registerRoutes(RouteCollection $routes): void
            {
                $routes->add(new Route(
                    name: 'api.ping',
                    methods: ['GET'],
                    path: '/api/ping',
                    handler: fn(): ResponseInterface => $this->psr17->createResponse(200)
                        ->withHeader('Content-Type', 'application/json')
                        ->withBody($this->psr17->createStream('{"ok":true}')),
                ));
            }
        };

        $module = new class ($provider) implements ModuleInterface {
            public function __construct(private readonly RouteProviderInterface $provider) {}

            public function name(): string
            {
                return 'test.api';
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

        $response = $httpKernel->handle($psr17->createServerRequest('GET', '/api/ping'));

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Content-Security-Policy'));
        self::assertFalse($response->hasHeader('X-Frame-Options'));
        self::assertFalse($response->hasHeader('X-Content-Type-Options'));
        self::assertFalse($response->hasHeader('Referrer-Policy'));
        self::assertFalse($response->hasHeader('Cache-Control'));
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
}

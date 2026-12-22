<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Middleware;

use InvalidArgumentException;
use PhrameCms\Routing\Internal\PathNormalizer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Opt-in PSR-15 middleware that attaches configurable HTTP security and cache-control
 * headers to responses matching a configured path prefix.
 */
final readonly class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public const string DEFAULT_CONTENT_SECURITY_POLICY = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'";
    public const string DEFAULT_X_FRAME_OPTIONS = 'DENY';
    public const string DEFAULT_X_CONTENT_TYPE_OPTIONS = 'nosniff';
    public const string DEFAULT_REFERRER_POLICY = 'same-origin';
    public const string DEFAULT_HTML_CACHE_CONTROL = 'no-store';
    public const string DEFAULT_ASSET_CACHE_CONTROL = 'public, max-age=3600';

    private string $pathPrefix;
    private ?string $assetsPrefix;

    /** @var list<string> */
    private array $excludePrefixes;

    /**
     * @param list<string> $excludePrefixes
     */
    public function __construct(
        string $pathPrefix = '/',
        ?string $assetsPrefix = null,
        private string $contentSecurityPolicy = self::DEFAULT_CONTENT_SECURITY_POLICY,
        private string $xFrameOptions = self::DEFAULT_X_FRAME_OPTIONS,
        private string $xContentTypeOptions = self::DEFAULT_X_CONTENT_TYPE_OPTIONS,
        private string $referrerPolicy = self::DEFAULT_REFERRER_POLICY,
        private ?string $htmlCacheControl = self::DEFAULT_HTML_CACHE_CONTROL,
        private string $assetCacheControl = self::DEFAULT_ASSET_CACHE_CONTROL,
        array $excludePrefixes = [],
    ) {
        if (!str_starts_with($pathPrefix, '/')) {
            throw new InvalidArgumentException('Path prefix must start with "/".');
        }

        if ($assetsPrefix !== null && !str_starts_with($assetsPrefix, '/')) {
            throw new InvalidArgumentException('Assets prefix must start with "/".');
        }

        $normalizedExcludePrefixes = [];
        foreach ($excludePrefixes as $excludePrefix) {
            if (!str_starts_with($excludePrefix, '/')) {
                throw new InvalidArgumentException('Exclude prefix must start with "/".');
            }

            $normalizedExcludePrefixes[] = PathNormalizer::normalize($excludePrefix);
        }

        $this->pathPrefix = PathNormalizer::normalize($pathPrefix);
        $this->assetsPrefix = $assetsPrefix === null ? null : PathNormalizer::normalize($assetsPrefix);
        $this->excludePrefixes = $normalizedExcludePrefixes;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $normalizedPath = PathNormalizer::normalize($request->getUri()->getPath());

        if (!PathNormalizer::matchesPrefix($normalizedPath, $this->pathPrefix)) {
            return $response;
        }

        foreach ($this->excludePrefixes as $excludePrefix) {
            if (PathNormalizer::matchesPrefix($normalizedPath, $excludePrefix)) {
                return $response;
            }
        }

        $referrerPolicy = strtolower(trim($response->getHeaderLine('Referrer-Policy'))) === 'no-referrer'
            ? 'no-referrer'
            : $this->referrerPolicy;

        if (!$response->hasHeader('Content-Security-Policy')) {
            $response = $response->withHeader('Content-Security-Policy', $this->contentSecurityPolicy);
        }

        $response = $response
            ->withHeader('X-Frame-Options', $this->xFrameOptions)
            ->withHeader('X-Content-Type-Options', $this->xContentTypeOptions)
            ->withHeader('Referrer-Policy', $referrerPolicy);

        $statusCode = $response->getStatusCode();
        if (
            $this->assetsPrefix !== null
            && PathNormalizer::matchesPrefix($normalizedPath, $this->assetsPrefix)
            && $statusCode >= 200
            && $statusCode < 400
        ) {
            if (!$response->hasHeader('Cache-Control')) {
                return $response->withHeader('Cache-Control', $this->assetCacheControl);
            }

            return $response;
        }

        if ($this->htmlCacheControl !== null) {
            return $response->withHeader('Cache-Control', $this->htmlCacheControl);
        }

        return $response;
    }
}

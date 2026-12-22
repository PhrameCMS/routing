<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Middleware;

use InvalidArgumentException;
use PhrameCms\Routing\Contract\CsrfFailureResponderInterface;
use PhrameCms\Routing\Http\ProblemDetails;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Http\ProblemType;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\Internal\PathNormalizer;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use SensitiveParameter;

/**
 * Opt-in, stateless PSR-15 double-submit cookie CSRF middleware with Fetch Metadata
 * and Origin verification for unauthenticated and public browser forms.
 */
final readonly class CsrfMiddleware implements MiddlewareInterface
{
    public const string TOKEN_ATTRIBUTE = 'phrame.csrf_token';
    public const string DEFAULT_COOKIE_NAME = 'phrame_csrf';
    public const string DEFAULT_COOKIE_PATH = '/';
    public const string DEFAULT_SAME_SITE = 'Lax';
    public const string CSRF_FIELD = '_csrf';
    public const string CSRF_HEADER = 'X-CSRF-Token';
    public const string FORBIDDEN_TYPE = ProblemType::FORBIDDEN;
    public const string CACHE_CONTROL_NO_STORE = 'no-store';

    private const string TOKEN_PATTERN = '/\A[a-f0-9]{64}\z/';
    private const string COOKIE_NAME_PATTERN = '/\A[A-Za-z0-9!#$%&\'*+\-.^_`|~]+\z/';
    private const string COOKIE_PATH_PATTERN = '/\A\/[^\x00-\x1F\x7F;]*\z/';
    private const string ORIGIN_PATTERN = '/\A([A-Za-z][A-Za-z0-9+.\-]*):\/\/(\[[0-9A-Fa-f:.]+\]|[^\/:@?#\s,\x00-\x1F\x7F]+)(?::([0-9]{1,5}))?\z/';

    /** @var list<string> */
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** @var list<string> */
    private const array ALLOWED_SAME_SITE = ['Lax', 'Strict', 'None'];

    private ?string $pathPrefix;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private string $cookieName = self::DEFAULT_COOKIE_NAME,
        private string $cookiePath = self::DEFAULT_COOKIE_PATH,
        private ?bool $secureCookie = null,
        private string $sameSite = self::DEFAULT_SAME_SITE,
        private bool $httpOnly = true,
        private ?int $maxAgeSeconds = null,
        private bool $enforceOriginCheck = true,
        ?string $pathPrefix = null,
        private ?CsrfFailureResponderInterface $failureResponder = null,
    ) {
        self::assertValidCookieName($cookieName);
        self::assertValidCookiePath($cookiePath);
        self::assertValidSameSite($sameSite, $secureCookie);

        if ($maxAgeSeconds !== null && $maxAgeSeconds < 0) {
            throw new InvalidArgumentException('Cookie Max-Age must be null or a non-negative integer.');
        }

        if ($pathPrefix !== null) {
            if (!str_starts_with($pathPrefix, '/')) {
                throw new InvalidArgumentException('Path prefix must start with "/".');
            }

            $this->pathPrefix = PathNormalizer::normalize($pathPrefix);
        } else {
            $this->pathPrefix = null;
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (
            $this->pathPrefix !== null
            && !PathNormalizer::matchesPrefix(
                PathNormalizer::normalize($request->getUri()->getPath()),
                $this->pathPrefix,
            )
        ) {
            return $handler->handle($request);
        }

        $request = $request->withoutAttribute(self::TOKEN_ATTRIBUTE);
        $method = strtoupper($request->getMethod());
        $cookieToken = $this->extractValidCookieToken($request);

        if (in_array($method, self::SAFE_METHODS, true)) {
            if ($cookieToken !== null) {
                return $handler->handle($request->withAttribute(self::TOKEN_ATTRIBUTE, $cookieToken));
            }

            $token = bin2hex(random_bytes(32));
            $response = $handler->handle($request->withAttribute(self::TOKEN_ATTRIBUTE, $token));

            return $response->withAddedHeader(
                'Set-Cookie',
                $this->buildSetCookieHeader($token, $this->resolveSecureFlag($request)),
            );
        }

        if ($this->enforceOriginCheck && !self::passesOriginAndFetchMetadataCheck($request)) {
            return $this->forbiddenResponse($request);
        }

        if ($cookieToken === null) {
            return $this->forbiddenResponse($request);
        }

        $candidateToken = self::extractCandidateToken($request);
        if ($candidateToken === null || !hash_equals($cookieToken, $candidateToken)) {
            return $this->forbiddenResponse($request);
        }

        return $handler->handle($request->withAttribute(self::TOKEN_ATTRIBUTE, $cookieToken));
    }

    public static function clearCookieHeader(
        string $name = self::DEFAULT_COOKIE_NAME,
        string $path = self::DEFAULT_COOKIE_PATH,
        bool $secure = true,
        string $sameSite = self::DEFAULT_SAME_SITE,
        bool $httpOnly = true,
    ): string {
        self::assertValidCookieName($name);
        self::assertValidCookiePath($path);
        self::assertValidSameSite($sameSite, $secure);

        $parts = [
            sprintf('%s=', $name),
            'Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            'Max-Age=0',
            sprintf('Path=%s', $path),
        ];

        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }

        $parts[] = sprintf('SameSite=%s', $sameSite);

        if ($secure) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    private function extractValidCookieToken(ServerRequestInterface $request): ?string
    {
        $cookies = $request->getCookieParams();
        $rawToken = $cookies[$this->cookieName] ?? null;

        if (!is_string($rawToken) || preg_match(self::TOKEN_PATTERN, $rawToken) !== 1) {
            return null;
        }

        return $rawToken;
    }

    private static function extractCandidateToken(ServerRequestInterface $request): ?string
    {
        $formData = RequestHelper::extractFormData($request);
        if (array_key_exists(self::CSRF_FIELD, $formData)) {
            $bodyToken = $formData[self::CSRF_FIELD];

            return is_string($bodyToken) ? $bodyToken : null;
        }

        return trim($request->getHeaderLine(self::CSRF_HEADER));
    }

    private static function passesOriginAndFetchMetadataCheck(ServerRequestInterface $request): bool
    {
        $secFetchSite = strtolower(trim($request->getHeaderLine('Sec-Fetch-Site')));
        if ($secFetchSite !== '' && $secFetchSite !== 'same-origin') {
            return false;
        }

        $origin = trim($request->getHeaderLine('Origin'));
        if ($origin !== '') {
            if (strtolower($origin) === 'null') {
                return $secFetchSite === 'same-origin';
            }

            return self::matchesRequestOrigin($request, $origin);
        }

        return true;
    }

    private static function matchesRequestOrigin(ServerRequestInterface $request, string $origin): bool
    {
        $originComponents = self::parseOriginComponents($origin);
        if ($originComponents === null) {
            return false;
        }

        $uri = $request->getUri();
        $requestScheme = $uri->getScheme() !== '' ? strtolower($uri->getScheme()) : 'http';
        $uriHost = strtolower($uri->getHost());

        if ($uriHost !== '') {
            $requestHost = $uriHost;
            $requestPort = $uri->getPort();
        } else {
            $hostHeader = trim($request->getHeaderLine('Host'));
            if ($hostHeader === '') {
                return false;
            }

            $hostComponents = self::parseOriginComponents($requestScheme . '://' . $hostHeader);
            if ($hostComponents === null) {
                return false;
            }

            $requestHost = $hostComponents['host'];
            $requestPort = $hostComponents['port'];
        }

        return $originComponents['scheme'] === $requestScheme
            && $originComponents['host'] === $requestHost
            && self::normalizePort($originComponents['scheme'], $originComponents['port'])
                === self::normalizePort($requestScheme, $requestPort);
    }

    /**
     * @return array{scheme: string, host: string, port: ?int}|null
     */
    private static function parseOriginComponents(string $origin): ?array
    {
        if (preg_match(self::ORIGIN_PATTERN, $origin, $matches) !== 1) {
            return null;
        }

        $port = null;
        if (isset($matches[3])) {
            $parsedPort = (int) $matches[3];
            if ($parsedPort < 1 || $parsedPort > 65535) {
                return null;
            }

            $port = $parsedPort;
        }

        return [
            'scheme' => strtolower($matches[1]),
            'host' => strtolower($matches[2]),
            'port' => $port,
        ];
    }

    private static function normalizePort(string $scheme, ?int $port): ?int
    {
        if ($port !== null) {
            return $port;
        }

        return match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    private function resolveSecureFlag(ServerRequestInterface $request): bool
    {
        if ($this->sameSite === 'None') {
            return true;
        }

        if ($this->secureCookie !== null) {
            return $this->secureCookie;
        }

        return strtolower($request->getUri()->getScheme()) === 'https';
    }

    private function buildSetCookieHeader(#[SensitiveParameter] string $token, bool $secure): string
    {
        $parts = [
            sprintf('%s=%s', $this->cookieName, $token),
            sprintf('Path=%s', $this->cookiePath),
        ];

        if ($this->maxAgeSeconds !== null) {
            $parts[] = sprintf('Max-Age=%d', $this->maxAgeSeconds);
        }

        if ($this->httpOnly) {
            $parts[] = 'HttpOnly';
        }

        $parts[] = sprintf('SameSite=%s', $this->sameSite);

        if ($secure) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    private function forbiddenResponse(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->failureResponder !== null) {
            return $this->failureResponder->respond($request);
        }

        $path = $request->getUri()->getPath();
        $problem = new ProblemDetails(
            type: self::FORBIDDEN_TYPE,
            title: 'Forbidden',
            status: 403,
            detail: 'Invalid or missing CSRF token.',
            instance: $path !== '' ? $path : null,
        );

        return (new ProblemDetailsResponder($this->responseFactory, $this->streamFactory))
            ->createResponse($problem, ['Cache-Control' => self::CACHE_CONTROL_NO_STORE]);
    }

    private static function assertValidCookieName(string $name): void
    {
        if (preg_match(self::COOKIE_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Invalid CSRF cookie name.');
        }
    }

    private static function assertValidCookiePath(string $path): void
    {
        if (preg_match(self::COOKIE_PATH_PATTERN, $path) !== 1) {
            throw new InvalidArgumentException('Invalid CSRF cookie path.');
        }
    }

    private static function assertValidSameSite(string $sameSite, ?bool $secureCookie): void
    {
        if (!in_array($sameSite, self::ALLOWED_SAME_SITE, true)) {
            throw new InvalidArgumentException('Invalid CSRF cookie SameSite attribute.');
        }

        if ($sameSite === 'None' && $secureCookie === false) {
            throw new InvalidArgumentException('SameSite=None cookies require the Secure attribute.');
        }
    }
}

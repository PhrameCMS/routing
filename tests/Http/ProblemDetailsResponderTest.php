<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

final class ProblemDetailsResponderTest extends TestCase
{
    private Psr17Factory $psr17;

    protected function setUp(): void
    {
        $this->psr17 = new Psr17Factory();
    }

    public function testConstructorAndPublicSignaturesUseOnlyPsrInterfaces(): void
    {
        $reflection = new ReflectionClass(ProblemDetailsResponder::class);
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);

        $params = $constructor->getParameters();
        self::assertCount(3, $params);
        self::assertInstanceOf(ReflectionNamedType::class, $params[0]->getType());
        self::assertSame(ResponseFactoryInterface::class, $params[0]->getType()->getName());
        self::assertInstanceOf(ReflectionNamedType::class, $params[1]->getType());
        self::assertSame(StreamFactoryInterface::class, $params[1]->getType()->getName());

        $respond = $reflection->getMethod('respond');
        $respondParams = $respond->getParameters();
        self::assertInstanceOf(ReflectionNamedType::class, $respondParams[1]->getType());
        self::assertSame(ServerRequestInterface::class, $respondParams[1]->getType()->getName());
    }

    public function testMapsRouteNotFoundExceptionTo404ProblemJson(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $request = $this->psr17->createServerRequest('GET', '/api/v1/missing');

        $response = $responder->respond(RouteNotFoundException::forRequest('GET', '/api/v1/missing'), $request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('https://phramecms.org/problems/not-found', $payload['type']);
        self::assertSame('Not Found', $payload['title']);
        self::assertSame(404, $payload['status']);
        self::assertSame('No route found for "GET /api/v1/missing".', $payload['detail']);
        self::assertSame('/api/v1/missing', $payload['instance']);
    }

    public function testMapsMethodNotAllowedExceptionWithAllowHeader(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $request = $this->psr17->createServerRequest('DELETE', '/api/v1/articles');

        $response = $responder->respond(
            MethodNotAllowedException::forRequest('DELETE', '/api/v1/articles', ['GET', 'POST']),
            $request,
        );

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('GET, POST', $response->getHeaderLine('Allow'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('https://phramecms.org/problems/method-not-allowed', $payload['type']);
        self::assertSame('Method Not Allowed', $payload['title']);
        self::assertSame(405, $payload['status']);
        self::assertSame(['GET', 'POST'], $payload['allowed_methods']);
        self::assertArrayNotHasKey('allowedMethods', $payload);
        self::assertSame('/api/v1/articles', $payload['instance']);
    }

    public function testMapsValidationExceptionTo422WithStructuredErrors(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $request = $this->psr17->createServerRequest('POST', '/api/v1/articles');
        $validation = ValidationException::fromResult(ValidationResult::invalid([
            new ValidationError('title', 'Must not be empty.', 'minLength'),
            new ValidationError('title', 'Must be trimmed.', 'pattern'),
            new ValidationError('slug', 'Must match pattern.', 'pattern'),
        ]));

        $response = $responder->respond($validation, $request);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('https://phramecms.org/problems/validation-error', $payload['type']);
        self::assertSame('Unprocessable Content', $payload['title']);
        self::assertSame(422, $payload['status']);
        self::assertSame([
            ['path' => 'title', 'message' => 'Must not be empty.', 'keyword' => 'minLength'],
            ['path' => 'title', 'message' => 'Must be trimmed.', 'keyword' => 'pattern'],
            ['path' => 'slug', 'message' => 'Must match pattern.', 'keyword' => 'pattern'],
        ], $payload['errors']);
        self::assertSame([
            'title' => ['Must not be empty.', 'Must be trimmed.'],
            'slug' => ['Must match pattern.'],
        ], $payload['errors_by_path']);
        self::assertArrayNotHasKey('errorsByPath', $payload);
    }

    public function testMapsAuthorizationExceptionTo403(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $request = $this->psr17->createServerRequest('POST', '/api/v1/admin/users');
        $exception = AuthorizationException::denied('user:42', 'user.create', ['users.manage']);

        $response = $responder->respond($exception, $request);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('https://phramecms.org/problems/forbidden', $payload['type']);
        self::assertSame('Forbidden', $payload['title']);
        self::assertSame(403, $payload['status']);
        self::assertIsString($payload['detail']);
        self::assertStringContainsString('user:42', $payload['detail']);
        self::assertSame('/api/v1/admin/users', $payload['instance']);
    }

    public function testMapsGenericHttpExceptionPreservingHeadersAndEnforcingProblemContentType(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $exception = new HttpException(
            statusCode: 429,
            message: 'Rate limit exceeded.',
            headers: [
                'Retry-After' => '60',
                'Content-Type' => 'text/plain',
            ],
        );

        $response = $responder->respond($exception);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('60', $response->getHeaderLine('Retry-After'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('about:blank', $payload['type']);
        self::assertSame('Too Many Requests', $payload['title']);
        self::assertSame(429, $payload['status']);
        self::assertSame('Rate limit exceeded.', $payload['detail']);
        self::assertArrayNotHasKey('instance', $payload);
    }

    public function testNormalizesInvalidHttpExceptionStatusCodeTo500(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $response = $responder->respond(new HttpException(statusCode: 999, message: 'Odd status'));

        self::assertSame(500, $response->getStatusCode());
        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame(500, $payload['status']);
        self::assertSame('Internal Server Error', $payload['title']);
    }

    public function testMasksUnexpectedThrowableDetailsWhenDebugIsFalse(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $request = $this->psr17->createServerRequest('GET', '/boom');

        $response = $responder->respond(new RuntimeException('Database password=s3cr3t failed'), $request);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('https://phramecms.org/problems/internal-server-error', $payload['type']);
        self::assertSame('Internal Server Error', $payload['title']);
        self::assertSame(500, $payload['status']);
        self::assertSame('An internal server error occurred.', $payload['detail']);
        self::assertArrayNotHasKey('exception', $payload);
        self::assertArrayNotHasKey('file', $payload);
        self::assertArrayNotHasKey('line', $payload);
        self::assertArrayNotHasKey('trace', $payload);
        self::assertStringNotContainsString('s3cr3t', (string) $response->getBody());
    }

    public function testExposesDebugDetailsWhenDebugIsTrue(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17, debug: true);
        $request = $this->psr17->createServerRequest('GET', '/boom');

        $response = $responder->respond(new RuntimeException('Something broke'), $request);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('Something broke', $payload['detail']);
        self::assertSame(RuntimeException::class, $payload['exception']);
        self::assertSame(__FILE__, $payload['file']);
        self::assertIsInt($payload['line']);
        self::assertIsArray($payload['trace']);
        self::assertNotEmpty($payload['trace']);

        $emptyMessageResponse = $responder->respond(new RuntimeException(''), $request);
        $emptyPayload = self::decodeJson((string) $emptyMessageResponse->getBody());
        self::assertSame(RuntimeException::class, $emptyPayload['detail']);
    }

    public function testOmitsDetailOnHttpExceptionWithEmptyMessage(): void
    {
        $responder = new ProblemDetailsResponder($this->psr17, $this->psr17);
        $response = $responder->respond(new HttpException(statusCode: 400));

        self::assertSame(400, $response->getStatusCode());
        $payload = self::decodeJson((string) $response->getBody());
        self::assertSame('Bad Request', $payload['title']);
        self::assertArrayNotHasKey('detail', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}

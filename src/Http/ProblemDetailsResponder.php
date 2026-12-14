<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Http;

use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

final class ProblemDetailsResponder
{
    public const string CONTENT_TYPE = 'application/problem+json';

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly bool $debug = false,
    ) {}

    public function respond(Throwable $exception, ?ServerRequestInterface $request = null): ResponseInterface
    {
        $instance = self::resolveInstance($request);
        $headers = [];

        if ($exception instanceof RouteNotFoundException) {
            $headers = $exception->headers();
            $problem = new ProblemDetails(
                type: 'https://phramecms.dev/problems/not-found',
                title: 'Not Found',
                status: 404,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : 'Route not found.',
                instance: $instance,
            );
        } elseif ($exception instanceof MethodNotAllowedException) {
            $headers = $exception->headers();
            $problem = new ProblemDetails(
                type: 'https://phramecms.dev/problems/method-not-allowed',
                title: 'Method Not Allowed',
                status: 405,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : 'Method not allowed.',
                instance: $instance,
                extensions: ['allowed_methods' => $exception->allowedMethods()],
            );
        } elseif ($exception instanceof HttpException) {
            $status = $exception->statusCode();
            $normalizedStatus = ($status >= 100 && $status <= 599) ? $status : 500;
            $headers = $exception->headers();
            $problem = new ProblemDetails(
                type: 'about:blank',
                title: self::reasonPhrase($normalizedStatus),
                status: $normalizedStatus,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : null,
                instance: $instance,
            );
        } elseif ($exception instanceof ValidationException) {
            $validationResult = $exception->validationResult();
            $problem = new ProblemDetails(
                type: 'https://phramecms.dev/problems/validation-error',
                title: 'Unprocessable Content',
                status: 422,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : 'Validation failed.',
                instance: $instance,
                extensions: [
                    'errors' => $validationResult->toArray()['errors'],
                    'errors_by_path' => $validationResult->errorsByPath(),
                ],
            );
        } elseif ($exception instanceof AuthorizationException) {
            $problem = new ProblemDetails(
                type: 'https://phramecms.dev/problems/forbidden',
                title: 'Forbidden',
                status: 403,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : 'Forbidden.',
                instance: $instance,
            );
        } else {
            $extensions = [];
            $detail = 'An internal server error occurred.';

            if ($this->debug) {
                $detail = $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class;
                $extensions = [
                    'exception' => $exception::class,
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'trace' => explode("\n", $exception->getTraceAsString()),
                ];
            }

            $problem = new ProblemDetails(
                type: 'https://phramecms.dev/problems/internal-server-error',
                title: 'Internal Server Error',
                status: 500,
                detail: $detail,
                instance: $instance,
                extensions: $extensions,
            );
        }

        return $this->createResponse($problem, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    public function createResponse(ProblemDetails $problem, array $headers = []): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($problem->status);

        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'content-type') {
                continue;
            }

            $response = $response->withHeader($name, $value);
        }

        $payload = json_encode(
            $problem->toArray(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return $response
            ->withHeader('Content-Type', self::CONTENT_TYPE)
            ->withBody($this->streamFactory->createStream($payload));
    }

    private static function resolveInstance(?ServerRequestInterface $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $path = $request->getUri()->getPath();

        return $path !== '' ? $path : null;
    }

    private static function reasonPhrase(int $status): string
    {
        return match ($status) {
            400 => 'Bad Request',
            401 => 'Unauthorized',
            402 => 'Payment Required',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            406 => 'Not Acceptable',
            409 => 'Conflict',
            410 => 'Gone',
            412 => 'Precondition Failed',
            415 => 'Unsupported Media Type',
            422 => 'Unprocessable Content',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            default => 'HTTP Error',
        };
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Exception;

use Throwable;

class RouteNotFoundException extends HttpException
{
    public function __construct(
        string $message = 'Route not found.',
        ?Throwable $previous = null,
        private readonly ?string $method = null,
        private readonly ?string $path = null,
    ) {
        parent::__construct(404, $message, [], 0, $previous);
    }

    public static function forRequest(string $method, string $path, ?Throwable $previous = null): self
    {
        $upperMethod = strtoupper(trim($method));

        return new self(
            sprintf('No route found for "%s %s".', $upperMethod, $path),
            $previous,
            $upperMethod,
            $path,
        );
    }

    public function method(): ?string
    {
        return $this->method;
    }

    public function path(): ?string
    {
        return $this->path;
    }
}

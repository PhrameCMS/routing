<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Exception;

use InvalidArgumentException;
use Throwable;

class MethodNotAllowedException extends HttpException
{
    /** @var list<string> */
    public readonly array $allowedMethods;

    /**
     * @param list<string> $allowedMethods
     */
    public function __construct(
        array $allowedMethods,
        string $message = '',
        ?Throwable $previous = null,
        private readonly ?string $method = null,
        private readonly ?string $path = null,
    ) {
        $normalized = [];
        foreach ($allowedMethods as $allowed) {
            $upper = strtoupper(trim($allowed));
            if ($upper !== '' && !in_array($upper, $normalized, true)) {
                $normalized[] = $upper;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('MethodNotAllowedException requires at least one allowed HTTP method.');
        }

        $this->allowedMethods = $normalized;

        if ($message === '') {
            if ($method !== null && $path !== null) {
                $message = sprintf(
                    'Method "%s" is not allowed for "%s". Allowed methods: %s.',
                    strtoupper(trim($method)),
                    $path,
                    implode(', ', $normalized),
                );
            } else {
                $message = sprintf(
                    'Method not allowed. Allowed methods: %s.',
                    implode(', ', $normalized),
                );
            }
        }

        parent::__construct(
            405,
            $message,
            ['Allow' => implode(', ', $normalized)],
            0,
            $previous,
        );
    }

    /**
     * @param list<string> $allowedMethods
     */
    public static function forRequest(
        string $method,
        string $path,
        array $allowedMethods,
        ?Throwable $previous = null,
    ): self {
        return new self(
            $allowedMethods,
            '',
            $previous,
            strtoupper(trim($method)),
            $path,
        );
    }

    /**
     * @return list<string>
     */
    public function allowedMethods(): array
    {
        return $this->allowedMethods;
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

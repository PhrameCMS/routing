<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use Closure;
use InvalidArgumentException;

final readonly class Route
{
    /** @var list<string> */
    public array $methods;

    public Closure|string $handler;

    /**
     * @param list<string> $methods
     * @param callable|string $handler
     * @param list<string> $middlewares
     * @param array<string, string> $requirements
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $name,
        array $methods,
        public string $path,
        callable|string $handler,
        public array $middlewares = [],
        public array $requirements = [],
        public array $meta = [],
    ) {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Route name must not be empty.');
        }

        if ($path === '') {
            throw new InvalidArgumentException('Route path must not be empty.');
        }

        if ($methods === []) {
            throw new InvalidArgumentException('Route must specify at least one HTTP method.');
        }

        $normalizedMethods = [];
        foreach ($methods as $method) {
            $upper = strtoupper(trim($method));
            if ($upper === '') {
                throw new InvalidArgumentException('Route HTTP method must not be empty.');
            }
            $normalizedMethods[] = $upper;
        }
        $this->methods = $normalizedMethods;

        if (is_string($handler)) {
            if (trim($handler) === '') {
                throw new InvalidArgumentException('Route handler service ID must not be empty.');
            }
            $this->handler = $handler;
        } else {
            $this->handler = Closure::fromCallable($handler);
        }
    }
}

<?php

declare(strict_types=1);

namespace PhrameCms\Routing;

use InvalidArgumentException;

final class RouteCollection
{
    /** @var array<string, Route> */
    private array $routes = [];

    /**
     * @param iterable<Route> $routes
     */
    public function __construct(iterable $routes = [])
    {
        foreach ($routes as $route) {
            $this->add($route);
        }
    }

    public function add(Route $route): void
    {
        if (isset($this->routes[$route->name])) {
            throw new InvalidArgumentException(sprintf('Duplicate route name "%s".', $route->name));
        }

        $this->routes[$route->name] = $route;
    }

    /**
     * @return list<Route>
     */
    public function all(): array
    {
        return array_values($this->routes);
    }

    public function get(string $name): Route
    {
        if (!isset($this->routes[$name])) {
            throw new InvalidArgumentException(sprintf('Route "%s" does not exist.', $name));
        }

        return $this->routes[$name];
    }

    public function has(string $name): bool
    {
        return isset($this->routes[$name]);
    }
}

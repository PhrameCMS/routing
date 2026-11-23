<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Contract;

use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\RouteMatch;

interface RouterInterface
{
    /**
     * @throws RouteNotFoundException
     * @throws MethodNotAllowedException
     */
    public function match(string $method, string $path): RouteMatch;
}

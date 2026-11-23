<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Contract;

use PhrameCms\Routing\RouteCollection;

interface RouteProviderInterface
{
    public const string SERVICE_TAG = 'phrame.route_provider';

    public function registerRoutes(RouteCollection $routes): void;
}

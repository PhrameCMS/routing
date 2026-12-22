<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Contract;

use PhrameCms\Routing\Exception\RouteNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Opt-in handler invoked by HttpKernel when no route matches a request.
 *
 * Return a ResponseInterface to handle the 404 response (which is then
 * processed through global middlewares with a synthetic public route), or
 * null to fall through to the next handler and ultimately
 * ProblemDetailsResponder.
 */
interface NotFoundHandlerInterface
{
    public const string SERVICE_TAG = 'phrame.not_found_handler';

    public function handleNotFound(
        ServerRequestInterface $request,
        RouteNotFoundException $exception,
    ): ?ResponseInterface;
}

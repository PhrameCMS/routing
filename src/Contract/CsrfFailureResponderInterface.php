<?php

declare(strict_types=1);

namespace PhrameCms\Routing\Contract;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Produces the HTTP response returned when a request fails CSRF verification.
 */
interface CsrfFailureResponderInterface
{
    public function respond(ServerRequestInterface $request): ResponseInterface;
}

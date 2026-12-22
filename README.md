<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Routing (`phramecms/routing`)

PSR-7 / PSR-15 HTTP kernel, routing, middleware pipeline, and opt-in HTTP security helpers for **PhrameCMS**.

## Installation

```bash
composer require phramecms/routing
```

## Responsibilities

- **Route Registry & Matcher**: Declarative route registration via tagged `RouteProviderInterface` services (`Route`, `RouteCollection`, `Router`), supporting HTTP methods, typed path parameters (`/api/v1/content/{entity_type}/{bundle}/{id}`), route names, and rich metadata (required permissions, OpenAPI tags, rate-limit class), plus `SessionRoute` for safe-by-construction session-authenticated route definitions.
- **PSR-15 Middleware Pipeline**: Global and per-route middleware stacks (`MiddlewarePipeline`) for authentication, CORS, content negotiation, request correlation IDs, and caching.
- **Opt-In Security Middlewares & HTTP Helpers**:
  - `CsrfMiddleware`: Stateless double-submit cookie CSRF protection with Fetch Metadata (`Sec-Fetch-Site`) and `Origin` verification, optional path-prefix scoping, and RFC 9457 `403` responses.
  - `SecurityHeadersMiddleware`: Prefix-scoped HTTP security headers (`Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`) and HTML/asset `Cache-Control` policies.
  - `SafeUrlValidator`: Same-origin relative path and HTTP(S) URL validation blocking unsafe schemes, protocol-relative open redirects, and ASCII control characters.
  - `RequestHelper`: Shared form-body parsing, route-parameter extraction, truthy flag normalization, and `ValidationException` message formatting helpers.
- **Structured Error Handling**: Consistent **RFC 9457 Problem Details** (`application/problem+json`) responses (`ProblemDetails`, `ProblemType`, `ProblemDetailsResponder`) for validation errors, auth failures, 404/405 responses, and unhandled exceptions — giving API consumers and AI agents predictable, machine-readable diagnostics.
- **HTTP Kernel Entrypoint**: Clean request-to-response dispatch (`HttpKernel`, wired via `RoutingModule`) decoupled from web SAPI globals so routes can be tested in-process without a web server.

## Explicitly Out of Scope

- Headless CMS endpoint generation or OpenAPI serialization (see [`phramecms/api`](https://github.com/PhrameCMS/api))
- Authentication or RBAC policy evaluation (provided as middleware by [`phramecms/user`](https://github.com/PhrameCMS/user))
- HTML templating or frontend rendering

## Dependencies

- PHP `^8.5`
- `phramecms/core` (`^0.2`)
- `psr/http-factory` (`^1.0`), `psr/http-message` (`^2.0`), `psr/http-server-handler` (`^1.0`), `psr/http-server-middleware` (`^1.0`)
- `nyholm/psr7` (`^1.8`) — default PSR-7/PSR-17 implementation wired strictly via PSR-17 factory interfaces inside `RoutingModule`

## Local Verification

```bash
composer check
```

Runs PHP syntax linting, PHPStan (`max`), PHP-CS-Fixer (`--dry-run`), and the PHPUnit test suite.

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.

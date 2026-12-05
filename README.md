<p>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg">
    <img src="https://raw.githubusercontent.com/PhrameCMS/.github/main/brand/logo-mark.svg" alt="PhrameCMS" width="40" height="40">
  </picture>
</p>

# PhrameCMS Routing (`phramecms/routing`)

PSR-7 / PSR-15 HTTP kernel, routing, and middleware pipeline module for **PhrameCMS**.

## Responsibilities

- **Route Registry & Matcher**: Declarative route registration via tagged `RouteProviderInterface` services, supporting HTTP methods, typed path parameters (`/api/v1/content/{entity_type}/{bundle}/{id}`), route names, and rich metadata (required permissions, OpenAPI tags, rate-limit class).
- **PSR-15 Middleware Pipeline**: Global and per-route middleware stacks for authentication, CORS, content negotiation, request correlation IDs, and caching.
- **Structured Error Handling**: Consistent **RFC 9457 Problem Details** (`application/problem+json`) responses for validation errors, auth failures, 404/405 responses, and unhandled exceptions — giving API consumers and AI agents predictable, machine-readable diagnostics.
- **HTTP Kernel Entrypoint**: Clean request-to-response dispatch decoupled from web SAPI globals so routes can be tested in-process without a web server.

## Explicitly Out of Scope

- Headless CMS endpoint generation or OpenAPI serialization (see [`phramecms/api`](https://github.com/PhrameCMS/api))
- Authentication or RBAC policy evaluation (provided as middleware by [`phramecms/user`](https://github.com/PhrameCMS/user))
- HTML templating or frontend rendering

## Dependencies

- PHP `^8.5`
- `phramecms/core`
- `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`

## Ecosystem

Part of the [PhrameCMS](https://github.com/PhrameCMS) multi-repo suite. See [`PhrameCMS/cms`](https://github.com/PhrameCMS/cms) for the starter distribution and architecture docs.

# AGENTS.md — `phramecms/routing`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://github.com/PhrameCMS/cms/blob/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/routing` provides PSR-7 / PSR-15 HTTP routing, middleware dispatch, structured error handling, and opt-in HTTP security helpers for PhrameCMS:
- `Route`, `RouteCollection`, and `SessionRoute` with typed path parameters, HTTP methods, names, metadata, and safe-by-construction session route registration
- Tagged `RouteProviderInterface` discovery
- PSR-15 middleware pipeline (global + per-route) plus opt-in `CsrfMiddleware` and `SecurityHeadersMiddleware`
- Shared HTTP helpers (`SafeUrlValidator`, `RequestHelper`) and consistent RFC 9457 Problem Details (`application/problem+json`) error responder
- SAPI-independent `HttpKernel` for deterministic in-process testing

## Zero Vendor Leak Boundary (PSR-7 / PSR-15 / PSR-17)
- `nyholm/psr7` (`^1.8`) is included as the default lightweight PSR-7 / PSR-17 implementation and is wired strictly via PSR-17 factory interfaces inside `RoutingModule`.
- Public contracts and constructors MUST type-hint ONLY PSR-7 (`Psr\Http\Message\*`), PSR-15 (`Psr\Http\Server\*`), and PSR-17 (`Psr\Http\Message\*FactoryInterface`) interfaces (`Nyholm\Psr7\*` MUST NOT appear in public contracts or constructor signatures).

## Strict Boundaries (Non-Goals)
- No CMS entity/API endpoints or OpenAPI generation (`phramecms/api`)
- No authentication/token verification logic (`phramecms/user` provides auth middleware)
- No HTML templating or frontend view rendering

## Dependencies
- `phramecms/core` (`^0.2` via Packagist)
- PSR-7, PSR-15 & PSR-17 interfaces (`psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/http-factory`)
- `nyholm/psr7` (`^1.8`) — default PSR-7/PSR-17 implementation wired strictly in `RoutingModule` (never leaked into public contracts)

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Routing\` -> `src/`, tests: `PhrameCms\Routing\Tests\` -> `tests/`.
- All HTTP dispatch tests MUST run in-process without requiring a live web server.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open GitHub issue blockers.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.

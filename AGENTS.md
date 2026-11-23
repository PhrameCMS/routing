# AGENTS.md — `phramecms/routing`

> Shared ecosystem rules: [`PhrameCMS/cms/docs/agentic-workflow.md`](https://git.itsup.dk/PhrameCMS/cms/src/branch/main/docs/agentic-workflow.md)

## Module Purpose
`phramecms/routing` provides PSR-7 / PSR-15 HTTP routing, middleware dispatch, and structured error handling for PhrameCMS:
- `Route` & `RouteCollection` with typed path parameters, HTTP methods, names, and metadata
- Tagged `RouteProviderInterface` discovery
- PSR-15 middleware pipeline (global + per-route)
- Consistent RFC 9457 Problem Details (`application/problem+json`) error responder
- SAPI-independent `HttpKernel` for deterministic in-process testing

## Zero Vendor Leak Boundary (PSR-7 / PSR-15 / PSR-17)
- `nyholm/psr7` (`^1.8`) is included as the default lightweight PSR-7 / PSR-17 implementation and is wired strictly via PSR-17 factory interfaces inside `RoutingModule`.
- Public contracts and constructors MUST type-hint ONLY PSR-7 (`Psr\Http\Message\*`), PSR-15 (`Psr\Http\Server\*`), and PSR-17 (`Psr\Http\Message\*FactoryInterface`) interfaces (`Nyholm\Psr7\*` MUST NOT appear in public contracts or constructor signatures).

## Strict Boundaries (Non-Goals)
- No CMS entity/API endpoints or OpenAPI generation (`phramecms/api`)
- No authentication/token verification logic (`phramecms/user` provides auth middleware)
- No HTML templating or frontend view rendering

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/core` via `https://git.itsup.dk/PhrameCMS/core.git`
- PSR-7, PSR-15 & PSR-17 interfaces (`psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/http-factory`)
- `nyholm/psr7` (`^1.8`) — default PSR-7/PSR-17 implementation wired strictly in `RoutingModule` (never leaked into public contracts)

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `PhrameCms\Routing\` -> `src/`, tests: `PhrameCms\Routing\Tests\` -> `tests/`.
- All HTTP dispatch tests MUST run in-process without requiring a live web server.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>`, implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.

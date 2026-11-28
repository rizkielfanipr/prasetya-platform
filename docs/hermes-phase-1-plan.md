# Hermes integration — Phase 1 implementation plan

- Status: Implemented
- Date: 2026-11-28

> **As built** (differs from the plan below): routes live at `/api/internal/content/tools/*` (Laravel's `/api` prefix, so failures use the API envelope with new codes `UNAUTHENTICATED`, `FORBIDDEN`). Everything sits in `App\Domain\Content\Hermes\{Models,Actions,Tools}`; hashing and lookup are on the model, so there is no separate minter. No `created_by_user_id` (tokens are minted from the CLI) and no factory. The config block holds only `enabled` and `token_abilities`; run limits arrive with agent runs. Issuing and revoking are audited (`hermes_token.issued`, `hermes_token.revoked`) without the token.
- Depends on: [ADR-0019](decisions/0019-hermes-internal-tool-api.md) (accepted before code lands)
- Related: [ADR-0011](decisions/0011-content-studio-authority-boundary.md), [ADR-0012](decisions/0012-simplified-content-studio-workflow.md), [`runbooks/content-studio-hermes.md`](runbooks/content-studio-hermes.md)

> Phase 1 builds only the **foundation and two read tools**. It writes no content, accepts no research, and changes no status. Hermes cannot publish, approve, or delete anything at any phase; phase 1 cannot even write. The manual Content Studio workflow is unaffected whether the flag is on or off.

## Goal of phase 1

Prove, end to end on a local machine, that a token can authenticate to a Laravel-owned internal endpoint and read exactly one brand's context, with the whole surface inert when disabled. Later phases add the write tools on this foundation.

In scope:

- Token storage and an auth middleware.
- The config flag and the internal route group.
- One artisan command to mint a token.
- Two read tools: `get_brand_profile`, `get_content_rules`.
- The architecture guard that the internal surface cannot reach forbidden actions.

Out of scope (later phases): `content_agent_runs`, idempotency, `expected_version`, every write/`submit_*` tool, the weekly-plan table, the Docker Compose for Hermes, and any research ingestion.

## What we add

### 1. Database: `hermes_service_tokens`

New migration `create_hermes_service_tokens_table`:

| Column | Notes |
|---|---|
| `id` | bigint |
| `public_id` | ULID, unique (identifier shown in CLI) |
| `name` | string, e.g. `hermes-local-macos` |
| `token_hash` | char(64), SHA-256 of the plaintext; unique |
| `abilities` | json array, subset of `content:read`, `content:research`, `content:plan`, `content:draft` |
| `last_used_at` | nullable timestamp |
| `revoked_at` | nullable timestamp |
| `created_by_user_id` | nullable FK `users` (who minted it) |
| `timestamps` | |

Plaintext is never stored. Token format is `<public_id>.<random-40>`; lookup fetches one row by `public_id`, then compares `hash('sha256', $plaintext)` with `token_hash` in constant time (`hash_equals`).

### 2. Domain: `App\Domain\Content\Hermes`

- `Models\HermesServiceToken` — Eloquent model; `abilities` cast to array; `hasAbility(string): bool`; scope `active()` (revoked_at null).
- `Actions\IssueHermesToken` — creates the row, returns the plaintext once plus the model; refuses an ability outside the allowed set.
- `Actions\RevokeHermesToken` — sets `revoked_at`.
- `Support\HermesTokenMinter` — builds plaintext + hash and the constant-time verify helper shared with the middleware.

The existing `App\Domain\Content` arch rule (no HTTP, no orders/payments) keeps this namespace clean automatically.

### 3. HTTP: middleware + controllers

- `App\Http\Middleware\AuthenticateHermes`
  - Returns `404` when `config('content.hermes.enabled')` is false, so the surface is inert by default.
  - Parses `Authorization: Bearer`, resolves the token by `public_id`, verifies the hash, rejects `revoked_at`, updates `last_used_at`.
  - On failure: `401` in the existing API error envelope; never a redirect.
- `App\Http\Controllers\Internal\Content\BrandProfileController::__invoke` → `get_brand_profile`.
- `App\Http\Controllers\Internal\Content\ContentRulesController::__invoke` → `get_content_rules`.
  - Thin: validate input, call a domain read service, wrap the response. No transaction, no write.
- Ability gate: both tools need `content:read`; a token missing it gets `403`.

### 4. Domain read services

- `App\Domain\Content\Services\Hermes\ReadBrandProfile`
- `App\Domain\Content\Services\Hermes\ReadContentRules`

Each takes a brand **code**, returns a plain array (the JSON contract), and refuses an unknown or inactive code with `404`. They reuse existing models/queries (`ContentBrand`, brand profile, rules) and return only what the operator could already see — never a provider key or raw provider response.

### 5. Routes

In `routes/api.php`, a new group:

```php
Route::middleware(AuthenticateHermes::class)->prefix('internal/content')->group(function (): void {
    Route::post('tools/get_brand_profile', BrandProfileController::class)->name('internal.content.get_brand_profile');
    Route::post('tools/get_content_rules', ContentRulesController::class)->name('internal.content.get_content_rules');
});
```

`POST` for every tool keeps one shape (arguments in the body; `Idempotency-Key` arrives in a later phase). The group is not behind `EnforceApiOrigin` (that guards browser origins) nor the public `throttle:api`; it carries its own `throttle:hermes` limiter registered in `AppServiceProvider`.

### 6. Config and flag

Add to `config/content.php`:

```php
'hermes' => [
    'enabled' => (bool) env('CONTENT_HERMES_ENABLED', false),
    'token_abilities' => ['content:read', 'content:research', 'content:plan', 'content:draft'],
    'max_calls_per_run' => (int) env('CONTENT_HERMES_MAX_CALLS', 0),
    'max_budget_usd_per_run' => (float) env('CONTENT_HERMES_MAX_BUDGET', 0),
    'allowed_tools' => ['get_brand_profile', 'get_content_rules'],
],
```

`.env.example` gains `CONTENT_HERMES_ENABLED=false` with a one-line comment. It is turned on per environment, never committed as `true`.

### 7. Artisan command

`app/Console/Commands/HermesTokenCommand.php`, signature `hermes:token {name} {--abilities=content:read} {--revoke=}`:

- Without `--revoke`: mints a token, prints the plaintext **once** with a warning to store it now; never logs it.
- `--revoke=<public_id>`: revokes.

The plaintext is never written to logs, audit, or the database.

### 8. Architecture guard

Extend `tests/Architecture/BoundariesTest.php`: assert `App\Http\Controllers\Internal\Content` does not use `MarkContentReady`, `MarkContentPublished`, `ArchiveContent`, `ReturnContentToDraft`, or any credential or brand-write action. The existing "content studio never touches HTTP" rule stays intact — controllers live in the HTTP layer, not the domain.

### 9. Tests

Feature (`tests/Feature/Internal/Hermes/`):

- Flag off → both tool routes return `404`.
- No/blank/invalid/revoked token → `401`.
- Token without `content:read` → `403`.
- Valid token + known brand code → `200` with only that brand's profile / rules.
- Unknown or inactive brand code → `404`.
- Response never contains a key-like field (assert the JSON shape).

Unit:

- `IssueHermesToken` refuses an ability outside the allowed set.
- Hash verification rejects a tampered plaintext.
- `--revoke` makes the next call `401`.

Architecture: the forbidden-action guard above.

## Sequence of work

1. Migration + `HermesServiceToken` model + factory.
2. `IssueHermesToken` / `RevokeHermesToken` + unit tests.
3. `hermes:token` command + test (prints once, revoke works).
4. Config block + `.env.example`.
5. `AuthenticateHermes` middleware + `throttle:hermes` + feature tests for `404/401/403`.
6. `ReadBrandProfile` / `ReadContentRules` services + their controllers.
7. Route group + wiring.
8. Full feature tests + architecture guard.
9. Docs: flip ADR-0019 to Accepted, note the new route group in `docs/` (API overview), and mark runbook step 1 as ready for the local pilot.

## Risk and boundary checks

- **Default-off**: `CONTENT_HERMES_ENABLED=false` keeps every `/internal/*` route at `404`; production changes nothing until the owner opts in.
- **No write authority**: phase 1 exposes no POST that mutates content, and the arch guard fails the build if a forbidden action appears under `Internal\Content`.
- **Secret hygiene**: plaintext token exists only in the command output once; only its SHA-256 is stored; logs and audit never see it.
- **Brand isolation**: read services are keyed by brand code and return one brand only; there is no "list all brands" tool.
- **No network in the domain**: the read services do no outbound HTTP (nothing to fetch), so they satisfy the existing boundaries.

## Definition of done

- All tests green (`pint`, `phpstan`, `lint`, `typecheck`, `pest`, `build`), including the new feature, unit, and architecture tests.
- With the flag off, `POST /internal/content/tools/get_brand_profile` returns `404`.
- A minted token reads one brand's profile and rules locally via `host.docker.internal:8000`; a revoked token returns `401`.
- ADR-0019 status moved to Accepted and docs updated in the same change.

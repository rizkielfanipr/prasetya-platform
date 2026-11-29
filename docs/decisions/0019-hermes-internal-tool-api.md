# ADR-0019: Hermes reaches Content Studio through an internal, least-privilege tool API

- Status: Accepted (phase 1 implemented, see [`../hermes-phase-1-plan.md`](../hermes-phase-1-plan.md))
- Date: 2026-11-28
- Decision owners: Prasetya Group
- Related: [ADR-0011](0011-content-studio-authority-boundary.md), [ADR-0012](0012-simplified-content-studio-workflow.md), [ADR-0017](0017-simplified-content-studio-surfaces.md), [ADR-0006](0006-money-identifiers-idempotency.md), [`../content-studio-ai-planning-plan.md`](../content-studio-ai-planning-plan.md), [`../runbooks/content-studio-hermes.md`](../runbooks/content-studio-hermes.md)

> This ADR is a **design proposal**. Nothing is installed or built yet. It fixes the contract that phase 5 will implement, so the runtime work in the runbook has a stable target. It changes no existing behaviour; Content Studio keeps working with no AI at all.

## Context

[ADR-0011](0011-content-studio-authority-boundary.md) makes Hermes a separate, least-privilege service that reaches Laravel only through authenticated internal tools. [ADR-0012](0012-simplified-content-studio-workflow.md) collapsed the lifecycle to **Draft → Ready → Published → Archived**, owned by one operator, with no formal approval gate. The planning document lists tool names, but several details are still open: the transport and auth, exact request/response schemas, how runs are tracked, how idempotency and versioning work, and how a local macOS Docker Desktop runtime talks to a Laravel dev server that has no public endpoint.

The constraints that shape this decision:

- Laravel stays the single source of truth; Hermes never touches MySQL, Laravel's `.env`, SSH/deploy keys, the Docker socket, or backups.
- AI output is untrusted and lands only as **Draft** content, validated like user input; it never flips an item to Ready, Published, or Archived.
- There is no queue worker on the cPanel host; the local dev machine has Docker Desktop.
- Every write must be safe to retry (idempotency key, agent run id, expected version).

## Decision

### 1. Transport: private JSON-over-HTTP API, not MCP or DB access

Hermes calls a set of `POST /api/internal/content/...` endpoints that each return one JSON object in the API envelope. The route group lives in `routes/api.php` (hence Laravel's `/api` prefix), is namespaced `App\Http\Controllers\Internal\Content`, and is **never** reachable from the public internet: in production the web server rejects `/api/internal/*` from outside, and only the Hermes host may reach it. Locally, Hermes reaches the Laravel dev server through the Docker host gateway (`host.docker.internal`).

JSON over HTTP is trivial to fake in tests, needs no extra SDK, and lets Laravel apply middleware uniformly. MCP or a Hermes-side database driver are rejected because they widen the trusted surface and bypass Laravel's domain actions.

**Amended 2026-11-28 (phase 4, see [`../hermes-phase-4-plan.md`](../hermes-phase-4-plan.md)):** Hermes Agent takes custom tools only over MCP. Laravel's contract stays JSON over HTTP, and the rejection of an MCP server *inside Laravel* stands. On the Hermes side, a thin **MCP stdio adapter** (`deploy/hermes/bridge/`, standard library only, mounted read-only into the container) mirrors the Laravel tools one to one and forwards each call with the bearer token. It holds no rule and adds no authority; everything stays enforced server-side. It derives `Idempotency-Key` from the agent run, the tool, and a hash of the arguments, so a model retrying the same call replays instead of writing twice. Hermes skills calling `curl` are rejected: they need Hermes' terminal tool.

### 2. Auth: one service token per Hermes environment, hashed at rest

- A `hermes_service_tokens` table stores `name`, `token_hash` (SHA-256), `abilities` (JSON), `last_used_at`, `revoked_at`. The plaintext token is shown once at creation and never stored.
- Requests carry `Authorization: Bearer <token>`. A middleware (`AuthenticateHermes`) resolves it, rejects `revoked_at` tokens, and sets the token's abilities on the request.
- Abilities are coarse: `content:read`, `content:research`, `content:plan`, `content:draft`. A token missing the ability a tool needs is refused with `403`.
- Tokens are **independent** of Laravel users and of any AI-provider key. Revoking one stops Hermes instantly while Content Studio keeps working.

### 3. Every call belongs to an agent run

- A `content_agent_runs` table records one Hermes session: `public_id` (ULID, the `agent_run_id` Hermes uses), brand, `objective`, `status`, `started_at`, `finished_at`, `tool_call_count`, `max_tool_calls`, `expires_at`, `spent_usd`, `trace_summary` (JSON, redacted, at most 4 KB), `outcome`. Runs are kept indefinitely for now; pruning is decided together with research-snapshot retention.
- A run starts with `POST /api/internal/content/agent-runs` and ends with `complete_agent_run`. Tool calls that need a run pass its id and are refused unless the run is `RUNNING`, belongs to the same token and brand, is not past `expires_at`, and is under its call limit.
- **No cost limit (amended 2026-11-28).** The owner decided on 2026-11-08 that the application sets no cost limit; spend is capped at the provider. Hermes' model calls happen inside Hermes, where Laravel cannot measure them. So the limits are technical only (tool calls and duration), and `spent_usd` is what Hermes reports on completion, stored for visibility and never enforced.
- The run is an audit and limit envelope, not a permission grant: being inside a run never adds authority beyond the calling token's abilities.

### 4. Read tools (`content:read`, idempotent)

`get_brand_profile`, `get_content_rules`, `get_active_campaigns`, `get_approved_product_facts`, `get_recent_content`, `get_content_performance`, `find_similar_topics`, `get_weekly_planning_constraints`, `get_item_draft`, and `get_hermes_activity` (added by [ADR-0021](0021-hermes-on-telegram.md) §5, for reports).

`get_upcoming_business_events` is **deferred (amended 2026-11-28)**: no table holds business events, and `get_active_campaigns` already returns upcoming campaigns, the only dated pushes the platform knows. A calendar of events would need its own ADR. `find_similar_topics` is deterministic (normalized topic or title match), the same kind of check as the rule check's topic spacing; embeddings may attach later without changing the contract.

Reads take a brand code plus narrow filters, return only what the operator could already see, and never include secrets, other brands' private data, or raw provider responses.

### 4a. Research: Hermes brings its own search tool

The planning document's original stance was that Hermes uses the platform's own research tool, not its own search key or skill. [ADR-0017](0017-simplified-content-studio-surfaces.md) has since removed the Tavily web-search pipeline, and no active search provider exists. For phase 5 the owner chose the simpler path: **Hermes performs web research itself** with its own search provider (initially Tavily) and its own key, and delivers the results to Laravel only as data.

Consequences of that choice:

- Laravel keeps the research result tables (`content_research_runs`, `content_research_sources`, `content_item_sources`) as the place research lands; they stay populated by `submit_research_source` and `submit_research_summary`, not by a Laravel-side search worker.
- Web results are untrusted input, exactly like AI copy: URLs pass the existing `UrlPolicy` filter, are canonicalised and de-duplicated on ingestion, and the stored source is metadata plus a bounded summary, never the full page.
- The egress allowlist in the Hermes runbook must include the research provider (Tavily) alongside the AI provider and Content Studio's internal endpoint. Hermes' search key is its own secret, held in its secret store and never in the Laravel app or `.env`.
- This re-opens the "search provider" decision recorded as still-open in the planning document. It is resolved here for phase 5 (Hermes-side, Tavily first) and remains reversible: if the owner later prefers a Laravel-owned search provider, only the Hermes configuration and the egress allowlist change, not the ingestion tools.

### 5. Write tools (draft-only, versioned, idempotent)

`submit_research`, `submit_weekly_plan_draft`, `submit_revision_draft`, `complete_agent_run`.

**Amended 2026-11-28 (phase 3, see [`../hermes-phase-3-plan.md`](../hermes-phase-3-plan.md)):**

- **A token writes for one person.** `hermes:token --actor=<username>` records `acting_user_id`. Every row Hermes writes names that active person, as `content:import-brand --actor` does, and carries `content_agent_run_id`. A token without an actor, or whose actor is inactive, is refused on every write (403). No service user is created.
- **`submit_research`** replaces `submit_research_source` and `submit_research_summary`. One atomic call carries the query, a bounded summary, and up to 10 sources. Laravel never fetches the pages.
- **A weekly plan is a proposal.** `submit_weekly_plan_draft` writes `content_weekly_plans` and its entries, never content items. A person accepts or rejects each entry in Kalender, and accepting creates the item as that person. `submit_content_brief_draft` is dropped: an entry carries its brief.
- **`submit_revision_draft`** writes revision N+1 through `RevisionCopier`, only on a **Draft** item that came from an accepted Hermes entry, and only while `expected_revision` is still active. It never edits in place, never uses `SaveContentRevision` (which returns a Ready item to Draft), and never touches Ready or Published items.
  - **Hand-off (amended 2026-11-28, phase 3b, see [`../hermes-phase-3b-plan.md`](../hermes-phase-3b-plan.md)):** Hermes may write only while no person has written the item's content since acceptance: revision 1 untouched, and every later revision Hermes' own and unedited. The first save, image upload, or AI request by a person locks Hermes out of that item for good (409 `ITEM_TAKEN_OVER`), so a person never loses words to Hermes.
  - **Version:** `expected_version` is an opaque `revision_version` built from the active revision's id and `updated_at`, because a draft is edited in place. A mismatch is 409 `REVISION_STALE`. Hermes reads it, the fields, the rule findings, and whether it may write from `get_item_draft`, which serves only items from accepted Hermes entries. `get_recent_content` marks `from_hermes` and `writable_by_hermes`.
  - The person sees *lewat Hermes* in revision history and a one-line notice in the Draft workspace while the active revision is Hermes'.
- **`request_copy_generation` is deferred.** Hermes writes copy itself, and Laravel's generation needs a queue worker that production lacks.

Each write:

- Requires `agent_run_id` and an **`Idempotency-Key` header**. A repeated key returns the first stored result instead of writing twice, through the existing `IdempotencyGate` and `idempotency_keys` table with a `hermes.*` scope (amended 2026-11-28: no separate table).
- Requires **`expected_version`** wherever it mutates an existing item or revision; a mismatch returns `409` and changes nothing, so a retry never overwrites a person's edit.
- Can only create or update **DRAFT** material. `submit_revision_draft` writes a `content_revisions` row and never sets `ready_revision_id`, `approved_revision_id`, or a status past `DRAFT`.
- Is validated by the same domain validators a human uses (brand rules, image requirements where relevant) and refuses with `422` plus a field map on failure.

### 6. Forbidden, by construction

The API exposes **no** endpoint that approves, marks Ready, publishes, archives, or deletes content/assets, or that changes brand knowledge, campaigns, product facts, or credentials. The ADR-0011 architecture test is extended: no `Internal\Content` route may call `TransitionContentStatus`, `MarkContentReady`, `RecordPublication`, `ArchiveContent`, or any credential or brand-write action. Hermes also never moves an item between statuses in *either* direction. Ready back to Draft is a status change too, so `ReturnContentToDraft` and `SaveContentRevision` are forbidden under `Internal\Content` and `Hermes\*` as well.

### 7. Local macOS runtime (Docker Desktop)

- Hermes runs as a pinned-image container via Compose; its data lives outside the repo, in a Docker volume (amended 2026-11-28: a Mac bind mount breaks Hermes' private control socket). The Content Studio token is a Compose secret from a mode-600 file, never in its config. No key in `compose.yaml` or Laravel `.env`; secrets are injected at run time.
- Hermes calls `http://host.docker.internal:8000/api/internal/content/...` (the `php artisan serve` port) with a local-only token created by `php artisan hermes:token`, which the owner pastes into the Hermes secret store.
- The internal route group is gated by config `content.hermes.enabled`; when off (the default) every `/api/internal/*` route returns `404`, so a misconfigured or absent Hermes changes nothing.
- No permanent scheduler and no risky tools in phase 5; runs are started by hand. **Amended by [ADR-0021](0021-hermes-on-telegram.md) (phase 6):** Hermes runs as a long-lived gateway with Telegram (owner only, long polling, no port) and its own cron for the daily report and a paused weekly plan; the other risky tools stay off.
- **Amended 2026-11-28 (phase 4):**
  - The image is pinned by `X.Y.Z` tag *and* digest. The container publishes no port (gateway, dashboard, or webapp), runs non-root with `no-new-privileges` and all capabilities dropped, has CPU and memory limits, and mounts only `~/.hermes` and the adapter, read-only.
  - Of Hermes' built-in tools only web search (Tavily) stays. Terminal, file, code execution, browser, messaging, and memory are disabled, because Laravel is the source of truth.
  - Hermes uses its own model key, separate from Laravel's `CONTENT_TEXT_API_KEY` and capped at the provider, and its own Tavily key. The owner types both into Hermes' setup.
  - Installing Docker Desktop, pulling images, and creating keys each need the owner's explicit approval.
- Outbound network from the container is limited to the AI provider, the research provider (Tavily, per section 4a), and the Content Studio internal endpoint. Locally this is enforced, not trusted: Hermes sits on an `internal` Compose network whose only exit is a pinned allowlisting proxy (amended 2026-11-28, phase 4). No other egress.

### 8. Configuration and feature flag

- `config/content.php` gains a `hermes` block: `enabled` and `token_abilities` in phase 1; `max_tool_calls_per_run` and `max_run_minutes` with agent runs in phase 2. There is no budget key (section 3) and no `allowed_tools`: the route list is the allowlist.
- The whole integration is off by default. Enabling it is a config change plus a created token, never a code change.

## Alternatives considered

- **Let Hermes query MySQL read-only.** Rejected: bypasses domain validation and audit, and a read credential is hard to keep read-only over time.
- **MCP server inside Laravel.** Rejected for phase 5: more moving parts and a new protocol dependency before the tool contract is proven; JSON-over-HTTP with faked tests is enough to start.
- **Reuse the public `/api/v1` surface.** Rejected: those endpoints serve customers and payments; mixing agent tools there would widen the public attack surface and couple Content Studio to the payments API boundary.
- **One long-lived shared secret with full write access.** Rejected: violates least privilege; per-token abilities and draft-only tools keep the blast radius small.

## Consequences

- New infrastructure: two tables (`hermes_service_tokens`, `content_agent_runs`), a `hermes.*` scope in the existing `idempotency_keys`, an `AuthenticateHermes` middleware, a `hermes:token` artisan command, and the `Internal\Content` route group behind a config flag.
- The tools are additive: they create `content_agent_runs`, `content_research_runs` and `content_research_sources`, `content_weekly_plans` and their entries (new), and draft `content_revisions` N+1 on accepted Hermes items only. They never transition status, and content items are created only by a person accepting an entry.
- Phase 3 adds a review surface: **Usulan Hermes** in Kalender, where a person accepts or rejects each proposed entry.
- Testing stays cheap: each tool is a route that can be faked and asserted against the database, plus an architecture test that the forbidden actions are unreachable from `Internal\Content`.
- Operational cost: the owner must create and rotate a token, keep the flag off until the local pilot passes, and watch spend at the provider (`spent_usd` per run is informational). Turning it off stops Hermes with no data migration.
- Deferred: image generation, assistant packaging, MCP, scheduling, and any non-draft automation all remain out of scope until this contract is proven in the local pilot.

## Validation

- Unit/feature tests: every read tool returns only the calling brand's data; every write tool is idempotent across duplicate keys; `expected_version` mismatch yields `409`; a token without an ability gets `403`; with the flag off every `/internal/*` route returns `404`.
- Architecture test: no `Internal\Content` route references the forbidden actions from section 6.
- Research ingestion: a submitted URL that fails `UrlPolicy`, or a duplicate URL within a run, is rejected or merged; the stored source holds metadata plus a bounded summary and no full page body.
- Manual local pilot: a hand-started Hermes run reads brand context and submits one research summary and one weekly-plan draft; the operator sees them in Content Studio as draft material and a person still marks Ready and records the post.

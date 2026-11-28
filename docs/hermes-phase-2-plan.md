# Hermes integration — Phase 2 implementation plan

- Status: Implemented. The owner took every recommendation in [Decisions needed](#decisions-needed) on 2026-11-28; ADR-0019 is amended to match.
- Date: 2026-11-28

> **As built** (differs from the plan below): facts are capped at 100 with a `truncated` flag, because silently dropping an approved fact could make Hermes miss one. A fourth run error, `RUN_ALREADY_OPEN` (409), covers a second open run per token. An idempotent replay of a start returns the original 201 with `meta.idempotentReplay: true`, like orders. The phase 1 tools now also accept `agent_run_id`, and they take a resolved brand from `AgentRunGuard`, so the two phase 1 controllers merged into one `HermesToolController`. The architecture rule forbids the whole `App\Domain\Content\Actions` namespace plus the operator-only Hermes actions. `get_recent_content` covers posts planned since `days` ago, including the ones planned later, and `get_content_performance` keeps the Insight page's camelCase keys. The campaign period rule moved into `ContentCampaign::period()`, which the presenter now uses too.
- Depends on: [ADR-0019](decisions/0019-hermes-internal-tool-api.md), [phase 1](hermes-phase-1-plan.md) (merged in #11)
- Related: [`content-studio-ai-planning-plan.md`](content-studio-ai-planning-plan.md) (Fase 5), [`runbooks/content-studio-hermes.md`](runbooks/content-studio-hermes.md)

> Phase 2 gives Hermes **everything it needs to read before it plans**, and an **agent run** that wraps a session. It still writes no content: the only rows it creates are the run record itself. Approve, Ready, Publish, Archive, and every brand-write stay unreachable, as in phase 1.

## Where this sits

| Phase | Content | State |
|---|---|---|
| 1 | Service tokens, flag, `get_brand_profile`, `get_content_rules` | Done (#11) |
| **2** | **Agent runs, and the remaining read tools** | **This plan** |
| 3 | Draft-only write tools (`submit_*`, `request_copy_generation`, `submit_revision_draft`), `content_weekly_plans`, `expected_version` | Next |
| 4 | Hermes runtime locally (Compose, egress allowlist), shadow-mode pilot | Needs install approval |
| 5 | Hermes on staging/production on a non-cPanel host | Host not chosen |

## Goal of phase 2

A hand-started Hermes session can open a run for one brand, read that brand's full planning context through six tools, and close the run. Every tool call inside a run is counted and stopped at a limit. A run that outlives its time limit, or that an operator cancels, refuses further calls.

## Decisions needed

These change what gets built. Each has a recommendation.

1. **Budget per run.** ADR-0019 §3 records `budget_usd` / `spent_usd` and refuses calls over budget. On 2026-11-08 the owner decided *the application sets no cost limit*: spend is capped at the provider dashboard (planning plan, "Budget awal"). Hermes' model calls happen inside Hermes, so Laravel cannot measure them anyway.
   **Recommendation:** enforce technical limits only (tool calls per run, run duration). Store `spent_usd` as a number Hermes reports when it completes the run, for visibility only, with no cap. ADR-0019 §3 and §8 are amended to match.
2. **`get_upcoming_business_events` has no data source.** No table holds business events (holidays, launches, promos). Campaigns are the only planned, dated pushes.
   **Recommendation:** defer the tool. `get_active_campaigns` returns running *and upcoming* campaigns, which covers planned pushes. Add events later only if the owner wants a calendar of them, and that would need its own small ADR.
3. **How "similar topic" is decided.** Today the rule check flags a topic repeated within `topic_repeat_days` by exact, case-insensitive match (`ContentRuleValidator::topicSpacing`).
   **Recommendation:** keep it deterministic. Match a normalized topic exactly, or the topic text inside another item's topic or title. No embeddings: they can attach later to the same tool without changing its contract.
4. **Retention of run records** (planning plan, open question 6).
   **Recommendation:** keep runs indefinitely for now. They are small, and `trace_summary` is bounded to 4 KB and redacted. Decide pruning together with research-snapshot retention.

## What we add

### 1. Database: `content_agent_runs`

| Column | Notes |
|---|---|
| `id`, `public_id` | ULID `public_id` is the `agent_run_id` Hermes passes |
| `hermes_service_token_id` | FK, the token that started the run |
| `content_brand_id` | FK. A run belongs to exactly one brand |
| `objective` | string, at most 500 characters, e.g. "Rencana minggu 2026-12-07" |
| `status` | `RUNNING`, `COMPLETED`, `FAILED`, `CANCELLED`, `TIMED_OUT` |
| `tool_call_count` | unsigned int, incremented per counted call |
| `max_tool_calls`, `expires_at` | Limits copied from config at start, so a config change never alters a running run |
| `spent_usd` | nullable decimal(10,6), reported by Hermes on completion; never enforced (decision 1) |
| `outcome` | nullable string, at most 1,000 characters, Hermes' closing note |
| `trace_summary` | nullable JSON, at most 4 KB, redacted: tool names and counts, never prompts, keys, or page bodies |
| `started_at`, `finished_at`, timestamps | |

The status names stay coarse on purpose. The planning plan's `RESEARCHING → PLANNING → GENERATING_*` stages describe what Hermes is doing inside a session. Laravel only needs to know whether the run may still call tools.

### 2. Domain: `App\Domain\Content\Hermes`

- `Models\ContentAgentRun`: `isOpen()` (RUNNING and not expired).
- `Actions\StartAgentRun`: the brand must be active, and the token must not already have an open run (one run at a time per token). Copies the limits from config.
- `Actions\CompleteAgentRun`: RUNNING → `COMPLETED` or `FAILED` with outcome, `spent_usd`, and `trace_summary`. Refused when the run is not open.
- `Actions\CancelAgentRun`: operator-only (CLI) → `CANCELLED`.
- `Support\AgentRunGuard::count(?string $runId, ContentBrand $brand, HermesServiceToken $token)`: when a run id is given, the run must be open, belong to the calling token and to the same brand, and be under `max_tool_calls`. Increments the count in a row lock. An expired RUNNING run is flipped to `TIMED_OUT` on that call, so no scheduler is needed.
- Six read tools in `Hermes\Tools` (contracts below), each a single read with no network call.

Starting, completing, cancelling, and timing out are audited (`hermes_run.*`) with no trace body.

### 3. HTTP

- `POST /api/internal/content/agent-runs` → `StartAgentRun`. Requires an `Idempotency-Key` header, through the existing `App\Support\Idempotency\IdempotencyGate` with scope `hermes.agent_run`. This **reuses** the `idempotency_keys` table, so ADR-0019's separate `content_idempotency_keys` table is not built.
- `POST /api/internal/content/tools/complete_agent_run` → `CompleteAgentRun`. Idempotent by nature: a repeat on a closed run returns that run's final state.
- Six read routes under `tools/`. Each read accepts an optional `agent_run_id`: inside a run the call is counted and checked by `AgentRunGuard`, and outside a run it works as in phase 1.
- Every route stays behind `throttle:hermes` and `AuthenticateHermes:content:read`. Starting a run creates no content, so it needs no write ability.
- New error codes: `RUN_NOT_OPEN` (409), `RUN_LIMIT_REACHED` (429), `RUN_BRAND_MISMATCH` (403).

### 4. Read tool contracts

Every tool takes `brand_code` (and optionally `agent_run_id`), serves one active brand only, and returns only what the operator already sees. Dates are business-time (WIB) `YYYY-MM-DD`; timestamps are UTC ISO 8601. People appear by nothing: no names, usernames, or user ids.

| Tool | Extra arguments | `data` |
|---|---|---|
| `get_active_campaigns` | `ahead_days` (default 30, at most 90) | Running and upcoming campaigns (`is_active` true): `name`, `objective`, `starts_on`, `ends_on`, `period` (`running`/`upcoming`). This is the same period rule as `ContentBrandPresenter::campaign`, moved into the domain so both share it: the domain may not use `App\Http` |
| `get_approved_product_facts` | `category` (optional, a `ContentFactCategory`), `on` (date, default today) | Facts in `ContentFact::usableOn($on)`, the same scope the rule check uses: `category`, `statement`, `source`, `campaign` name or null, `valid_until` |
| `get_recent_content` | `days` (default 30, at most 90), `include_archived` (default false) | At most 50 items by `planned_at` descending: `id` (public), `title`, `topic`, `theme`, `campaign`, `status`, `planned_at`, `published_at`, `caption_excerpt` (at most 300 characters) |
| `get_content_performance` | `days` (30 or 90) | `PerformanceSummary::forBrand` as is: it names themes, campaigns, and topics, never a person, and a test keeps it that way |
| `find_similar_topics` | `topic` (at most 200 characters), `days` (default the brand's `topic_repeat_days`, else 60; at most 365) | At most 20 items per decision 3: `id`, `title`, `topic`, `planned_at`, `status`, `match` (`topic`/`title`) |
| `get_weekly_planning_constraints` | `week_start` (a Monday) | `week` {start, end}; `planned` (items already in that week: day, title, theme, status); `campaigns_running`; `themes` (active); `topic_repeat_days` and `recent_topics` (topics used in the window before the week). **No post quota**: the calendar does not force a count (planning plan, open question 2) |

An unknown or inactive brand is a 404, and an invalid argument is a 422 with a field map, both as in phase 1.

### 5. Config

`config/content.php` → `hermes` gains `max_tool_calls_per_run` (default 60) and `max_run_minutes` (default 30), both read from `.env` and copied onto the run at start. `allowed_tools` from ADR-0019 is not added: the route list already is the allowlist.

### 6. Operator CLI

`php artisan hermes:runs` lists recent runs (brand, status, calls, started, finished). `--cancel=<public_id>` cancels one. A back-office screen waits for phase 3, when runs produce drafts worth showing.

### 7. Architecture guard

Extend the phase 1 rule so it also covers `App\Domain\Content\Hermes\Support`. Add one more rule: Hermes tools, support, and controllers may not use anything in `App\Domain\Content\Actions`, which is where every content write lives. An architecture test cannot see a direct model write, so each tool's feature test also asserts that item, revision, and fact row counts are unchanged. Phase 2 writes only `content_agent_runs`.

### 8. Tests

Feature (`tests/Feature/Internal/`):

- Each read tool: 200 with only the calling brand's rows (a second brand's rows are seeded and must be absent), 404 for an unknown brand, 422 for a bad argument, and no person's name in the JSON.
- `get_approved_product_facts` excludes retired and expired facts, and matches the rule check on the same fixture.
- `get_weekly_planning_constraints` refuses a non-Monday `week_start`, and lists items planned in that week only.
- Runs: start needs `Idempotency-Key` (a repeat returns the same run); a call with another brand's run id is 403; the call after `max_tool_calls` is 429; a run past `expires_at` becomes `TIMED_OUT` and refuses with 409; after `complete_agent_run` or `--cancel`, the next counted call is 409; a second concurrent run for the same token is refused.
- Audit rows for start, complete, cancel, and time-out, with no trace body.

Architecture: the rules in section 7.

## Sequence of work

1. ~~Owner answers [Decisions needed](#decisions-needed); amend ADR-0019 §3, §4, and §8 to match.~~ Done 2026-11-28.
2. Migration and model for `content_agent_runs`, plus config keys.
3. `StartAgentRun`, `CompleteAgentRun`, `CancelAgentRun`, `AgentRunGuard`, with feature tests.
4. Run routes (start, complete), with `IdempotencyGate` and the new error codes.
5. `hermes:runs` command and its test.
6. Six read tools and their controllers, one at a time, each with its tests.
7. Architecture guard.
8. Docs: API README (tools and error codes), data dictionary (`content_agent_runs`), runbook (start, read, complete a run by hand), and this plan marked Implemented.

## Risk and boundary checks

- **Still no content writes.** The only new row types are runs and idempotency keys; the guard fails the build otherwise.
- **Brand isolation.** Every tool is keyed by one brand code, and a run id from another brand is refused. There is still no "list all brands" tool.
- **No personal data.** Tool output carries no user names or ids. Performance output is checked for that in a test.
- **Bounded output.** Every list has a hard cap (20 or 50 rows, 300-character excerpts, and a 4 KB trace), so a tool cannot dump the database.
- **Default-off unchanged.** With `CONTENT_HERMES_ENABLED=false`, every new route is a 404 too.
- **No scheduler dependency.** Time-outs are applied on the next call; nothing needs a cron or queue worker on cPanel.

## Definition of done

- All checks green: `pint`, `phpstan`, `lint`, `typecheck`, `pest`, `build`, and `e2e` (no UI change is expected).
- Locally, a token can start a run, call all six tools inside it, hit the call limit, and complete the run; `hermes:runs` shows it.
- ADR-0019 amended per the decisions, and the docs listed in step 8 updated in the same change.

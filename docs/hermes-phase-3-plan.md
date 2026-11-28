# Hermes integration — Phase 3 implementation plan

- Status: 3a implemented; 3b next. The owner took every recommendation in [Decisions needed](#decisions-needed) on 2026-11-28; ADR-0019 §5, §6, and Consequences are amended to match.
- Date: 2026-11-28

> **3a as built** (differs from the plan below): *Usulan Hermes* is a section above the Kalender listing every open proposal (at most 10), whatever month is shown, rather than a badge on a week of the grid; its sheet stays open after the last decision. **Tolak semua sisa** rejects every pending entry at once. Minting a token with a write ability but no `--actor` is refused, because such a token could never write. Accepting and rejecting are person actions in `App\Domain\Content\Actions` (`AcceptPlanEntry`, `RejectPlanEntry`), the namespace the architecture test forbids to every Hermes class. `submit_research` reports dropped URLs on its first response only. A second open proposal gets 409 `PLAN_ALREADY_PROPOSED`. The local and e2e demo data include one proposal, made through the real Hermes actions.
- Depends on: [ADR-0019](decisions/0019-hermes-internal-tool-api.md), [phase 2](hermes-phase-2-plan.md) (#13)
- Related: [ADR-0012](decisions/0012-simplified-content-studio-workflow.md), [`content-studio-simplification-plan.md`](content-studio-simplification-plan.md) (Fase 5, weekly AI planner), [`content-studio-ai-planning-plan.md`](content-studio-ai-planning-plan.md) (Fase 5)

> Phase 3 is the first time Hermes **writes**. Everything it writes is draft material that a person reviews: research lands as sources, a weekly plan lands as a *proposal*, and copy lands as a *new* draft revision. Hermes still cannot mark Ready, publish, archive, delete, or change brand knowledge, campaigns, facts, or themes, and it can never move an item between statuses. That includes Ready back to Draft.

## Where this sits

| Phase | Content | State |
|---|---|---|
| 1 | Service tokens, flag, two read tools | Done (#11) |
| 2 | Agent runs, six more read tools | #13 |
| **3a** | **Who Hermes writes as; research ingestion; weekly plan proposals and their review in Kalender** | **This plan** |
| **3b** | **Draft revisions on items that came from an accepted proposal** | **This plan** |
| 4 | Hermes runtime locally (Compose, egress allowlist), shadow-mode pilot | Needs install approval |
| 5 | Staging/production on a non-cPanel host | Host not chosen |

**Recommendation: ship 3a and 3b as two PRs.** 3a never touches an existing item: a person turns a proposal into items. 3b writes onto items people work on, so it carries the riskiest rules. 3b should land only after 3a has been used once.

## What the code already decides

These findings from the current code shape the plan:

- **Almost every content row names a user.** `created_by_user_id`, `author_user_id`, `added_by_user_id`, `linked_by_user_id`, and `requested_by_user_id` are all `NOT NULL` foreign keys to `users`. A Hermes write needs a user to record (decision 1).
- **`SaveContentRevision` is unsafe for Hermes.** It edits an open draft *in place*, so Hermes would overwrite a person's words. On a Ready item it starts a new revision and **returns the item to Draft** (ADR-0012). That is a status change Hermes must never cause.
- **`RunCopyGeneration` already has the safe shape.** It always writes a *new* revision through `RevisionCopier`, only while the item is still Draft and its active revision is the one it started from. Otherwise nothing is applied and the run is `DISCARDED`. Hermes revisions copy this pattern (3b).
- **`AddManualSource` reads the page title over the network** when none is given. Hermes already fetched the page, so ingestion must not fetch again. It reuses `UrlPolicy` (refusal, canonical URL, identity, trust, `clean`) without the reader.
- **`content_research_runs` has no summary column** and models one search call. A Hermes research step fits it with `provider = 'hermes'`, plus a summary.
- **Copy generation needs a queue worker**, and production has none (`runbooks/content-studio-ai.md`).

## Decisions needed

Each has a recommendation.

1. **Who a Hermes write is recorded as.**
   - *(a) Recommended:* a token acts **for one person**. `hermes:token <name> --actor=<username>` records `acting_user_id`, the same pattern as `content:import-brand --actor`. Rows Hermes writes name that person *and* carry `content_agent_run_id`, so screens show "Hermes, atas nama Rizki". The person must stay active, or write tools return 403. Existing tokens have no actor and keep read access only.
   - *(b)* A dedicated `hermes` user with `is_active = false`. It needs no person, but anyone in Pengguna could activate it and set a password. Preventing that means a new "service account" concept in users (ADR-0009 has one access level).
2. **Merge `submit_research_source` and `submit_research_summary` into one `submit_research`.** One call carries the query, a summary of at most 2,000 characters, and up to 10 sources, written atomically. Two calls would leave half-written research when the second fails, and the summary has no home without its sources. *Recommended.*
3. **A weekly plan is a proposal, not items.** The simplification plan's Fase 5 says to "save only the chosen candidates as Draft", and the planning plan says to start in shadow mode. So `submit_weekly_plan_draft` writes a proposal with entries, and a person accepts or rejects each entry in Kalender. Accepting one creates the item through `CreateContentItem` *as that person*. `submit_content_brief_draft` is **dropped**: an entry carries its brief, and later brief changes are a 3b revision draft. *Recommended.*
4. **Where 3b revision drafts may land.** Recommended: only on items that came from an accepted Hermes entry, only while the item is **Draft**, always as a **new** revision based on `expected_revision`, which must still be the active one. Never in place, and never on Ready or Published (both return 409). A person's own posts stay untouched unless they accepted Hermes' idea for them.
5. **`request_copy_generation` is deferred.** Hermes is itself a writing model and can submit copy through `submit_revision_draft`. Asking Laravel's provider to write as well doubles the cost, and it needs a queue worker that production does not have. Revisit after the pilot. *Recommended.*

ADR-0019 §5, §6, and the Consequences section are amended to match before code lands.

## Phase 3a

### Identity and abilities

- Migration: `hermes_service_tokens.acting_user_id` (nullable FK `users`). `hermes:token --actor=<username>` sets it, and the command refuses an inactive or unknown username.
- `AuthenticateHermes` gains a write mode. A write route checks its own ability (`content:research` or `content:plan`) and that the token's actor exists and is active; otherwise 403 `FORBIDDEN`. Read routes are unchanged.
- Every write needs an open `agent_run_id` (counted like a read) and an `Idempotency-Key` through `IdempotencyGate`, scope `hermes.<tool>:<token public id>`.

### `submit_research` (`content:research`)

Body: `brand_code`, `agent_run_id`, `query` (at most 300 characters), `summary` (at most 2,000), and `sources` (1–10 items: `url`, `title` (at most 300), `summary` (at most 600), optional `published_on`).

- Each URL passes `UrlPolicy::refusal`. A refused URL is dropped and reported, never stored. Titles and summaries go through `UrlPolicy::clean`. Nothing is fetched.
- A URL already known for the brand (same `identity`) reuses that source and keeps its first title. New sources get `origin = HERMES` (a new `SourceOrigin` case) and the trust `UrlPolicy::trust` gives.
- One `content_research_runs` row: `provider = 'hermes'`, status `SUCCEEDED`, the query, `results_count`, `dropped_count`, `result_source_ids`, plus new nullable columns `summary` and `content_agent_run_id`. `requested_by_user_id` is the token's actor.
- Response: the research run id, and per URL `stored`, `reused`, or `dropped` with the reason.
- The sources appear wherever brand sources already do (the item's source picker). Hermes never cites a source on an item.

### `submit_weekly_plan_draft` (`content:plan`)

Body: `brand_code`, `agent_run_id`, `week_start` (a Monday), `objective` (at most 300), `strategy` (at most 2,000), optional `research_run_ids`, and `entries` (1–14 items: `planned_at` inside that week, `idea` (at most 1,000, like *Tambah konten*), optional `theme` name and `campaign` name, `topic`, `rationale` (at most 500), and `source_urls` (at most 8, sources already submitted for the brand)).

- Validation matches a person's: a theme must be active for the brand, and a campaign must run on the entry's day. Topic spacing is reported as a warning, as the rule check does, never blocking.
- New tables:
  - `content_weekly_plans`: brand, agent run, `week_start`, objective, strategy, `status` (`PROPOSED`, `REVIEWED`), and `reviewed_at`.
  - `content_weekly_plan_entries`: plan, position, `planned_at`, idea, theme, campaign, topic, rationale, `source_ids`, `decision` (`PENDING`, `ACCEPTED`, `REJECTED`), `decided_by_user_id`, `decided_at`, and `content_item_id` once accepted.
- A brand has at most one `PROPOSED` plan per week. A new submission for the same week is refused with 409 until the person reviews or rejects the open one, so a person's half-reviewed plan is never replaced.

### Review in Kalender (UI)

- In the month view, a week with a proposal shows **Usulan Hermes (N)**. It opens a sheet that lists each entry with its day, idea, theme, campaign, rationale, sources, and any topic warning, plus a link to the research summary.
- **Jadikan draft** runs `CreateContentItem` as the signed-in person, with the idea as the first brief (the existing behaviour). It then cites the entry's sources with `CiteSource` (at most 8) and marks the entry `ACCEPTED`. **Tolak** marks it `REJECTED`. When no entry is `PENDING`, the plan becomes `REVIEWED`.
- Hermes' text is untrusted. It is rendered as plain text (Vue's default escaping, never `v-html`), and nothing in it can trigger an action.
- Both decisions are audited (`hermes_plan.entry_accepted`, `hermes_plan.entry_rejected`). `docs/design.md` describes the sheet, and an e2e test covers accept and reject.

## Phase 3b

### `submit_revision_draft` (`content:draft`)

Body: `brand_code`, `agent_run_id`, `item_id`, `expected_revision`, `fields` (any of `objective`, `audience`, `brief`, `caption`, `hashtags`, `alt_text`, and `visual_direction`, each with the limits a person's form has), and `note` (at most 500).

- Allowed only when the item came from an accepted Hermes entry, is **Draft**, and `expected_revision` is still its active revision. Otherwise 409 with a new code: `ITEM_NOT_DRAFT`, `REVISION_STALE`, or `ITEM_NOT_FROM_HERMES`.
- Writes revision N+1 through `RevisionCopier`, then applies the fields. The image is never touched. It never edits in place and never calls `SaveContentRevision`. The new revision records `content_agent_run_id`, and its author is the token's actor.
- Returns the new revision id and the rule-check findings, so Hermes can fix errors in a following draft. Errors do not block a draft, exactly as for a person: they block Ready, which only a person can mark.
- The item page shows "Draf dari Hermes" on such revisions. History already lists every revision, so the previous text is never lost.

## Tests

- **Identity:** a token without an actor, or with an inactive actor, gets 403 on every write. Writes are attributed to the actor and carry the agent run.
- **Idempotency:** the same key replays the same research run, plan, or revision, and a different body with the same key gets 422 `IDEMPOTENCY_KEY_REUSED`.
- **Research:** refused URLs are dropped and reported, a known URL is reused, nothing is fetched (`Http::preventStrayRequests` already guards this), and text is cleaned and bounded.
- **Plans:** entries outside the week, an inactive theme, or a campaign not running that day get 422. A second open proposal for the same week gets 409. Accept creates an item as the person and cites the sources; reject leaves no item.
- **Revisions (3b):** a Ready item gets 409 and its status is unchanged; a stale `expected_revision` gets 409; an item not from Hermes gets 409; a success writes N+1 and leaves N untouched.
- **Architecture:**
  - Write tools may use only the actions listed for them: `CreateContentItem` and `CiteSource` from the review controller (as a person, not Hermes), and `RevisionCopier` for 3b.
  - `MarkContentReady`, `MarkContentPublished`, `ArchiveContent`, `ReturnContentToDraft`, `SaveContentRevision`, and every brand-write stay forbidden under `Internal\Content` and `Hermes\*`.
- **E2E:** Usulan Hermes → Jadikan draft → the item appears in Kalender; Tolak; no axe violations; no overflow on phones.

## Sequence of work

1. ~~Owner answers [Decisions needed](#decisions-needed); amend ADR-0019 §5, §6, and Consequences.~~ Done 2026-11-28.
2. **3a**, in order:
   1. Token actor (migration, `--actor`, write-mode auth).
   2. `submit_research`.
   3. Plan tables and `submit_weekly_plan_draft`.
   4. The review sheet, its two actions, design docs, and e2e.
   5. Docs and the runbook. One PR.
3. Use 3a once locally (a hand-made run is enough).
4. **3b:** `submit_revision_draft`, the "Draf dari Hermes" label, tests, and docs. Second PR.

## Risk and boundary checks

- **No status change by Hermes, ever.** No Hermes path calls a status action or `SaveContentRevision`; the architecture test fails the build otherwise. Items are created by a person accepting an entry.
- **No overwrite of a person's work.** Plans never replace an open proposal. Revisions are always N+1 on Draft items Hermes proposed, and are refused on a stale base.
- **Accountability.** Every Hermes row names an active person and an agent run. Revoking the token or deactivating the person stops writes at once.
- **Untrusted text.** All Hermes text is bounded, cleaned, and rendered as text. URLs pass the same policy as a person's.
- **Still default-off.** The flag keeps every route a 404, and nothing changes for people who never open a proposal.

## Definition of done

- 3a: all checks green including e2e. Locally, a run submits research and a plan, a person accepts two entries and rejects one in Kalender, and the two items appear as Draft with their sources cited.
- 3b: all checks green. A revision draft lands as N+1 on an accepted item, and a Ready item refuses it with its status unchanged.
- ADR-0019 amended per the decisions; API README, data dictionary, design doc, and runbook updated in each PR.

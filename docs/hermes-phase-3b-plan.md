# Hermes integration — Phase 3b implementation plan

- Status: Implemented. The owner took every recommendation in [Decisions needed](#decisions-needed) on 2026-11-28; ADR-0019 §4 and §5 are amended to match.
- Date: 2026-11-28

> **As built** (differs from the plan below): a person's write is read from the **audit** (`content.revised`, which every save and image upload records, and `content.generation_requested`), not from timestamps. `updated_at` has one-second precision, so an edit in the same second as acceptance would slip past it. For the same reason `revision_version` is a hash of the revision's id, its seven fields, and its image checksum, not of `updated_at`. The editor notice follows a `hermesDraft` page prop that is true only while Hermes may still write, so it also disappears when a person edits Hermes' own revision in place. `submit_revision_draft` reports findings on its first response only (a replay reads them with `get_item_draft`). The refusal messages live in `HermesDraftPolicy`. Unknown fields are read from the raw input, because `validated()` drops nested keys without a rule. The demo data include one accepted item with a Hermes draft.
- Depends on: [ADR-0019](decisions/0019-hermes-internal-tool-api.md) §5, [phase 3 plan](hermes-phase-3-plan.md) (3a in #14)
- Related: [ADR-0012](decisions/0012-simplified-content-studio-workflow.md), [ADR-0013](decisions/0013-status-driven-content-detail-workspace.md)

> 3b lets Hermes write **copy** onto the Draft items a person created from its proposals. Every write is a new revision, never an edit in place, and never a status change. The moment a person saves anything on that item, Hermes stops touching it.

## Goal

After a person accepts a Hermes proposal entry, Hermes can fill in that Draft's objective, audience, brief, caption, hashtags, alt text, and visual direction as a new revision. It sees the brand-rule findings for its draft and may improve on it. The person reviews it, edits it, and marks it Ready. Only a person can mark Ready.

## What the code already decides

- **A draft is edited in place.** `SaveContentRevision` changes an open revision without changing its id, so a revision id alone cannot tell whether someone edited it. `RunCopyGeneration` already handles this by also comparing the base revision's `updated_at` with the time it started. 3b needs the same kind of version (decision 2).
- **A stale save hurts the person.** When a person's save is refused as stale, the controller only flashes an error, and they must reload to save. If Hermes wrote while someone was typing, that person could lose their words. So the plan avoids the collision instead of just detecting it (decision 1).
- **`RevisionCopier::copy`** already starts N+1 from a revision, image row included, without changing the source. This is exactly the safe write, and the image is never Hermes' to change.
- **The person's field limits** live in `SaveContentRevisionRequest` (objective 1,000; audience 1,000; brief 5,000; caption 2,200; hashtags 1,000 with an Instagram hashtag cap; alt text 1,000; visual direction 3,000). Hermes must get exactly these, so they move to one shared place.
- **AI provenance is already shown.** Revision history says *dengan AI* for a `generation_run_id`, and a Hermes label fits beside it.

## Decisions needed

Each has a recommendation.

1. **When Hermes may write: a hand-off rule.**
   - *Recommended:* Hermes may write only while **no person has written the item's content since acceptance**. Revision 1 must be the untouched one created on acceptance, and every later revision must be Hermes'. None of them may have been edited after creation. The first time a person saves, uploads an image, or asks the item's own AI for copy, Hermes is locked out of that item for good (409 `ITEM_TAKEN_OVER`). Nobody can lose words to Hermes, and there is no "who wins" question.
   - *Alternative:* allow writes at any time, guarded only by the version check. This is simpler, but a person editing at the same moment gets a stale save and may lose unsaved typing.
2. **The version Hermes sends back.** *Recommended:* an opaque `revision_version` that changes whenever the active revision changes, even in place. It is built from the revision's public id and its `updated_at`, and given out by a new read tool (decision 3). A mismatch returns 409 `REVISION_STALE` and writes nothing.
3. **How Hermes finds and reads its items.** *Recommended:*
   - `get_recent_content` gains `from_hermes` and `writable_by_hermes` per item.
   - A new read tool, `get_item_draft`, returns one item's active revision fields, `revision_version`, `has_image`, the current rule findings, and whether Hermes may write now (with the reason when not).
   - It serves only items that came from an accepted Hermes entry of the calling brand.
4. **What the person sees.** *Recommended:*
   - Revision history says *lewat Hermes* on Hermes' revisions.
   - While the active revision is Hermes', the Draft workspace shows one line: *Draf ini ditulis Hermes atas nama {nama}. Periksa sebelum menandai siap posting; setelah Anda menyimpan, Hermes tidak mengubahnya lagi.*
   - No new button. The person's normal editor and Ready action stay as they are.

ADR-0019 §4 (the new read tool) and §5 (the hand-off rule and the version) are amended to match before code lands.

## What we add

### Database

- `content_revisions.content_agent_run_id`: a nullable FK to `content_agent_runs`. It is set only on revisions Hermes wrote, and their author is the token's person, as in 3a.

### Domain

- `Hermes\Support\HermesDraftPolicy`:
  - `writable(ContentItem): ?string` returns null, or the refusal reason (`ITEM_NOT_FROM_HERMES`, `ITEM_NOT_DRAFT`, or `ITEM_TAKEN_OVER`) by the rules in decisions 1 and 4.
  - `version(ContentRevision): string`.
- `Hermes\Actions\SubmitRevisionDraft(ContentAgentRun, ContentBrand, User actor, ContentItem, string revisionVersion, array fields, ?string note)`:
  1. Lock the item (`ContentItemLock`) and apply `writable`.
  2. Compare `revision_version`.
  3. `RevisionCopier::copy` the active revision with the given fields, `content_agent_run_id`, and the actor as author, then make it active.
  4. Run the rule check on the new revision, and audit `hermes_revision.submitted` (fields changed, never their text).
  - It never calls `SaveContentRevision`, `MarkContentReady`, or anything that changes `status`.
- `Hermes\Tools\ReadItemDraft` for `get_item_draft`.
- The shared field rules move from `SaveContentRevisionRequest` to one static place both requests use (for example `ContentRevisionRules::fields()`), so a person and Hermes always meet the same limits.

### HTTP

- `POST /api/internal/content/tools/get_item_draft` (`content:read`): `brand_code`, `item_id`, and optional `agent_run_id`.
- `POST /api/internal/content/tools/submit_revision_draft` (`content:draft,write`):
  - Body: `brand_code`, `agent_run_id`, `item_id`, `revision_version`, `fields` (at least one), and `note` (at most 500).
  - Needs an `Idempotency-Key`.
  - Returns the new revision's number, `revision_version`, and the rule findings (errors and warnings). Errors do not block a draft, as for a person; they block Ready, which only a person can mark.
- New error codes: `ITEM_NOT_FROM_HERMES`, `ITEM_NOT_DRAFT`, `ITEM_TAKEN_OVER`, and `REVISION_STALE` (all 409).

### UI

- `ContentPresenter` adds `writtenByHermes` to revisions, and `ContentRevisionHistory` adds *lewat Hermes*.
- The Draft workspace shows the one-line notice from decision 4 while the active revision is Hermes'.
- `docs/design.md` describes both.

## Tests

- **Hand-off:**
  - Writable right after acceptance, and after one Hermes draft.
  - Refused (409 `ITEM_TAKEN_OVER`) after a person edits revision 1 in place, after a person saves a new revision, after a person's own AI generation, and after a person edits Hermes' draft in place.
  - Once refused, it stays refused.
- **Status:**
  - A Ready item is 409 `ITEM_NOT_DRAFT`, and its status and `ready_revision_id` are unchanged.
  - A Published or Archived item is the same.
  - An item a person created by hand is 409 `ITEM_NOT_FROM_HERMES`.
- **Version:** an old `revision_version` is 409 `REVISION_STALE` and writes nothing. The new response's version is accepted on the next write.
- **Write:** N+1 holds the new fields and copies the rest. N is unchanged, and the image row is copied, not moved. Fields over a person's limit, or more than the hashtag cap, are 422. The author is the token's person, and `content_agent_run_id` is set.
- **Idempotency:** the same key replays the same revision, and the same key with another body is 422.
- **Read:** `get_item_draft` refuses an item of another brand (404) or one not from Hermes (409), and its `writable` matches the write's own decision.
- **Architecture:** `SubmitRevisionDraft` may use `RevisionCopier` and `ContentItemLock`, and nothing in `App\Domain\Content\Actions`. `SaveContentRevision`, `MarkContentReady`, and `ReturnContentToDraft` stay unreachable from every Hermes class.
- **E2E:** accept a demo entry, let the seeder's Hermes write a draft, and check that the item page shows the notice and *lewat Hermes*. Saving as the person removes the notice. Plus axe and phone-width checks.

## Sequence of work

1. ~~Owner answers [Decisions needed](#decisions-needed); amend ADR-0019 §4 and §5.~~ Done 2026-11-28.
2. Shared field rules (a pure refactor: person tests stay green).
3. Migration, `HermesDraftPolicy`, and their unit-level feature tests.
4. `get_item_draft`, plus the `from_hermes` and `writable_by_hermes` flags on `get_recent_content`.
5. `submit_revision_draft` with idempotency and the new error codes.
6. UI label and notice, design doc, and e2e.
7. Docs: API README, data dictionary, runbook, and this plan marked Implemented. One PR, after #14.

## Risk and boundary checks

- **No overwrite, ever.** Hermes writes only N+1, only before any person wrote, and only on a version it has seen. A person never loses words to Hermes.
- **No status change.** No Hermes path reaches a status action or `SaveContentRevision`, and the architecture test fails the build otherwise.
- **Same rules as a person.** The field limits come from one shared place, and the rule check runs on every Hermes draft.
- **Accountability.** Every Hermes revision names its person and its agent run, and is audited without its text.
- **Still default-off.** With the flag off, both new routes are a 404.

## Definition of done

- All checks green, including e2e.
- Locally, Hermes writes two drafts on an accepted item, then the person edits and saves. Hermes' next write gets 409 `ITEM_TAKEN_OVER`, and the person's text is intact.
- ADR-0019 amended; API README, data dictionary, design doc, and runbook updated in the same PR.

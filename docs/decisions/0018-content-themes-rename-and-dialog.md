# ADR-0018: Rename pillars to themes and drop the target share

- Status: Proposed
- Date: 2026-11-15
- Decision owners: Prasetya Group (owner, 2026-11-15)
- Related: [ADR-0017](0017-simplified-content-studio-surfaces.md) (amended), [ADR-0011](0011-content-studio-authority-boundary.md), [ADR-0012](0012-simplified-content-studio-workflow.md), [ADR-0013](0013-status-driven-content-detail-workspace.md)

## Context

ADR-0017 kept "pillars" as labels and removed pillar management from the UI. Two problems survived that decision.

**The word does not carry its meaning.** An operator reading *Pilar* must already know the concept. In real use the majority of items carry no pillar at all — two of three local items had none — which suggests the label is skipped rather than understood.

**The target share promises analysis that never happens.** `content_pillars.target_share` stores 40/25/20/15, and the calendar's *Komposisi pilar minggu ini* draws a target marker against it. But no surface lets anyone change the number: it comes only from the seeder and `resources/content-brands/prasetya-webworks.json`. A number nobody can set, guarding a target nobody enforces, reads as a promise the product does not keep.

Separately, the editing capability already exists and is simply unused. `routes/web.php` registers `pillars.store` and `pillars.update`, `SavePillar` validates ownership, duplicates, and the 100% ceiling, and `routes.ts` exposes `contentPillars()` and `contentPillar()`. No Vue file references any of them.

## Decision

1. **The user-facing word becomes *Tema*.** *Topik* was rejected because `content_items.topic` already exists and is sent to the copy prompt as its own key; two different things must not share a name.
2. **The target share is removed**, from the UI, the payload, and the validation, not merely hidden. Themes become labels, which is what ADR-0017 intended them to be.
3. **A small *Atur tema* dialog replaces pillar management**, opened from the calendar near the weekly composition. It edits name, description, and active flag only. It is not a master-data page, adds no sidebar entry, and no new permission.
4. **The rename reaches the schema.** `content_pillars` becomes `content_themes`, `content_items.content_pillar_id` becomes `content_theme_id`, and the table, model, action, request, routes, relations, audit events, and tests follow.

## Consequences

- The 40/25/20/15 numbers are dropped and cannot be recovered from the database after the migration. They remain in `resources/content-brands/prasetya-webworks.json`, and the importer must skip the key rather than fail.
- `SavePillar` loses a parameter and its 100% ceiling query. The duplicate-name and cross-brand guards stay.
- *Komposisi tema* becomes a distribution report: counts and percentages, no target marker. It answers "what did we publish" rather than "did we hit a plan". That is the intended meaning of a label.
- Item descriptions still flow into the copy prompt, now under the key `tema`, which is the main reason the dialog keeps a description field.
- The rename touches about 26 backend files, 10 frontend files, and 10 test files that mention pillars. It is mechanical but wide, so it lands in separate commits per layer.
- ADR-0017's line *"There is no pillar management page"* still holds: there is still no page, only a dialog.

## Alternatives considered

- **Keep the word, add target editing.** Adds a field nothing enforces and keeps the misleading marker. Rejected.
- **Use *Topik*.** Collides with the existing topic field and makes the AI prompt ambiguous. Rejected.
- **Keep the target share and add a KPI loop.** A larger product decision than a rename; nothing in current use asks for it. Deferred.
- **Delete themes entirely.** Touches the AI prompt, filters, table columns, and insights for little code saved. Rejected.

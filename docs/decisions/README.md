# Architecture Decision Records

ADRs capture consequential technical decisions, their context, alternatives, and trade-offs. They are immutable after acceptance except for spelling or link corrections; a new ADR supersedes an old decision.

## Naming

Use `NNNN-short-title.md`, for example `0002-api-error-envelope.md`.

## Statuses

- Proposed
- Accepted
- Rejected
- Superseded by ADR-NNNN
- Deprecated

## Template

```markdown
# ADR-NNNN: Decision title

- Status: Proposed
- Date: YYYY-MM-DD
- Decision owners: Name or team
- Related: Links

## Context

What problem or constraint requires a decision?

## Decision

What is being chosen?

## Alternatives considered

What credible options were evaluated?

## Consequences

What becomes easier, harder, required, or intentionally deferred?

## Validation

How will the decision be verified in implementation and operation?
```

## Index

| ADR | Decision | Status |
|---|---|---|
| [0001](0001-modular-monolith.md) | Use a Laravel modular monolith with Vue/Inertia | Proposed |
| [0002](0002-mvp-payment-monitoring-scope.md) | First release is a payment monitoring back office | Proposed |
| [0003](0003-accessible-colour-tokens.md) | Derived colour tokens for WCAG AA and chart separation | Proposed |
| [0004](0004-doku-checkout-contract.md) | How the platform applied the DOKU Checkout contract | Superseded by ADR-0007 |
| [0005](0005-laravel-skeleton-and-tooling.md) | Plain Laravel skeleton with explicit tooling | Proposed |
| [0006](0006-money-identifiers-idempotency.md) | Integer rupiah, public ULIDs, and reference-based idempotency | Proposed |
| [0007](0007-duitku-gateway.md) | Use Duitku Pop as the only payment gateway | Proposed |
| [0008](0008-satamu-payment-activation.md) | Activate Satamu on the shared order and payment core | Proposed |
| [0009](0009-single-access-users-username-login.md) | One access level, back-office user management, and username login | Proposed |
| [0010](0010-consolidated-transaction-workspace.md) | Consolidate operational payment screens into the transaction workspace | Proposed |
| [0011](0011-content-studio-authority-boundary.md) | Content Studio, with AI providers and Hermes as untrusted draft producers | Proposed |
| [0012](0012-simplified-content-studio-workflow.md) | Simplify Content Studio to a creator-owned workflow without formal approval | Accepted, implementation in progress |
| [0013](0013-status-driven-content-detail-workspace.md) | Make the content detail workspace status-driven | Accepted, implemented (awaiting review) |
| [0014](0014-back-office-redesign.md) | Redesign the back office on the Prasetya Webworks identity | Proposed |
| [0015](0015-account-password-page.md) | A personal account page for the password; names change only in Pengguna | Accepted |
| [0016](0016-simplified-transaction-workspace.md) | Simplify the transaction workspace to two views, four review queues, and a single-page detail | Accepted |
| [0017](0017-simplified-content-studio-surfaces.md) | Simplify Content Studio to a calendar, one brand document, and a lean editor | Accepted |
| [0018](0018-content-themes-rename-and-dialog.md) | Rename pillars to themes, drop the target share, and edit themes in a small dialog | Proposed |
| [0019](0019-hermes-internal-tool-api.md) | Hermes reaches Content Studio through an internal, least-privilege tool API | Accepted (phase 1) |
| [0020](0020-platform-on-vps.md) | Prasetya Platform and the static sites run on a VPS; Hermes stays on the owner's Mac | Accepted |
| [0021](0021-hermes-on-telegram.md) | Hermes answers the owner on Telegram, through a private, always-on route | Accepted |
| [0022](0022-post-images-ai-background-brand-template.md) | Post images are an AI background inside a brand template, rendered on the server | Accepted |
| [0023](0023-hermes-stock-analysis-tools.md) | Hermes reads Prasetya Invest stock analysis through a read-only adapter | Accepted |

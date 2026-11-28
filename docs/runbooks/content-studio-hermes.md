# Content Studio and Hermes runtime

| Field | Value |
|---|---|
| Status | Draft: principles only. Nothing is installed. |
| Decision | [ADR-0011](../decisions/0011-content-studio-authority-boundary.md) |

Content Studio works without any AI service. This runbook will hold the steps to run Hermes, the AI Content Strategist, once phase 5 starts. Exact image names, versions, and commands will be taken from Hermes' own documentation at that time and tested before they are written here.

## Rules that already apply

- Nothing is installed (Docker Desktop, Hermes, global tools), no provider key is created, and no server is changed without the owner's explicit approval.
- **Local (macOS):** Docker Desktop as the engine, operated with the Docker CLI and Compose. Data lives in a volume or a directory outside the repository (for example `~/.hermes`). Setup is interactive: no key in a command line, `compose.yaml`, or this repository. Start without a permanent schedule and without risky tools. Development keys and dummy data only.
- **Staging and production:** Docker Engine, CLI, and Compose plugin on a host that is not the cPanel server (which has no Docker). The host is an open decision.
  - A pinned, tested image version or digest; never a floating `latest`.
  - Only Hermes' data volume is mounted: never Laravel's source, `.env`, logs, backups, SSH keys, or the Docker socket.
  - Non-root, `no-new-privileges`, resource limits, restart policy, health check, and log rotation.
  - The gateway or dashboard is not reachable from the internet.
  - Egress is limited to the AI provider, the research provider, and Content Studio's internal endpoint.
  - Its secrets are separate from Laravel's, with the least permissions.
- **Fallback:** to stop Hermes, stop the container and revoke its service token. Content Studio keeps working manually. Keep the volume for investigation until a retention decision allows deleting it.

## Laravel side: ready for the local pilot (ADR-0019 phases 1–3a)

Agent runs, the eight read tools, and the two draft-only writes exist ([`../api/README.md`](../api/README.md#internal-hermes-tools-not-public)); Hermes itself is still not installed. To let a local Hermes read one brand and propose a week:

1. In the local `.env` only: `CONTENT_HERMES_ENABLED=true` (optionally `CONTENT_HERMES_MAX_TOOL_CALLS`, default 60, and `CONTENT_HERMES_MAX_RUN_MINUTES`, default 30), then `php artisan config:clear`.
2. `php artisan hermes:token hermes-local-macos --abilities=content:read,content:research,content:plan,content:draft --actor=<your username>`. Write abilities need `--actor`: everything Hermes writes is recorded as that person, and deactivating them stops Hermes' writes. Paste the printed token into Hermes' secret store at once; it is shown only this time.
3. Hermes opens a run: `POST http://host.docker.internal:8000/api/internal/content/agent-runs` with `Authorization: Bearer <token>`, an `Idempotency-Key` header, and `{"brand_code": "WEBWORKS", "objective": "…"}`.
4. It calls the tools under `/api/internal/content/tools/` with `brand_code` and the `agent_run_id`, then closes the run with `complete_agent_run`. Writes (`submit_research`, `submit_weekly_plan_draft`, `submit_revision_draft`) also need an `Idempotency-Key`. Hermes drafts copy on an accepted item with `get_item_draft` then `submit_revision_draft`, until you save on it.
5. Review the proposal in Content Studio → Kalender → **Usulan Hermes**: **Jadikan draft** creates a Draft as you, **Tolak** creates nothing.
6. Watch runs with `php artisan hermes:runs`. Stop one with `php artisan hermes:runs --cancel=<agent_run_id>`, stop the token with `php artisan hermes:token --revoke=<public id>` (the part before the dot), or stop everything by setting the flag back to `false`.

## To be written in phase 5

Install and first run (local), VPS setup, backup and restore of the volume, credential rotation, image upgrade and rollback, provider outage, and budget incident.

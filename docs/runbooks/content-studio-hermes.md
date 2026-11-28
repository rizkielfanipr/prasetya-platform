# Content Studio and Hermes runtime

| Field | Value |
|---|---|
| Status | Laravel side done (phases 1–3b). Phase 4 repo pieces ready; nothing is installed yet. |
| Decision | [ADR-0011](../decisions/0011-content-studio-authority-boundary.md), [ADR-0019](../decisions/0019-hermes-internal-tool-api.md), [phase 4 plan](../hermes-phase-4-plan.md) |

Content Studio works without any AI service. This runbook holds the steps to run Hermes Agent (Nous Research), the AI Content Strategist. Image names and commands come from [Hermes' own documentation](https://hermes-agent.nousresearch.com/docs/user-guide/docker); anything marked **verify** is confirmed in the phase 4 spike before it is relied on.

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

## Laravel side: ready for the local pilot (ADR-0019 phases 1–3b)

Agent runs, the eight read tools, and the two draft-only writes exist ([`../api/README.md`](../api/README.md#internal-hermes-tools-not-public)); Hermes itself is still not installed. To let a local Hermes read one brand and propose a week:

1. In the local `.env` only: `CONTENT_HERMES_ENABLED=true` (optionally `CONTENT_HERMES_MAX_TOOL_CALLS`, default 60, and `CONTENT_HERMES_MAX_RUN_MINUTES`, default 30), then `php artisan config:clear`.
2. `php artisan hermes:token hermes-local-macos --abilities=content:read,content:research,content:plan,content:draft --actor=<your username>`. Write abilities need `--actor`: everything Hermes writes is recorded as that person, and deactivating them stops Hermes' writes. Paste the printed token into Hermes' secret store at once; it is shown only this time.
3. Hermes opens a run: `POST http://host.docker.internal:8000/api/internal/content/agent-runs` with `Authorization: Bearer <token>`, an `Idempotency-Key` header, and `{"brand_code": "WEBWORKS", "objective": "…"}`.
4. It calls the tools under `/api/internal/content/tools/` with `brand_code` and the `agent_run_id`, then closes the run with `complete_agent_run`. Writes (`submit_research`, `submit_weekly_plan_draft`, `submit_revision_draft`) also need an `Idempotency-Key`. Hermes drafts copy on an accepted item with `get_item_draft` then `submit_revision_draft`, until you save on it.
5. Review the proposal in Content Studio → Kalender → **Usulan Hermes**: **Jadikan draft** creates a Draft as you, **Tolak** creates nothing.
6. Watch runs with `php artisan hermes:runs`. Stop one with `php artisan hermes:runs --cancel=<agent_run_id>`, stop the token with `php artisan hermes:token --revoke=<public id>` (the part before the dot), or stop everything by setting the flag back to `false`.

## Phase 4: local pilot (not run yet)

Everything Hermes needs lives in [`deploy/hermes/`](../../deploy/hermes/):

- `compose.yaml`: Hermes and the egress proxy. No port is published, and there are no secrets.
- `bridge/content_studio_mcp.py`: the MCP stdio adapter to the Content Studio tools. Its tests run in CI.
- `egress/`: the Squid allowlist.
- `config.example.yaml`: the template for `~/.hermes/config.yaml`.
- `skills/content-strategist/`: the working method.

**Each install step needs the owner's explicit yes, given just before it runs.**

### 1. Install and pin (approval required)

1. Install Docker Desktop, then check `docker --version` and `docker compose version`.
2. Pull a versioned Hermes tag (`nousresearch/hermes-agent:X.Y.Z`, never `latest`) and a Squid tag (`ubuntu/squid`, **verify**). Then read their digests with `docker image inspect --format '{{index .RepoDigests 0}}' <image>`.
3. Write `HERMES_IMAGE=nousresearch/hermes-agent:X.Y.Z@sha256:…` and `EGRESS_IMAGE=…@sha256:…` into `deploy/hermes/.env` (git-ignored), and record both here:

| Image | Pinned reference | Pulled on |
|---|---|---|
| Hermes | _not pulled yet_ | |
| Egress proxy | _not pulled yet_ | |

### 2. Spike: verify before relying on anything

Use no Content Studio token yet. Record each result here and fix `deploy/hermes/` when one differs:

- [ ] The container runs as a non-root user. Record its UID.
- [ ] The entrypoint works with `cap_drop: [ALL]`; otherwise add back only the capability it names.
- [ ] `hermes tools list` gives the exact toolset names. Update `agent.disabled_toolsets` so only web search and the Content Studio tools remain.
- [ ] `python3` exists in the image, and `/reload-mcp` lists the 14 `mcp_content_studio_*` tools.
- [ ] Traffic leaves only through the proxy: an allowlisted host works, and any other host fails.
- [ ] `host.docker.internal:8000` reaches `php artisan serve` bound to `127.0.0.1`. If not, document the narrowest alternative, and never bind to all interfaces without a firewall.
- [ ] The skill folder format is accepted from `~/.hermes/skills/`.

### 3. Keys and token (the owner types them)

1. `docker compose -f deploy/hermes/compose.yaml run --rm hermes setup`. The owner types a **new** model key, separate from `CONTENT_TEXT_API_KEY` and capped at the provider, and a Tavily key. Then keep only that provider's domain in `egress/allowlist.txt`.
2. Copy `config.example.yaml` to `~/.hermes/config.yaml`, then `chmod 600 ~/.hermes/config.yaml ~/.hermes/.env`, and copy the skill folder to `~/.hermes/skills/`.
3. In the local `.env` only: `CONTENT_HERMES_ENABLED=true`, then `php artisan config:clear` and `php artisan serve`.
4. Run `php artisan hermes:token hermes-local-macos --abilities=content:read,content:research,content:plan,content:draft --actor=<owner username>` and paste the token into `CONTENT_STUDIO_TOKEN` in `~/.hermes/config.yaml`.

### 4. One pilot session

Start it with `docker compose -f deploy/hermes/compose.yaml run --rm hermes chat`, and ask for next week's plan for WEBWORKS following the content-strategist skill. Review the proposal in Kalender → **Usulan Hermes**, accept a few entries, and let Hermes draft their copy. Then save one draft yourself and confirm that Hermes' next write on it gets `ITEM_TAKEN_OVER`.

Log it:

| Date | Run id | Tool calls (`hermes:runs`) | Wall time | Spend (provider dashboard) | Refusal codes seen | Entries proposed / accepted | Quality notes |
|---|---|---|---|---|---|---|---|
| | | | | | | | |

**Go / no-go for phase 5:** _to be written after the pilot._

### Stop

Any one of these stops Hermes, and Content Studio keeps working by hand:

- `docker compose -f deploy/hermes/compose.yaml down`;
- `php artisan hermes:token --revoke=<public id>`;
- `CONTENT_HERMES_ENABLED=false`.

Keep `~/.hermes` until it has been reviewed.

## To be written in phase 5

Install and first run (local), VPS setup, backup and restore of the volume, credential rotation, image upgrade and rollback, provider outage, and budget incident.

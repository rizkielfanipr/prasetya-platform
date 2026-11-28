# Hermes integration — Phase 4 plan: local runtime and shadow-mode pilot

- Status: Repo pieces (step 2), installs (step 3), and the spike (step 4) are done. Next: the owner creates the keys and runs setup (step 5), then the pilot.
- Date: 2026-11-28

> **Step 2 as built** (differs from the plan below):
>
> - The adapter exposes **14** tools: `start_agent_run`, the nine reads including 3b's `get_item_draft`, the three writes, and `complete_agent_run`.
> - Run-scoped writes key `Idempotency-Key` on the agent run, the tool, and the arguments. `start_agent_run`, which has no run yet, is keyed per adapter process, so a retry in one session replays while a new session starts a new run.
> - The images are read from `HERMES_IMAGE` and `EGRESS_IMAGE` (set in the git-ignored `deploy/hermes/.env`), and Compose refuses to start until both are pinned.
> - The proxy is Squid (`ubuntu/squid`, to verify), with caching off and query strings stripped from its log.
> - A Pest contract test keeps the adapter's tool paths equal to the `api/internal/content/*` routes, and its `Idempotency-Key` set equal to the routes that require one.
> - The pilot runs with `compose run --rm hermes chat`, never as a gateway, so no port is published.
>
> **Spike as found** (2026-11-28, v0.23.5; details in the runbook):
>
> - The image must boot as root under s6-overlay, so `cap_drop: [ALL]` gets back exactly `CHOWN, SETUID, SETGID, FOWNER, KILL`, with `HERMES_UID`/`HERMES_GID` mapping its user to the Mac user.
> - Many toolsets are on by default, including `terminal`, `file`, `code_execution`, `browser`, and `computer_use`. The config now disables all but `web`, `skills`, `todo`, and `clarify`.
> - The adapter, the egress allowlist, the route to Laravel bound to `127.0.0.1`, and the skill all work as planned.
>
> **First pilot attempt** (2026-11-28):
>
> - `hermes chat` always starts a local gateway on a Unix socket in `/opt/data`, and on the `~/.hermes` bind mount the socket showed mode 0755, so Hermes refused it.
> - Hermes data therefore moved to the `hermes-data` Docker volume, which also needs `DAC_READ_SEARCH` so root can enter the private `/opt/data`.
> - The Content Studio token moved out of `config.yaml` into a Compose secret (`~/.hermes-secrets/content_studio_token`), which the adapter reads through `CONTENT_STUDIO_TOKEN_FILE`.
- Depends on: [ADR-0019](decisions/0019-hermes-internal-tool-api.md) (phases 1–3b in #11, #13, #14, #15), [`runbooks/content-studio-hermes.md`](runbooks/content-studio-hermes.md)
- Related: [`content-studio-ai-planning-plan.md`](content-studio-ai-planning-plan.md) (Standar runtime Hermes, Fase 5), [`content-studio-ai-implementation-prompt.md`](content-studio-ai-implementation-prompt.md) §13

> Phase 4 runs the real Hermes Agent on the owner's Mac, in a container, against the local Laravel, by hand, in **shadow mode**: everything it produces is a proposal or a draft a person reviews, exactly as phases 1–3b built it. Nothing is installed, no key is created, and no image is pulled without the owner's explicit approval (implementation prompt, rule 10). Production is phase 5.

## Goal and exit

The goal is that a hand-started Hermes session for Prasetya Webworks:

1. opens an agent run;
2. reads the brand's context;
3. researches with its own search key;
4. submits research and one weekly proposal;
5. after a person accepts entries in Kalender, drafts their copy;
6. closes the run.

**Exit**, from the planning plan: Hermes produces one week of drafts with sources and reasons, within the provider's spending cap, and without any forbidden capability. A person still marks Ready and records the post. The pilot ends with a go/no-go note for phase 5.

## What Hermes is, from its own documentation

All facts below come from the official Hermes Agent docs (Nous Research). Items marked **verify** were not in the verbatim docs and are checked in the spike (step 4) before anything relies on them.

- **Image.** `nousresearch/hermes-agent`. Tags are `latest` and `stable` (release-gated), `main` (development builds), and `X.Y.Z` (versioned). The docs: "Use a digest for an exact deployment pin." ([Docker](https://hermes-agent.nousresearch.com/docs/user-guide/docker))
- **State.** The host's `~/.hermes` is mounted at `/opt/data`, the single source of truth (`.env`, `config.yaml`, `SOUL.md`, `sessions/`, `memories/`, `skills/`). `docker run -it --rm -v ~/.hermes:/opt/data nousresearch/hermes-agent setup` runs the setup wizard, which writes keys to `~/.hermes/.env`. Never run two gateway containers on one data directory.
- **Ports.** `8642` is the gateway API and health endpoint, `9119` the dashboard (`HERMES_DASHBOARD=1`), and `9120` the webapp. The pilot publishes **none** of them.
- **User.** It runs as a non-root `hermes` user. UID 10000 and `HERMES_UID`/`HERMES_GID` come from the docs' extracted summary only (**verify**).
- **Custom tools are MCP.** `config.yaml` → `mcp_servers.<name>` takes either a stdio server (`command`, `args`, `env`, `cwd`) or a remote one (`url`, `headers`). `tools.include`/`tools.exclude` filter tools, and `prompts: false`/`resources: false` turn off the extras. Tools appear as `mcp_<server>_<tool>`. `/reload-mcp` reloads, and stdio servers get a filtered environment, so credentials go in their `env` block. ([MCP](https://hermes-agent.nousresearch.com/docs/user-guide/features/mcp))
- **Built-in tools.** `agent.disabled_toolsets` lists toolsets to remove, and `hermes tools list` shows their names (**verify**: the docs show only `memory` and `web` as examples). ([Configuration](https://hermes-agent.nousresearch.com/docs/user-guide/configuration/))
- **Web search.** `web.backend` accepts `tavily` among others, with `TAVILY_API_KEY` in `.env`. Model: `model.provider`, `model.default`, `model.base_url`, or the `hermes model` command.
- **One-shot runs.** `hermes chat -q "…"` exists (and a run budget flag, **verify**). Unattended sessions have `tool_loop_guardrails.non_interactive_hard_stop_enabled: true` by default.

## Decisions needed

Each has a recommendation.

1. **How Hermes reaches the Content Studio tools.** Hermes only takes custom tools over MCP, while ADR-0019 §1 chose JSON over HTTP and rejected an MCP server *inside Laravel*.
   - *(a) Recommended:* a small **MCP stdio adapter that runs with Hermes**. It is one Python file using the standard library only, kept in this repo under `deploy/hermes/bridge/` and mounted read-only into the container. It exposes a fixed list of tools that mirror the Laravel tools one to one, and turns each call into the existing `POST /api/internal/content/...` with the bearer token. Laravel stays exactly as built, and the adapter adds no authority: every rule is still enforced server-side.
   - *(b)* A remote MCP endpoint served by Laravel: this is the option ADR-0019 rejected.
   - *(c)* Hermes skills calling `curl`: this needs Hermes' terminal tool, which the implementation prompt forbids (no unrestricted shell).
2. **Idempotency keys in the adapter.** *Recommended:* the adapter derives `Idempotency-Key` from `agent_run_id`, the tool, and a hash of the arguments. A model retrying the same call then replays instead of writing twice. A deliberately different call gets a different key.
3. **Egress control on the Mac.** Docker Desktop has no per-domain egress rule.
   - *Recommended:* Hermes sits on an `internal: true` Compose network with no route out. A small allowlisting proxy (for example Squid or tinyproxy, pinned) is its only exit, through `HTTP(S)_PROXY`. Allowed destinations: the model provider, Tavily, and `host.docker.internal:8000`. Anything else fails closed. Whether Hermes and its HTTP clients honour the proxy is checked in the spike.
   - *Alternative:* no proxy for the local pilot, relying on disabled toolsets alone. This is simpler, but not enforced.
4. **Which built-in Hermes tools stay.**
   - *Recommended:* only **web search** (Tavily, ADR-0019 §4a), plus the Content Studio adapter.
   - Disable terminal/shell, file, code execution, browser, and messaging. Disable **memory** too: Laravel is the source of truth, and brand facts must come from the tools, not from what Hermes remembers.
   - The exact toolset names are taken from `hermes tools list` in the spike and written into the runbook.
5. **Model provider and keys for Hermes.**
   - *Recommended:* a **separate** key, not Laravel's `CONTENT_TEXT_API_KEY`, with a spending cap set at the provider, consistent with the no-cost-limit decision.
   - The owner picks the provider and model in the setup wizard and types the keys themselves. Keys go only into `~/.hermes/.env` and `~/.hermes/config.yaml` (mode 600), never into this repo, a command line, or `compose.yaml`.
   - Tavily gets its own key the same way.
6. **Approval to install.** Docker Desktop, pulling the pinned image, the proxy image, and the two provider keys each need the owner's explicit yes. *Recommended:* approve them together for the spike, and decide again before the pilot run.

ADR-0019 §1 (the adapter) and §7 (egress, ports, toolsets) are amended to match before anything lands.

## What we add to the repo

Everything here can be written and reviewed **without installing anything**:

- **`deploy/hermes/compose.yaml`**:
  - One `hermes` service with `image: nousresearch/hermes-agent:X.Y.Z@sha256:…` (pinned after the first approved pull) and `~/.hermes:/opt/data`. The adapter is mounted read-only at `/opt/bridge`.
  - No `ports:`, `security_opt: [no-new-privileges:true]`, `cap_drop: [ALL]`, memory and CPU limits, and log rotation. No Docker socket, no Laravel path, and no `.env` of Laravel.
  - The `internal` network only, plus the `egress` proxy service on both networks, and the proxy's allowlist file.
  - No secrets anywhere in the file.
- **`deploy/hermes/bridge/content_studio_mcp.py`**, the stdio MCP adapter:
  - It speaks `initialize`, `tools/list`, and `tools/call`, and lists exactly the Laravel tools: `start_agent_run`, the nine reads, the three writes, and `complete_agent_run`.
  - Each tool carries a JSON schema copied from the API README. It reads `CONTENT_STUDIO_URL` and `CONTENT_STUDIO_TOKEN` from its `env` block, sets the bearer and the derived `Idempotency-Key`, and returns Laravel's JSON as the tool result.
  - On a 4xx it returns the error code and message, so the model sees `ITEM_TAKEN_OVER` and similar codes in words. It logs nothing that contains the token.
  - It comes with `deploy/hermes/bridge/test_content_studio_mcp.py` (standard library `unittest`, with a fake HTTP server) and a CI step to run it.
- **`deploy/hermes/config.example.yaml`**: the `mcp_servers.content_studio` entry with `tools.include` limited to the adapter's tools and `prompts`/`resources` off, `web.backend: tavily`, and `agent.disabled_toolsets`. Placeholders replace every secret. It is copied by hand to `~/.hermes/config.yaml`.
- **`deploy/hermes/skills/content-strategist/SKILL.md`**: the working method in plain words:
  - Always open a run first.
  - Read the brand profile, rules, campaigns, facts, constraints, and similar topics before proposing.
  - Cite sources.
  - Never state a price or claim that is not an approved fact.
  - Draft copy only on items marked `writable_by_hermes`.
  - Close the run with a short outcome.
  - It is a guide for the model. The server enforces the rules either way.
- **Runbook:** a "Phase 4: local pilot" section with the exact commands after the spike, the verified toolset names, the pinned digest, how to stop everything, and a pilot log template.

## Sequence of work

1. ~~Owner answers [Decisions needed](#decisions-needed); amend ADR-0019 §1 and §7.~~ Done 2026-11-28.
2. Write the repo pieces above, with the adapter's tests in CI. One PR, with nothing installed.
3. **Owner approves the installs.** Install Docker Desktop, then pull the chosen `X.Y.Z` tag and record its digest in `compose.yaml` and the runbook.
4. **Spike**, with no Content Studio token yet. Verify:
   - the non-root UID;
   - the toolset names;
   - that the adapter starts as a stdio MCP server from `/opt/bridge`, with no extra package;
   - that traffic goes only through the proxy, and a non-allowed host fails;
   - that `host.docker.internal:8000` reaches `php artisan serve` bound to `127.0.0.1` (otherwise document the narrowest alternative; never bind to all interfaces without a firewall).
   Correct the plan and runbook with what is found.
5. The owner runs the setup wizard and types the model and Tavily keys. Then `CONTENT_HERMES_ENABLED=true` in the local `.env`, and `php artisan hermes:token hermes-local-macos --abilities=content:read,content:research,content:plan,content:draft --actor=<owner>`, with the token pasted into `~/.hermes/config.yaml` (mode 600).
6. **Pilot**, by hand, for next week's plan, through steps 1–6 of the [goal](#goal-and-exit). Log tool calls (`hermes:runs`), wall time, spend from the provider dashboard, every refusal code, and the owner's notes on quality.
7. Go/no-go note in the runbook. Then revoke or keep the token, and turn the flag off again until the next session.

## Risk and boundary checks

- **The adapter adds no authority.** Every rule (abilities, the run limit, draft-only writes, the hand-off, brand isolation) stays server-side and already has tests. A compromised adapter could do only what the token allows.
- **Prompt injection from the web** can at worst produce bad proposals or drafts. Those are validated like a person's input and wait for a person; no tool can approve, publish, or change brand data.
- **Container isolation:** no ports, no socket, no Laravel files, non-root, dropped capabilities, and egress only through the allowlist.
- **Secrets** live only in `~/.hermes`, typed by the owner, with file mode 600, and never in this repo, a command line, Compose, or Laravel's `.env`. The Content Studio token is revocable at once with `hermes:token --revoke`.
- **Stopping:** `docker compose down`, revoke the token, or set `CONTENT_HERMES_ENABLED=false`. Each alone stops Hermes, and Content Studio keeps working by hand.
- **Unverified facts** from the docs are gated by the spike; nothing in the runbook is written as fact before it is seen working.

## Definition of done

- The repo pieces are merged with the adapter's tests green, and ADR-0019 is amended.
- The spike results, pinned digest, and toolset names are recorded in the runbook.
- One pilot run is completed and logged, with the go/no-go note written. With the flag off and the container down, Content Studio behaves exactly as before.

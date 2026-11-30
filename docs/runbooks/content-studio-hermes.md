# Content Studio and Hermes runtime

| Field | Value |
|---|---|
| Status | Laravel side done (phases 1–3b). Phase 4 repo pieces ready; nothing is installed yet. |
| Decision | [ADR-0011](../decisions/0011-content-studio-authority-boundary.md), [ADR-0019](../decisions/0019-hermes-internal-tool-api.md), [phase 4 plan](../hermes-phase-4-plan.md) |

Content Studio works without any AI service. This runbook holds the steps to run Hermes Agent (Nous Research), the AI Content Strategist. Image names and commands come from [Hermes' own documentation](https://hermes-agent.nousresearch.com/docs/user-guide/docker); anything marked **verify** is confirmed in the phase 4 spike before it is relied on.

## Rules that already apply

- Nothing is installed (Docker Desktop, Hermes, global tools), no provider key is created, and no server is changed without the owner's explicit approval.
- **Local (macOS):** Docker Desktop as the engine, operated with the Docker CLI and Compose. Data lives in a volume or a directory outside the repository (for example `~/.hermes`). Setup is interactive: no key in a command line, `compose.yaml`, or this repository. Start without a permanent schedule and without risky tools. Development keys and dummy data only.
- **Staging and production:** Hermes stays on the owner's Mac; it never runs on the platform VPS ([ADR-0020](../decisions/0020-platform-on-vps.md)). If it moves, it is to its own host with Docker Engine, CLI, and Compose plugin.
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
- `config.example.yaml`: the template for Hermes' `config.yaml`, which lives in the `hermes-data` Docker volume (see step 3).
- `skills/content-strategist/`: the working method.

**Each install step needs the owner's explicit yes, given just before it runs.**

### 1. Install and pin (approval required)

1. Install Docker Desktop, then check `docker --version` and `docker compose version`.
2. Pull a versioned Hermes tag (`nousresearch/hermes-agent:vX.Y.Z`, never `latest`, `canary`, `rc`, or `-desktop`) and a Squid tag (`ubuntu/squid`, **verify**). Then read their digests with `docker image inspect --format '{{index .RepoDigests 0}}' <image>`.
3. Write `HERMES_IMAGE=nousresearch/hermes-agent:X.Y.Z@sha256:…` and `EGRESS_IMAGE=…@sha256:…` into `deploy/hermes/.env` (git-ignored), and record both here:

| Image | Pinned reference | Pulled on |
|---|---|---|
| Hermes | `nousresearch/hermes-agent:v0.23.5@sha256:bc79a80fc9cb97521f4380c5d5b2ad88e2469e50fc1d5027339bbb42cc206854` (= `stable`, arm64, 4.4 GB) | 2026-11-28 |
| Egress proxy | `ubuntu/squid:7.2-26.04_stable@sha256:51e524f1b8c72b5ce15c288ba0b1618771cee09dc1a317b0dd7d81dc4f441312` (arm64, 192 MB) | 2026-11-28 |

Docker Desktop 4.100.1 (Engine 29.9.3, Compose v5.7.1), installed 2026-11-28; its VM has 8 CPUs and about 3.8 GB of memory. Hermes tags carry a `v` (`v0.23.5`), unlike the docs' `X.Y.Z`.

### 2. Spike: verify before relying on anything

Use no Content Studio token yet. Record each result here and fix `deploy/hermes/` when one differs:

Spike done on 2026-11-28 with v0.23.5, without any key or Content Studio token:

- [x] **User.** The image *must* start as root: s6-overlay boots, remaps its `hermes` user to `HERMES_UID`/`HERMES_GID`, chowns `/opt/data`, then drops to that user (`s6-setuidgid`). `--user` is refused by the image. Commands ran as `uid=501(hermes)`, the Mac user, set in `deploy/hermes/.env`.
- [x] **Capabilities.**
  - With `cap_drop: [ALL]` alone, startup fails (exit 111).
  - The minimum is exactly `CHOWN, SETUID, SETGID, FOWNER, KILL`. Without `FOWNER` a cont-init `chmod` fails; without `KILL` the container hangs on stop.
  - **Update, first pilot attempt:** on a Docker *volume* (below), the minimum also includes `DAC_READ_SEARCH`, because root must `cd` into the private `/opt/data` (0700, owned by the remapped user) before dropping to it. That capability only reads and traverses; it grants no write.
  - The Squid rock runs as UID 584792 and needs none.
- [x] **Toolsets** (`hermes tools list`). On by default: `web`, `browser`, `terminal`, `file`, `code_execution`, `vision`, `image_gen`, `tts`, `skills`, `todo`, `memory`, `session_search`, `connections`, `clarify`, `delegation`, `cronjob`, `computer_use`. After `config.example.yaml` only `web`, `skills`, `todo`, `clarify`, and the MCP server remain. There is no `messaging` toolset.
- [x] **Adapter.** `python3` is Python 3.14.9 in `/opt/hermes/.venv`. `hermes mcp test content_studio` reports "Connected" and "Tools discovered: 14".
- [x] **Egress**, probed from inside the Hermes container on the internal network:
  - `api.tavily.com` works through the proxy;
  - `example.com` gets 403 from the proxy;
  - a direct connection has no DNS and no route;
  - raw TCP is blocked;
  - another host port (3306) gets 403 from the proxy.
- [x] **Laravel.** `host.docker.internal:8000` reaches `php artisan serve` bound to `127.0.0.1` through the proxy (`/api/v1/health` → 200), so no wider bind is needed.
- [x] **Skill.** `~/.hermes/skills/content-strategist/SKILL.md` lists as `local`, `enabled`.

Also observed:

- On first start Hermes seeds `~/.hermes` with a large commented `config.yaml`, a `.env` template (mode 600), and 44 bundled skills.
- The spike kept the seeded config as `~/.hermes/config.seeded.yaml` and installed the trimmed `config.example.yaml`. Hermes accepts the minimal file and migrates it to schema 54, with a backup in `~/.hermes/backups/config/`.
- The installed copy still holds placeholders (`spike-no-token`) until step 3.
- Docker Desktop's VM has about 3.8 GB, so Hermes' limit is 3 GB.

### 3. Keys and token (the owner types them)

**Where things live.** The first pilot attempt (2026-11-28) failed with `unsafe_control_permissions (/opt/data/gateway.sock has mode 0755, expected 0600)`:

- `hermes chat` always starts Hermes' local gateway, which listens on a Unix socket in `/opt/data` (no port, no platform).
- On a Mac folder bind mount, Docker Desktop does not carry `chmod` through to sockets, so Hermes refuses the socket.

So:

- **Hermes data** (`/opt/data`: config, keys from `setup`, sessions, skills) lives in the Docker volume `prasetya-hermes_hermes-data`.
- **The Content Studio token** lives on the Mac in `~/.hermes-secrets/content_studio_token` (folder 700, file 600). It is mounted as a Compose secret at `/run/secrets/content_studio_token` and read through `CONTENT_STUDIO_TOKEN_FILE`, so it is never in `config.yaml`.

**Steps:**

1. Add `HERMES_UID`/`HERMES_GID` (`id -u`, `id -g`) to `deploy/hermes/.env` if missing. Then run `docker compose -f deploy/hermes/compose.yaml run --rm hermes setup` and choose **Blank Slate**:
   - provider: *Custom endpoint*, `https://api.kelontongai.id/v1`, *Chat Completions*, the model;
   - in the tool selector: only Web, Skills, Task Planning, and Clarify, then Tavily with its key;
   - no bundled skills, plugins, MCP, or messaging.
   The owner types both keys. Keep only that provider's domain in `egress/allowlist.txt`.
2. Make sure the volume's `config.yaml` holds `agent.disabled_toolsets` and `mcp_servers.content_studio` from `config.example.yaml`; `setup` merges rather than replaces. Copy the skill folder into `/opt/data/skills/`. Without an editor in the image, use a one-off container that mounts the repo file and copies or merges it.
3. In the local `.env` only: `CONTENT_HERMES_ENABLED=true`, then `php artisan migrate` (additive) and `php artisan config:clear`, with `php artisan serve` running.
4. Run `php artisan hermes:token hermes-local-macos --abilities=content:read,content:research,content:plan,content:draft --actor=<owner username>` (type the username without `< >`). Then save the token into `~/.hermes-secrets/content_studio_token` with mode 600, for example `umask 077; pbpaste > ~/.hermes-secrets/content_studio_token` right after copying it.

**One-off file operations on the volume** (migration, ownership): root in this container has no `DAC_OVERRIDE`, so add `--cap-add DAC_READ_SEARCH --cap-add DAC_OVERRIDE` to that single `docker compose run --rm --no-deps --entrypoint sh hermes …` only, never to `compose.yaml`. Leave everything owned by `HERMES_UID:HERMES_GID` (`chown -R` if a copy brought root-owned files).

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

Keep the `prasetya-hermes_hermes-data` volume until it has been reviewed. Remove everything with `docker compose -f deploy/hermes/compose.yaml down -v` (this deletes the volume), `rm -r ~/.hermes-secrets`, and the old `~/.hermes` folder from the first attempt, which still holds the model and Tavily keys.

## Production route

### Private route (ADR-0021 §4)

Production keeps `CONTENT_HERMES_ENABLED=true`; the route itself is private.

- **Public host:** `https://platform.prasetyawebworks.web.id/api/internal/*` answers 404 in Nginx (`deploy/vps/nginx/platform.conf`), even with a valid bearer token.
- **Private host:** Hermes calls `https://hermes-api.prasetyawebworks.web.id`, which exists only as a Cloudflare Tunnel. On the VPS:
  - `cloudflared-hermes.service` runs the tunnel, outbound only;
  - the token is in `/etc/cloudflared/hermes.env` (root, mode 600, `TUNNEL_TOKEN=…`);
  - the tunnel forwards to the loopback listener in `deploy/vps/nginx/hermes-api.conf`, which serves only `/api/internal/`.
- **Cloudflare Access** in front of the hostname allows only the service token `hermes-mac`. The adapter sends it from `~/.hermes-secrets/cloudflare_access`, which holds two lines: the client id, then the client secret. Compose mounts that file as `/run/secrets/content_studio_access`, and `config.yaml` names it as `CONTENT_STUDIO_ACCESS_FILE`.

**Set up (each secret typed by the owner):**

1. Zero Trust → Networks → Tunnels → *Create a tunnel* (Cloudflared) → name `hermes`. Copy the token from the install command, then on the VPS:
   ```sh
   sudo install -d -m 700 /etc/cloudflared
   read -rsp "Tunnel token: " T; echo; printf 'TUNNEL_TOKEN=%s\n' "$T" | sudo tee /etc/cloudflared/hermes.env >/dev/null; unset T
   sudo chmod 600 /etc/cloudflared/hermes.env
   ```
   Then add the public hostname `hermes-api.prasetyawebworks.web.id` → `HTTP` `127.0.0.1:8081`.
2. Zero Trust → Access → Service auth → *Create service token* `hermes-mac`. Write its client id and secret into `~/.hermes-secrets/cloudflare_access` (two lines, mode 600).
3. Zero Trust → Access → Applications → *Self-hosted* `hermes-api.prasetyawebworks.web.id`. Add one policy with action **Service Auth** that includes the service token `hermes-mac`, and nothing else.
4. Install `cloudflared` from Cloudflare's apt repository, the vhost, the 404, and the unit, then `systemctl enable --now cloudflared-hermes`.
5. In the volume's `config.yaml`:
   - `CONTENT_STUDIO_URL: "https://hermes-api.prasetyawebworks.web.id"`;
   - the `CONTENT_STUDIO_ACCESS_FILE` line;
   - `get_hermes_activity` in `tools.include`.

**Check:**
- Through the adapter, `get_brand_profile` answers (see *Check the route without a model* below).
- `curl -s -o /dev/null -w '%{http_code}' -X POST https://hermes-api.prasetyawebworks.web.id/api/internal/content/tools/get_brand_profile` without the Access headers is refused by Cloudflare.
- The same path on `platform` answers 404.

**Fallback, by hand, if the tunnel is down:**
1. Remove the `location ^~ /api/internal/` 404 from the `platform` vhost.
2. Add `platform.prasetyawebworks.web.id` to the egress allowlist.
3. Point `CONTENT_STUDIO_URL` at it for one session.
4. Undo all three afterwards.

**Set up on 2026-11-29:**
- **Token:** `hermes-mac-production` (`01M8JM45…`), acting as `admin`, with all four abilities. It was written straight from the SSH output into `~/.hermes-secrets/content_studio_token` and never shown. The local token is kept as `content_studio_token.local`.
- **Brand Knowledge:** WEBWORKS v1 on production is the same text as the local v1.
- **Back to local:**
  - copy `content_studio_token.local` over `content_studio_token`;
  - set `CONTENT_STUDIO_URL` back to `http://host.docker.internal:8000`;
  - remove the `CONTENT_STUDIO_ACCESS_FILE` line from the volume's `config.yaml`.
- **Check the route without a model:** pipe one JSON-RPC `tools/call` (`get_brand_profile`) into the adapter in a one-off container, with `HTTPS_PROXY=http://egress:3128`.

## Telegram (ADR-0021, phase 6)

Hermes runs as the `gateway` service and answers only the owner's Telegram account. Long polling is outbound only, so no port is opened. It still writes only proposals and drafts; accepting, approving, and publishing stay in the back office.

**Set up:**
1. In Telegram:
   - @BotFather → `/newbot`, a name, and a username ending in `bot`. Copy the token.
   - @userinfobot → your numeric user ID.
2. Run `docker compose -f deploy/hermes/compose.yaml run --rm hermes gateway setup` with the gateway stopped, and choose Telegram. Paste the bot token, and give your user ID as the only allowed user. Both go to the volume's `.env`. Never set `GATEWAY_ALLOW_ALL_USERS`, add groups, or approve pairing codes.
3. Make the Mac keep it running:
   - Docker Desktop → *Start Docker Desktop when you sign in*;
   - macOS → *Prevent automatic sleeping on power adapter when the display is off*.
4. `docker compose -f deploy/hermes/compose.yaml up -d gateway`, then send the bot a message. In the chat, send `/sethome` so cron results come to you.
5. From now on, sessions in a terminal go *into* the gateway: `docker compose -f deploy/hermes/compose.yaml exec gateway hermes chat`. `compose run --rm hermes …` would start a second gateway on the same volume, so use it only while the gateway is down (`docker compose … stop gateway`).

**Cron jobs** (inside the gateway; the container clock is Asia/Jakarta):

```sh
docker compose -f deploy/hermes/compose.yaml exec gateway hermes cron create "0 19 * * *" "Gunakan skill content-strategist. Buat laporan harian untuk WEBWORKS dengan get_hermes_activity (hours 24)." --deliver telegram --name laporan-harian
docker compose -f deploy/hermes/compose.yaml exec gateway hermes cron create "0 10 * * 1" "Gunakan skill content-strategist. Buat usulan rencana konten WEBWORKS untuk minggu depan, 2 hari sekali, lalu laporkan ringkasannya." --deliver telegram --name usulan-mingguan
```

The weekly plan stays **paused** until the owner has reviewed two or three hand-asked weeks (ADR-0021 §7). Pause it right after creating it, with the pause command `hermes cron --help` shows; the exact schedule syntax and the pause command are to verify in the spike.

**Revoke, when the phone, Telegram account, or Mac may be compromised:**
1. BotFather → `/revoke` (the bot token).
2. On the VPS: `php8.4 artisan hermes:token --revoke=<public id>` (the Content Studio token).
3. Zero Trust → Service auth → revoke `hermes-mac`.
4. `docker compose … stop gateway`.

**Hermes is silent:**
- Is the Mac awake, with Docker running? Check `docker compose -f deploy/hermes/compose.yaml ps gateway` and `logs --tail 50 gateway`.
- Does the egress log show `api.telegram.org` CONNECTs?
- On the VPS: `systemctl status cloudflared-hermes`, and the Nginx `access.log` on the loopback listener.
- Did the model provider refuse? The gateway log names it.
- `hermes:runs` on the VPS shows whether a run is stuck open.

## Stock analysis (ADR-0023)

Hermes reads Prasetya Invest through `bridge/stock_analysis_mcp.py`: five GET tools (including the `plan_trade` risk calculator), no writes, no scans. The invest API must be running on the Mac (`127.0.0.1:8010`, its own repository) and its weekday scan job installed (invest `docs/runbooks/daily-scan.md`).

**Enable:**
1. Copy the `stock_analysis` block from `config.example.yaml` into the volume's `config.yaml` under `mcp_servers`, next to `content_studio`.
2. Copy `skills/stock-analyst/` into the volume's skills folder, the same way as `content-strategist`.
3. Restart so squid reads the new rule (GET and HEAD to port 8010 only) and Hermes loads the server:
   `docker compose -f deploy/hermes/compose.yaml restart egress gateway`
4. Check in Telegram: "Analisis ASII". The answer must start with the shadow-mode notice and name the data date.
5. Create the weekday brief:

```sh
docker compose -f deploy/hermes/compose.yaml exec gateway hermes cron create "0 17 * * 1-5" "Gunakan skill stock-analyst. Kirim brief saham harian sesuai bagian 'The weekday brief'." --deliver telegram --name brief-saham --skill stock-analyst
```

Check it with `hermes cron list` (Skills: stock-analyst) and `hermes cron doctor`.

**Verify the write block:** from inside the gateway, a POST to `http://host.docker.internal:8010/api/v1/scans` through the proxy must be refused (HTTP 403 from squid), while a GET to `/ready` succeeds.

**Disable:** remove the `stock_analysis` block, `hermes cron` delete `brief-saham`, and restart the gateway. Content Studio is unaffected either way.

## To be written

Backup and restore of the Hermes volume, credential rotation on a schedule, image upgrade and rollback, provider outage, and budget incident.

# Hermes integration — Phase 6 plan: Telegram, reports, and a private route

- Status: Accepted 2026-11-29. The owner took every recommendation: Cloudflare Tunnel + Access, daily report at 19:00 WIB, weekly plan job paused, and Hermes answering only while the Mac is awake.
- Date: 2026-11-29
- Decision: [ADR-0021](decisions/0021-hermes-on-telegram.md)
- Depends on: [ADR-0019](decisions/0019-hermes-internal-tool-api.md), [ADR-0020](decisions/0020-platform-on-vps.md), [`runbooks/content-studio-hermes.md`](runbooks/content-studio-hermes.md)

> The owner talks to Hermes from Telegram and gets reports there. Hermes keeps running on the Mac, writes only proposals and drafts, and a person still accepts, approves, and publishes in the back office. Secrets (bot token, tunnel token, Access service token) are typed by the owner and never pass through chat or this repository.

## Goal and exit

Done when, from the owner's Telegram:

1. "buat usulan minggu depan untuk WEBWORKS" produces a proposal in Kalender → Usulan Hermes, and Hermes replies with its summary and a link.
2. After the owner accepts entries in the back office, "tulis draf untuk entri yang sudah diterima" produces draft revisions, and the reply lists them.
3. A daily report arrives at a fixed time, built from `get_hermes_activity`, listing proposals, decisions, and drafts since the previous report.
4. Any other Telegram account gets no answer, and `https://platform.prasetyawebworks.web.id/api/internal/…` answers 404 from the internet even with a valid bearer token.

## What Hermes provides (its documentation, 2026-11-29)

- **Gateway and connection:**
  - `hermes gateway run` is the long-lived process.
  - Telegram connects by **long polling**: outbound only, no inbound port.
  - A webhook mode exists but is opt-in, and we do not use it.
- **Settings:** `TELEGRAM_BOT_TOKEN` and `TELEGRAM_ALLOWED_USERS` (numeric IDs) live in the Hermes data `.env`. `hermes gateway setup` asks for both.
- **Access:** the default denies anyone not allowlisted or paired, and `GATEWAY_ALLOW_ALL_USERS=true` is explicitly not recommended.
- **Proxy and fallbacks:**
  - `TELEGRAM_PROXY`, or the standard `HTTPS_PROXY`, routes Telegram through a proxy.
  - The adapter otherwise falls back to DNS-over-HTTPS and hard-coded Telegram IPs, which `HERMES_TELEGRAM_DISABLE_FALLBACK_IPS=true` turns off.
- **Cron:**
  - The gateway runs cron every 60 s, and agent jobs run *inside* the gateway.
  - `hermes cron create "<when>" "<prompt>" --deliver telegram` sends the answer to the home chat (`/sethome` or `TELEGRAM_HOME_CHANNEL`; a private chat's ID is the user's ID).
- **One gateway per data volume.** The docs say never to run two gateways on the same data directory.
- **To verify in the spike:**
  - that `hermes chat` inside the gateway container attaches to the running gateway rather than starting a second one;
  - that Telegram honours `HTTPS_PROXY` through Squid's CONNECT.

## Decisions needed

1. **Private route for the internal API.** *Recommended:* Cloudflare Tunnel plus Access service token on `hermes-api.prasetyawebworks.web.id` (ADR-0021 §4).
   - It keeps ADR-0019's "never from the internet" without waiting on SumoPod.
   - It needs a Cloudflare Zero Trust account (free tier; Cloudflare may ask for the card already on file).
   - Alternative: bearer token only, with the flag always on. Simpler, but the internal API is then public.
2. **Daily report time.** *Recommended:* 19:00 WIB, covering the last 24 hours. It is skipped (no message) when nothing happened.
3. **Weekly plan on a schedule.** *Recommended:* prepare the job but leave it **paused** until two or three hand-asked weeks are reviewed. Then Monday 10:00 WIB for the following week.
4. **Mac availability.** *Recommended:* accept that Hermes answers only while the Mac is awake: Docker Desktop starts at login, and macOS does not sleep on power. A report that must arrive while the Mac is off would need Laravel to send it (ADR-0021, alternatives), which is a later decision.

## What we add

### In this repository (one PR)

- **Tool:** `get_hermes_activity` (`content:read`).
  - Input: brand and `since`, at most 7 days back.
  - Output: proposals (week, status, entry decisions with person and time), drafts written by Hermes (item, revision, findings count, `writable_by_hermes`), and back-office URLs.
  - Implementation: a Hermes read tool, the route in the `internal/content` group, the adapter's 15th tool, and the contract tests.
- **Nginx:**
  - `deploy/vps/nginx/hermes-api.conf`: a listener on `127.0.0.1:8081` serving only `/api/internal/` from `current/public`;
  - `platform.conf`: `location ^~ /api/internal/ { return 404; }`.
- **`deploy/vps/cloudflared/`:** the tunnel config (hostname → `http://127.0.0.1:8081`) and its systemd unit, with no token in the repository.
- **Adapter:**
  - Sends `CF-Access-Client-Id` and `CF-Access-Client-Secret` when `CONTENT_STUDIO_ACCESS_FILE` names a file holding them (a Compose secret).
  - Without that file, its behaviour is unchanged, so the local Laravel keeps working.
  - Gets a unit test.
- **Compose:**
  - A `gateway` service: same image, volume, hardening, and egress; `command: gateway run`; `restart: unless-stopped`; no ports.
  - The new secret.
- **Egress:** allow `api.telegram.org` and `hermes-api.prasetyawebworks.web.id`; drop `platform.prasetyawebworks.web.id`.
- **Hermes config:**
  - `config.example.yaml`: the gateway and Telegram keys that are not secrets (allowed users from the env, drop pending on cold boot, no groups);
  - the skill: a "laporan" section on using `get_hermes_activity` and replying briefly in Indonesian with links.
- **Docs:**
  - runbook sections for setting up the bot, the tunnel and Access, the cron jobs, revocation, and "Hermes is silent";
  - ADR-0019 §7, which points here for the gateway, messaging, and cron;
  - ADR-0020 decision 4, superseded.

### On the VPS (each step confirmed)

- Install `cloudflared` from Cloudflare's apt repository, and run it as a systemd service with the tunnel token the owner pastes on the server.
- Install the `hermes-api` listener and add the 404 for `/api/internal/` on the public vhost.
- Set `CONTENT_HERMES_ENABLED=true` permanently.

### In Cloudflare (the owner, guided)

- **Zero Trust:** create the team, then the tunnel, with the public hostname `hermes-api.prasetyawebworks.web.id` → `http://127.0.0.1:8081`.
- **Access application** on that hostname: a *Service Auth* policy that allows only the service token `hermes-mac`. Then create that service token.

### On the Mac (the owner types the secrets)

- In Telegram: @BotFather `/newbot`, then get the numeric user ID from @userinfobot.
- `hermes gateway setup` → Telegram: paste the bot token and the user ID.
- Save the Access service token into `~/.hermes-secrets/` (mode 600).
- Docker Desktop: *Start when you sign in*. macOS: no sleep while on power.
- Start the gateway: `docker compose -f deploy/hermes/compose.yaml up -d gateway`.

## Sequence of work

1. The owner answers the decisions, and ADR-0021 → Accepted.
2. PR: tool, adapter, Nginx, cloudflared files, Compose, egress, and docs. CI green.
3. Cloudflare and VPS: tunnel, Access, listener, and the public 404. Check from the Mac:
   - through the tunnel, `get_brand_profile` answers;
   - without the service token, Access refuses;
   - on `platform`, `/api/internal/*` answers 404.
4. Telegram bot and gateway on the Mac. Message from the owner's account → answer; message from another account → silence.
5. **Pilot from Telegram:** a proposal, accepting entries in the back office, drafts, then the reply.
6. Cron:
   - daily report at the chosen time;
   - weekly plan job created **paused**.
7. After two or three weeks, the owner decides whether to unpause the weekly plan.

## Risks and boundary checks

- **The authority boundary is unchanged.** The architecture test still forbids every approve, ready, publish, and status action for Hermes. Telegram only adds a way to ask.
- **Telegram account or bot token stolen:** an attacker can ask for drafts, nothing more.
  - Revoke the bot token with BotFather `/revoke`.
  - Revoke the Content Studio token with `hermes:token --revoke`.
  - Revoke the Access service token in Zero Trust.
  - The runbook lists all three.
- **Prompt injection from web research:** unchanged from ADR-0019. Writes are drafts and proposals a person reviews.
- **The tunnel is down:** Hermes reports that Content Studio cannot be reached. The fallback is the per-session flag on `platform`, by hand.
- **Cost:** every Telegram request and cron run spends model tokens. Keep the provider cap on Hermes' key, and the daily report stays silent on empty days.
- **One gateway per volume:** the runbook replaces `compose run hermes chat` with `compose exec gateway hermes chat` once the gateway runs.

## Definition of done

- The four exit checks pass.
- CI is green, including the adapter's new tests.
- The runbook covers setup, revocation, and the silent-Hermes checklist.
- ADR-0021 is Accepted, ADR-0019 §7 is amended, and ADR-0020 decision 4 is marked superseded.

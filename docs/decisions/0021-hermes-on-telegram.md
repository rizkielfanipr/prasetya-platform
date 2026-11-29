# ADR-0021: Hermes answers the owner on Telegram, through a private, always-on route

- Status: Accepted (2026-11-29). The owner took every recommendation in the phase 6 plan.
- Date: 2026-11-29
- Decision owners: Prasetya Group
- Related: [ADR-0011](0011-content-studio-authority-boundary.md), [ADR-0019](0019-hermes-internal-tool-api.md), [ADR-0020](0020-platform-on-vps.md), [`../hermes-phase-6-plan.md`](../hermes-phase-6-plan.md)

## Context

Hermes runs on the owner's Mac and reaches production Content Studio since 2026-11-29 (ADR-0020). The first production session worked, but every session needs three things: a terminal on the Mac, the production flag switched on by hand, and the flag switched off afterwards.

The owner wants two things instead:

- **Ask Hermes from Telegram**, for example "buat usulan minggu depan" or "tulis draf untuk entri yang sudah saya terima".
- **Receive reports there:** what Hermes proposed, which entries a person accepted, and which drafts Hermes wrote from them.

Hermes Agent supports this out of the box (its documentation, read 2026-11-29):

- **Telegram gateway:** `hermes gateway run` connects to Telegram by long polling. The gateway only makes outbound requests, so no inbound port is opened.
- **Access:** limited to listed numeric Telegram user IDs. The default denies everyone else.
- **Scheduled jobs:** the gateway also runs Hermes' cron and can deliver a job's answer to a Telegram chat.

Two current rules stand in the way:

- **ADR-0019 §7:** no permanent scheduler, and messaging disabled.
- **ADR-0020 decision 4:** the production route is on only during a hand-started session.

A bot that can be asked at any time needs a route that is always on. ADR-0019 also requires that the internal API is never reachable from the internet.

## Decision

1. **Hermes runs as a long-lived gateway on the Mac** (`hermes gateway run`, a Compose service with `restart: unless-stopped`).
   - Same pinned image, volume, hardening, and egress proxy as today.
   - Telegram is its only platform, by long polling, with no published port.
   - The toolsets stay as they are: web search, skills, todo, clarify, and the Content Studio adapter. No terminal, file, code, or browser tools.
2. **Only the owner can talk to it.**
   - `TELEGRAM_ALLOWED_USERS` holds the owner's numeric ID.
   - No groups, no pairing, and never `GATEWAY_ALLOW_ALL_USERS`.
   - The bot token is typed by the owner into Hermes' setup and lives in the Hermes volume's `.env`, like the model key.
3. **Egress gains `api.telegram.org` only.**
   - Telegram traffic goes through the existing allowlisting proxy.
   - `HERMES_TELEGRAM_DISABLE_FALLBACK_IPS=true` stops the adapter from reaching Telegram by hard-coded IPs or DNS-over-HTTPS around the proxy.
4. **The internal API moves to a private hostname instead of the per-session flag.**
   - `hermes-api.prasetyawebworks.web.id` is served only through a **Cloudflare Tunnel** (`cloudflared` on the VPS, outbound only). The tunnel maps the hostname to an Nginx listener on `127.0.0.1`.
   - **Cloudflare Access** requires a **service token** on every request. The adapter sends it as two headers, read from a Compose secret.
   - The public `platform` vhost answers 404 for `/api/internal/`, so the bearer token alone never reaches the API from the internet.
   - `CONTENT_HERMES_ENABLED` then stays on in production. It remains the kill switch.
   - This supersedes ADR-0020 decision 4.
5. **Reports come from facts, not from the model's memory.**
   - A new read tool, `get_hermes_activity` (`content:read`), returns what happened for a brand since a given time:
     - proposals and their entries' decisions (who, when);
     - drafts Hermes wrote (item, revision, rule findings, and whether a person has since taken the item over);
     - back-office links.
   - Hermes formats it.
   - A daily Hermes cron job delivers that report to the owner's Telegram chat. Every task asked from Telegram also ends with a short report of what was written.
6. **The authority boundary does not move** (ADR-0011, ADR-0019 §6).
   - Telegram adds a way to *ask*, not a way to *decide*.
   - Accepting or rejecting entries, approving, marking Ready, and publishing stay in the back office, done by a person.
   - Hermes still has no tool for any of them.
7. **The weekly plan may run on a schedule**, as a Hermes cron job (for example Monday 10:00 WIB), switched on only after the owner has reviewed two or three hand-asked weeks. It writes a proposal only, like a hand-asked run.

## Consequences

- Hermes answers only while the Mac is awake with Docker running. A message sent while it sleeps is handled on wake, or dropped if the gateway is told to drop pending updates on a cold boot.
- Interactive CLI sessions must attach to the running gateway (`docker compose exec`). A second `compose run hermes chat` would start a second gateway on the same volume, which Hermes forbids.
- New secrets:
  - the Telegram bot token (Hermes volume);
  - the Cloudflare Access service token (Mac, Compose secret);
  - the tunnel token (VPS).
  Each is typed by the owner. Losing the Telegram account or the bot token lets someone *ask* for drafts, never approve them; the remedy is BotFather `/revoke` and `hermes:token --revoke`.
- Model cost grows with use and has no cap in the application (ADR-0019 §3). The provider-side cap on Hermes' key is the control.
- `cloudflared` is a connector for our own application, not a VPN or proxy service offered to others. SumoPod's question about Tailscale stays open but no longer blocks Hermes.

## Alternatives considered

- **Bearer token only, flag always on.** Simplest, and the token is strong, hashed, scoped, and draft-only. Rejected as the default because it puts the internal API on the public internet, which ADR-0019 rules out. Kept as the fallback if the tunnel is down.
- **Tailscale between the Mac and the VPS.** Clean, but it waits on SumoPod's answer.
- **Laravel sends the reports itself** (Telegram Bot API from a queued job). Deterministic and independent of the Mac, but it adds a second bot integration to the payment host. It can be added later if reports must arrive while the Mac is off.
- **Hermes on a VPS.** Ruled out for SumoPod by ADR-0020; another host is a separate decision.

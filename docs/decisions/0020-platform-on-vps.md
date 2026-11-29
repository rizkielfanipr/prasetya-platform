# ADR-0020: Prasetya Platform runs on a VPS; the static sites stay on cPanel; Hermes stays on the owner's Mac

- Status: Accepted (2026-11-29)
- Date: 2026-11-29
- Decision owners: Prasetya Group
- Related: [ADR-0001](0001-modular-monolith.md), [ADR-0007](0007-duitku-gateway.md), [ADR-0019](0019-hermes-internal-tool-api.md), [`../vps-deployment-plan.md`](../vps-deployment-plan.md), [`../runbooks/deployment.md`](../runbooks/deployment.md)

## Context

The deployment runbook targeted the GRIV cPanel host, but no release has ever been deployed there. The shared host has no queue worker, no private network, and no root access. Since then, three needs appeared that it cannot meet well:

- **Queue worker.** Content Studio's AI copy generation runs on the `content-ai` queue (runbook `content-studio-ai.md`). On cPanel it has to stay off.
- **A private route for Hermes.** ADR-0019 wants `/api/internal/*` reachable only from Hermes, never from the internet. cPanel cannot join a private network, and the owner's home IP is dynamic, so an IP allowlist does not work either.
- **Control over the HTTP edge.** Duitku callbacks are verified by source IP, which needs a trustworthy client address. That is simplest when Nginx is the only hop.

The owner has bought a VPS: SumoPod (Tencent), Jakarta, 2 vCPU, 2 GB RAM, 40 GB, Ubuntu 24.04 LTS, IP `43.157.251.197`. Its terms forbid VPN/proxy services, crypto mining, scraping, torrents, bots, and game servers.

## Decision

1. **Prasetya Platform** (Laravel, MySQL, queue worker, scheduler) runs on the VPS at `platform.prasetyawebworks.web.id`, natively: Nginx, PHP 8.4-FPM, and MySQL 8 from Ubuntu packages, with no containers on this host.
2. **prasetya-webworks and satamu-invitation stay on cPanel** for now. They are static Astro builds, already deployed there by CI, and nothing about them needs the VPS. Moving them is a separate, later decision.
3. **Hermes stays on the owner's Mac** (ADR-0019 phase 4), not on this VPS. Its web research and the egress proxy could read as "bots/scraping/proxy" under the provider's terms, and keeping it off the payment host removes a whole class of risk.
4. **The Hermes route** starts with what needs no extra infrastructure. `CONTENT_HERMES_ENABLED` is `false` in production and is switched on only for a session, which the existing bearer token then protects over HTTPS. It moves to a private route once one is confirmed: Tailscale if SumoPod confirms that private admin use is allowed, otherwise Cloudflare Access. Until then the production flag stays off between sessions.
5. **DNS stays in the GRIV cPanel Zone Editor.** Only `platform.prasetyawebworks.web.id` gets an A record to the VPS.

## Consequences

- The deploy job in `ci.yml` and the runbook move from cPanel to the VPS: a dedicated `deploy` user, rsync over SSH with the host key pinned, PHP at `/usr/bin/php8.4`, and **atomic releases** (`releases/`, shared `.env` and `storage`, a `current` symlink switched last). Every migration must stay compatible with the previous release, because a symlink rollback does not undo it.
- New operations on us: OS updates (automatic security updates are on), TLS renewal (certbot), and **database backups**, daily and kept off the VPS.
- `trustProxies(at: '*')` must become an empty list before go-live. With no proxy in front of Laravel, trusting `X-Forwarded-For` would let anyone forge the client IP that Duitku callback verification relies on.
- The queue worker exists, so AI copy generation can be enabled in production (a separate switch).
- 2 GB RAM is enough for one Laravel app plus MySQL with the swap already present. Moving the static sites or Hermes here later would need a larger plan.

## Alternatives considered

- **Keep everything on cPanel.** No queue worker, no private route for Hermes, and `/api/internal` would have to be public. Rejected.
- **Everything, including Hermes, on one VPS.** It conflicts with the provider's terms and puts an agent that reads the untrusted web on the payment host. Rejected for this provider.
- **Docker for the platform on the VPS.** It adds memory overhead on 2 GB and duplicates what native packages give. Rejected for now.

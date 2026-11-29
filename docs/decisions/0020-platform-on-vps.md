# ADR-0020: Prasetya Platform and the static sites run on a VPS; Hermes stays on the owner's Mac

- Status: Accepted (2026-11-29); amended 2026-11-29 (GRIV hosting not renewed, DNS on Cloudflare, static sites on the VPS)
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
2. **The GRIV cPanel hosting is not renewed** (suspended on 2026-11-29). **prasetya-webworks and satamu-invitation move to the same VPS** as static files served by Nginx from `/var/www/sites/<site>`, chosen by the owner over Cloudflare Pages so the sites came back the same day with the deploy pattern they already had. They are kept apart from the platform: their CI writes as a separate `sites` user, with one key per repository that `rrsync` confines to that site's folder (write-only, no shell), so a leaked site secret cannot touch the platform or the other site. `preview.prasetyawebworks.web.id` (WordPress) is not moved yet.
3. **Hermes stays on the owner's Mac** (ADR-0019 phase 4), not on this VPS. Its web research and the egress proxy could read as "bots/scraping/proxy" under the provider's terms, and keeping it off the payment host removes a whole class of risk.
4. **Superseded by [ADR-0021](0021-hermes-on-telegram.md) §4** (private Cloudflare Tunnel route, flag always on). Original text: **The Hermes route** starts with what needs no extra infrastructure. `CONTENT_HERMES_ENABLED` is `false` in production and is switched on only for a session, which the existing bearer token then protects over HTTPS. It moves to a private route once one is confirmed: Tailscale if SumoPod confirms that private admin use is allowed, otherwise Cloudflare Access. Until then the production flag stays off between sessions.
5. **DNS moves to Cloudflare** (Free plan). The domain stays registered at IDwebhost, with its nameservers pointing at Cloudflare. `platform.prasetyawebworks.web.id` is an A record to the VPS, **DNS only** (not proxied), so Duitku's source IP reaches Nginx unchanged and Let's Encrypt validates directly. The domain sends no mail: SPF `-all` and DMARC `p=reject`.

## Consequences

- The deploy job in `ci.yml` and the runbook move from cPanel to the VPS: a dedicated `deploy` user, rsync over SSH with the host key pinned, PHP at `/usr/bin/php8.4`, and **atomic releases** (`releases/`, shared `.env` and `storage`, a `current` symlink switched last). Every migration must stay compatible with the previous release, because a symlink rollback does not undo it.
- New operations on us: OS updates (automatic security updates are on), TLS renewal (certbot), and **database backups**, daily and kept off the VPS.
- `trustProxies(at: '*')` must become an empty list before go-live. With no proxy in front of Laravel, trusting `X-Forwarded-For` would let anyone forge the client IP that Duitku callback verification relies on.
- The queue worker exists, so AI copy generation can be enabled in production (a separate switch).
- 2 GB RAM is enough for one Laravel app plus MySQL with the swap already present; the static sites add almost nothing. Moving Hermes here would need a larger plan.
- The static sites now share the platform's uptime: if the VPS is down, so is the WhatsApp fallback on the sites. Moving them to Cloudflare Pages later only changes their workflows and DNS.
- Turning on Cloudflare's proxy for `platform` would put a proxy in front of Nginx. It needs its own decision first: Cloudflare's ranges as trusted proxies, and the Duitku allow-list checked against the real client address.

## Alternatives considered

- **Keep everything on cPanel.** No queue worker, no private route for Hermes, and `/api/internal` would have to be public. Rejected.
- **Everything, including Hermes, on one VPS.** It conflicts with the provider's terms and puts an agent that reads the untrusted web on the payment host. Rejected for this provider.
- **Docker for the platform on the VPS.** It adds memory overhead on 2 GB and duplicates what native packages give. Rejected for now.

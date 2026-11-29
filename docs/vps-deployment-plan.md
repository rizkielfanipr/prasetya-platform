# Phase 5: Prasetya Platform on the VPS

- Status: Accepted 2026-11-29. Owner took the recommendations; decision 3 changed to atomic releases on the owner's question (see below). Amended the same day: GRIV hosting is not renewed and DNS is on Cloudflare (ADR-0020).
- Date: 2026-11-29
- Decision: [ADR-0020](decisions/0020-platform-on-vps.md)
- Replaces the cPanel target in [`runbooks/deployment.md`](runbooks/deployment.md).

> The platform goes live on its own VPS at `https://platform.prasetyawebworks.web.id`. Hermes stays on the owner's Mac. The webworks and Satamu sites need a new host, because the GRIV hosting is suspended (decision 4). Secrets (Duitku keys, database password, `APP_KEY`, the admin password) are typed by the owner on the server or generated there, and never pass through chat or this repository.

## The server

| | |
|---|---|
| Provider | SumoPod (Tencent), Jakarta |
| Size | 2 vCPU, 2 GB RAM (+1.9 GB swap), 40 GB disk |
| OS | Ubuntu 24.04.4 LTS, kernel 6.8.0-151 |
| Address | `43.157.251.197`; SSH host key ED25519 `SHA256:aSNVMPmEQzjYpISPr2iAyZ+0EFKOOt5cRdgBP5rq8d4` |
| Admin login | `ubuntu`, key `~/.ssh/prasetya_vps` only (passphrase in the owner's password manager); emergency: SumoPod web console |

### Already done (2026-11-29)

- All updates installed (107 packages), and rebooted into the new kernel.
- SSH (`/etc/ssh/sshd_config.d/00-prasetya-hardening.conf`):
  - no root login, no password or keyboard-interactive login;
  - `AllowUsers ubuntu`, `MaxAuthTries 3`, no X11.
  - The file is named `00-…` so it is read before `50-cloud-init.conf`, which turns passwords on (the first value wins).
- `ufw`: deny incoming except 22, 80, and 443 (IPv4 and IPv6).
- `fail2ban` sshd jail: 5 failures in 10 minutes bans for 1 hour. It counted 5 bot attempts within minutes of the server going up.
- Unattended security upgrades, daily.

On the Mac, `~/.ssh/config` should pin the key (`IdentitiesOnly yes`). The server allows three attempts, and the agent holds six keys.

## What we add

### On the server (from versioned files in `deploy/vps/`, applied by hand over SSH, each step confirmed)

1. **Packages**:
   - `nginx`;
   - PHP **8.4**-FPM from the `ppa:ondrej/php` archive (Ubuntu 24.04 ships 8.3, and the locked Symfony 8 packages need 8.4.1 or newer), with `cli`, `mysql`, `mbstring`, `xml`, `bcmath`, `intl`, `curl`, `zip`, `gd`;
   - `mysql-server` 8;
   - `certbot` with its Nginx plugin.
   No Composer and no Node on the server: CI builds `vendor/` and `public/build`.
2. **MySQL**:
   - bound to `127.0.0.1` only, with `performance_schema` off and `innodb_buffer_pool_size` 256 MB for 2 GB RAM;
   - one database `prasetya_platform` and one user with rights on it only. The password is generated on the server into the app's `.env`.
3. **Users and folders**:
   - `deploy` user, without sudo, which owns `/var/www/platform` (`releases/`, `shared/.env`, `shared/storage/`, and the `current` symlink). PHP-FPM, the worker, and the scheduler run as `deploy` too, so there are no group permissions to keep right. Its only sudo right is reloading `php8.4-fpm` (`deploy/vps/sudoers/platform-deploy`). Its `authorized_keys` holds one CI key.
   - Nginx (`www-data`) only reads `public/` and talks to PHP-FPM over a socket it owns.
4. **PHP-FPM pool `platform`**:
   - runs as `deploy`, `pm = ondemand`, `max_children` 6;
   - `memory_limit` 256 MB, `upload_max_filesize`/`post_max_size` 10 MB (post images are up to 8 MB).
5. **Nginx vhost** for `platform.prasetyawebworks.web.id`:
   - root `/var/www/platform/current/public`;
   - denies dotfiles, `composer.*`, and `vendor/`;
   - `client_max_body_size 10m`, gzip, HTTP→HTTPS.
6. **TLS** with Let's Encrypt (`certbot --nginx`) once DNS points at the VPS. The renewal timer is checked with a dry run.
7. **Queue worker**: the systemd unit `platform-queue.service` (`queue:work --queue=content-ai --tries=1 --max-time=3600`, as the AI runbook asks; restart always, as `deploy`). The **scheduler** is `/etc/cron.d/platform`, `schedule:run` every minute as `deploy`.
8. **Backups**: `deploy/vps/bin/platform-backup`, nightly from the same cron file: `mysqldump --single-transaction` and the Content Studio images to `/var/backups/platform`, keeping 7 locally, **plus an off-server copy** with `rclone copy` once `/etc/platform-backup.env` names a remote (decision 2). A restore is rehearsed once before go-live.

### In this repository (one PR)

- `deploy/vps/`: the Nginx vhost, PHP-FPM pool, MySQL drop-in, systemd unit, cron line, and backup script, as reviewed files.
- **`bootstrap/app.php`**: `trustProxies(at: '*')` becomes an empty list. Nginx talks to PHP-FPM directly, so there is no proxy. Trusting `X-Forwarded-For` would let anyone forge the IP that Duitku callback verification checks. Include a test that a forged header does not change `request()->ip()`.
- **`ci.yml` deploy job**:
  - `DEPLOY_HOST: deploy@43.157.251.197`, `DEPLOY_PATH: /var/www/platform`, `SERVER_PHP: /usr/bin/php8.4`;
  - the pinned host key becomes the VPS key;
  - the cPanel-only `.htaccess` and `.user.ini` handling goes;
  - maintenance mode goes too: it becomes the atomic release flow from decision 3, with `php artisan queue:restart` after the switch;
  - the new secret is `VPS_DEPLOY_SSH_KEY`, and the job runs only while the repository variable `VPS_DEPLOY` is `on`, so `main` stays green until the server is ready.
- **Runbooks**: `deployment.md` is rewritten for the VPS (first setup, production `.env`, cron, worker, TLS, backup and restore, rollback); `content-studio-hermes.md` gains the production route (flag per session); `content-studio-ai.md` notes that the worker now exists.

### By the owner

1. **DNS** (done 2026-11-29): the zone is on Cloudflare, with `platform` → `43.157.251.197` as **DNS only**, and the IDwebhost nameservers changed to `aspen.ns.cloudflare.com` and `rohin.ns.cloudflare.com`. The root and `www` records still point at GRIV until decision 4 is made.
2. **Secrets, typed on the server** in the app's `.env` over SSH: `DUITKU_MERCHANT_CODE` and `DUITKU_API_KEY` (sandbox first), and any value the checklist marks *owner*.
3. **First admin**: run `php artisan platform:create-admin <username> "<name>"` over SSH after the first deploy. Choose the password there.
4. **SumoPod support**: is Tailscale allowed for private admin access (no exit node, no subnet router)?

The CI deploy key is generated during setup. Its public half goes to the server, and its private half goes straight into the GitHub secret with `gh secret set`, without being printed.

## Decisions needed

1. **Duitku: sandbox first, then production.** *Recommended:* go live in **sandbox** (`DUITKU_ENVIRONMENT=sandbox`), run one full payment from webworks and one from Satamu (order, callback, status page, back office), then switch to production keys.
2. **Off-server backup target.** Options:
   - SumoPod Object Storage (same provider, simple);
   - Backblaze B2 or Cloudflare R2 (different provider, survives losing the SumoPod account);
   - a pull to the owner's Mac (free, but only when it is on).
   *Recommended:* R2 or B2, with a write-only key on the server, so a compromised server cannot delete old backups.
3. **Deploy layout: atomic releases** (decided 2026-11-29). The CI deploy job is being rewritten for the VPS anyway, so this costs little more than keeping the single folder, and it removes the maintenance window that sends Duitku callbacks 503s.
   - Each deploy rsyncs into `/var/www/platform/releases/<UTC timestamp>-<short sha>/` and links `shared/.env` and `shared/storage`.
   - Then it runs `migrate --force`, the seeders, and `optimize`, atomically switches the `current` symlink, reloads PHP-FPM (to clear its realpath and opcache), restarts the queue worker, and keeps the last 5 releases.
   - **Rollback** points `current` back at the previous release (seconds).
   - **Rule:** a symlink rollback does not undo migrations, so every migration must stay compatible with the previous release (expand first, contract in a later release). The runbook states this; the migrations so far already follow it.
   - A failed deploy never touches `current`, so the live release keeps serving.
4. **Where the static sites go.** The GRIV hosting was suspended on 2026-11-29, so `prasetyawebworks.web.id` already shows a suspension page. Options:
   - **Cloudflare Pages** (*recommended*): free, the DNS is already there, and it keeps the public sites off the payment host. Their CI deploys change from rsync to `wrangler pages deploy`.
   - The VPS: one more Nginx vhost each. It works, but it ties the public sites to the payment host's uptime and load.
   `preview.prasetyawebworks.web.id` (WordPress Multisite) is a separate question: it needs PHP and MySQL, so Pages cannot host it.

## Sequence of work

1. Owner answers the decisions; ADR-0020 → Accepted.
2. PR: `deploy/vps/`, `trustProxies`, the CI deploy job, and runbooks (nothing deploys until the secret exists).
3. Server: packages → MySQL → users and folders → PHP-FPM → Nginx → TLS (once the nameservers are active) → worker, cron, and backups.
4. Owner fills `shared/.env` on the server; set the secret and `VPS_DEPLOY=on`; first deploy from CI; owner creates the admin.
5. Verify (below) in **sandbox**, including a restore rehearsal.
6. Webworks and Satamu builds get `PUBLIC_PLATFORM_API_URL=https://platform.prasetyawebworks.web.id` (their deploy workflows) once sandbox passes, following the Satamu activation steps in the runbook.
7. Switch Duitku to production after one real low-value payment.

## Verify

- `https://platform.prasetyawebworks.web.id/api/v1/health` returns 200.
- `/.env`, `/composer.json`, and `/vendor/autoload.php` do **not** return 200.
- HTTP redirects to HTTPS, and the certificate is valid with renewal tested (`certbot renew --dry-run`).
- `ss -tlnp` shows only 22, 80, and 443 public; MySQL is on `127.0.0.1:3306`.
- The back office signs in and the session cookie is `Secure`.
- `platform-queue` is active; `schedule:run` runs every minute (`platform:expire-stale` appears in the operation log).
- **CORS:** from `https://prasetyawebworks.web.id` it is allowed; from another origin it is refused.
- **Duitku sandbox:**
  - The invoice's callback URL is `https://platform.prasetyawebworks.web.id/api/v1/webhooks/duitku`.
  - The callback arrives from a Duitku IP and is accepted.
  - A forged `X-Forwarded-For` from elsewhere is refused.
- **Backup:** a dump exists locally and off-server, and a restore into a scratch database succeeds.
- `free -h` stays under about 1.5 GB used during normal use.

## Rollback

- **Before the static sites point at the platform:** remove the A record or stop Nginx. Nothing public depends on it yet.
- **After:** set `PUBLIC_PLATFORM_API_URL` back to empty in the static sites' deploy workflows (WhatsApp-only orders again, as the runbook describes). Keep the VPS and data for investigation.
- **Never** delete orders, payments, or webhook events. Restore from the latest dump only if data is damaged, and replay missed Duitku callbacks from Duitku's report.

## Risks

- **2 GB RAM:** MySQL, PHP-FPM, and the worker fit with headroom; the swap absorbs spikes. Watch `free -h` after the first week, and upgrade the plan if swap is used steadily.
- **One server, no replica:** an outage stops orders. The static sites still offer WhatsApp ordering, and Duitku retries callbacks.
- **The provider's terms:** no Hermes, scraping, proxy, or VPN service on this host. Tailscale only after SumoPod confirms.

# Deployment

Status: Draft for the VPS ([ADR-0020](../decisions/0020-platform-on-vps.md), plan in [`../vps-deployment-plan.md`](../vps-deployment-plan.md)). The server files live in `deploy/vps/`; this runbook says where each one goes. Deploys run from CI; see **Continuous deployment**.

## The server

SumoPod VPS `43.157.251.197`, Ubuntu 24.04. Admin login `ubuntu` with the key `~/.ssh/prasetya_vps` only; CI logs in as `deploy`. The app is native: Nginx, PHP 8.4-FPM (`ppa:ondrej/php`), MySQL 8 on `127.0.0.1`, certbot. No Composer or Node on the server: CI builds `vendor/` and `public/build`.

```text
/var/www/platform/
  releases/<UTC timestamp>-<short sha>/   one folder per deploy, the newest five kept
  shared/.env                             the server's secrets, chmod 600, owned by deploy
  shared/storage/                         logs, sessions, cache, Content Studio images
  current -> releases/…                   what Nginx, the worker, and cron use
```

| File in `deploy/vps/` | Installed as |
|---|---|
| `nginx/platform.conf` | `/etc/nginx/sites-available/platform`, linked from `sites-enabled/` |
| `php/platform.conf` | `/etc/php/8.4/fpm/pool.d/platform.conf` (remove the stock `www.conf`) |
| `mysql/60-prasetya.cnf` | `/etc/mysql/mysql.conf.d/60-prasetya.cnf` |
| `systemd/platform-queue.service` | `/etc/systemd/system/platform-queue.service` |
| `cron/platform` | `/etc/cron.d/platform` (scheduler and nightly backup) |
| `sudoers/platform-deploy` | `/etc/sudoers.d/platform-deploy`, mode 440, checked with `visudo -cf` |
| `bin/platform-backup` | `/usr/local/sbin/platform-backup`, mode 755 |
| `nginx/sites.conf` | `/etc/nginx/sites-available/sites`, linked from `sites-enabled/` (static sites) |
| `nginx/static-site.conf` | `/etc/nginx/snippets/static-site.conf` |
| `nginx/satamu-soon.html` | `/var/www/html/satamu-soon.html` (shown while Satamu is closed, see `sites.conf`) |
| `nginx/hermes-api.conf` | `/etc/nginx/sites-available/hermes-api`, linked from `sites-enabled/` (loopback listener for the Hermes tunnel, ADR-0021) |
| `cloudflared/cloudflared-hermes.service` | `/etc/systemd/system/cloudflared-hermes.service`; its token in `/etc/cloudflared/hermes.env` (root, 600) |

Change a file in the repository first, then copy it to the server and reload the service (`nginx -t && systemctl reload nginx`, `systemctl reload php8.4-fpm`, `systemctl restart platform-queue`).

## Continuous deployment

`.github/workflows/ci.yml` has two jobs. `quality` runs every gate. `deploy` runs only on `main` (push or **Run workflow**), only after `quality` passes, and only while the repository variable `VPS_DEPLOY` is `on`.

### GitHub settings

Repo → **Settings → Secrets and variables → Actions**.

| Kind | Name | Value |
|---|---|---|
| Secret | `VPS_DEPLOY_SSH_KEY` | Private half of the CI key whose public half is in `/home/deploy/.ssh/authorized_keys` |
| Variable | `VPS_DEPLOY` | `on` once the first-time setup is done; anything else skips the job |

The host key is pinned in the workflow (`SHA256:aSNVMPmEQzjYpISPr2iAyZ+0EFKOOt5cRdgBP5rq8d4`). If the server is rebuilt, update it there.

### What a deploy does

1. Builds `vendor/` (`composer install --no-dev`) and `public/build` (Vite) on GitHub.
2. Over SSH: stops before copying anything if `shared/.env` is missing, PHP is older than 8.4.1, or a required extension is missing. Then it creates `releases/<new>/` as a hard-linked copy of the live release.
3. `rsync --delete` into the new folder only, so only changed files travel. rsync replaces a changed file with a new one, so the live release is never modified.
4. In the new folder: links `.env` and `storage` to `shared/`, `migrate --force`, the `ApplicationSeeder`, `PackageSeeder` (names and prices; availability is never changed), and `ContentBrandSeeder`, then `optimize`.
5. Switches `current` to the new folder in one rename, reloads PHP-FPM (drops the old release from opcache), runs `queue:restart` (systemd starts the worker again inside the new release), and deletes all but the newest five releases.
6. `/.env`, `/composer.json`, and `/vendor/autoload.php` must not answer 200, and `GET /api/v1/health` must answer 200.

A failure before step 5 leaves `current` untouched, so the live release keeps serving: fix the cause and run the workflow again. The half-built folder is removed by a later deploy's cleanup.

**Migrations run while the previous release still serves, and a rollback does not undo them.** Every migration must work with both the previous and the new code: add a column or table first, start using it in that release, and remove the old one only in a later release.

### Rollback

On the server as `deploy`, point `current` at the previous release:

```sh
cd /var/www/platform
ls -1d releases/*/ | sort -r | head -3       # newest first; the first one is live
ln -sfn releases/<previous> current.next && mv -T current.next current
sudo systemctl reload php8.4-fpm && php8.4 current/artisan queue:restart
```

The next push to `main` deploys again. Re-running an older CI run also works, but it builds again. Do not run `migrate:rollback` on production without a fresh backup: it can destroy payment evidence. Prefer a forward fix.

## First-time server setup

Once, as `ubuntu` with `sudo`. Each step is confirmed with the owner first.

1. **Packages:** `nginx`, `mysql-server`, `certbot`, `python3-certbot-nginx`, `rclone`, `librsvg2-bin` (post images), and from `ppa:ondrej/php`: `php8.4-fpm php8.4-cli php8.4-mysql php8.4-mbstring php8.4-xml php8.4-bcmath php8.4-intl php8.4-curl php8.4-zip php8.4-gd`.
2. **MySQL:** install `60-prasetya.cnf` and restart. Create the database `prasetya_platform` (`utf8mb4`) and a user `platform@localhost` with all privileges on it only. Generate its password on the server (`openssl rand -base64 30`) and put it straight into `shared/.env`.
3. **User and folders:** `adduser --disabled-password deploy`; `/var/www/platform/{releases,shared/storage}` owned by `deploy`; `shared/.env` mode 600. Put the CI public key in `/home/deploy/.ssh/authorized_keys` and add `deploy` to `AllowUsers` in `/etc/ssh/sshd_config.d/00-prasetya-hardening.conf`. Install the sudoers file.
4. **PHP-FPM:** install the pool, remove `www.conf`, `systemctl reload php8.4-fpm`.
5. **TLS:** once `dig +short platform.prasetyawebworks.id` answers `43.157.251.197`: `certbot certonly --nginx -d platform.prasetyawebworks.id` while the stock default site is still on. Check renewal with `certbot renew --dry-run`.
6. **Nginx:** install the vhost, remove `sites-enabled/default`, `nginx -t && systemctl reload nginx`.
7. **`shared/.env`:** the values under **Production environment**. The owner types the Duitku keys. `APP_KEY` is generated on the server: `php8.4 -r 'echo "base64:".base64_encode(random_bytes(32)).PHP_EOL;'`.
8. **CI:** create a key pair for CI (`ssh-keygen -t ed25519 -N '' -f deploy_ci`), set the private half with `gh secret set VPS_DEPLOY_SSH_KEY < deploy_ci` without printing it, delete the local copy, then `gh variable set VPS_DEPLOY --body on` and run the workflow.
9. **After the first deploy:** install the worker unit (`systemctl enable --now platform-queue`), the cron file, and the backup script. As `deploy` in `current/`: `php8.4 artisan platform:create-admin <username> "<name>"` (the owner chooses the password; the username cannot be changed later).
10. Verify as in the plan's **Verify** list, including a restore rehearsal.

## Static sites

prasetya-webworks (`prasetyawebworks.id`, `www` redirects to it; `prasetyawebworks.web.id` is the old address) and satamu-invitation (`satamu.prasetyawebworks.id`) are static Astro builds in `/var/www/sites/webworks` and `/var/www/sites/satamu`, owned by the `sites` user. Their own repositories deploy them (`VPS_SITES_SSH_KEY`, see each repository's `docs/deployment.md`).

Each key in `/home/sites/.ssh/authorized_keys` starts with `command="/usr/bin/rrsync -wo /var/www/sites/<site>",restrict`: it can only write into that folder, cannot read it back, and cannot run a command. Keep that prefix when replacing a key. Certificates: `certbot certonly --nginx --cert-name prasetyawebworks.web.id -d prasetyawebworks.web.id -d www.prasetyawebworks.web.id` and `certbot certonly --nginx -d satamu.prasetyawebworks.web.id`, renewed by the same timer.

## Production environment

`/var/www/platform/shared/.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_KEY=...                                # generated on the server
APP_URL=https://platform.prasetyawebworks.id
LOG_LEVEL=info
DB_DATABASE=prasetya_platform
DB_USERNAME=platform
DB_PASSWORD=...                            # generated on the server
SESSION_SECURE_COOKIE=true
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=600                   # above the longest content-ai job: images (90 s + 120 s) × 2 + 60 s
CONTENT_IMAGE_PROVIDER=kelontong           # post images (ADR-0022); none = template-only
CONTENT_IMAGE_API_KEY=...                  # the owner's platform-gambar key, typed on the server
CONTENT_IMAGE_RATIO=portrait               # 1024×1536; 4:5 and 2:3 are refused (probe, 2026-11-29)
PAYMENT_GATEWAY=duitku
DUITKU_ENVIRONMENT=sandbox                 # production only after the sandbox checks pass
DUITKU_MERCHANT_CODE=...
DUITKU_API_KEY=...
CORS_ALLOWED_ORIGINS=https://prasetyawebworks.id,https://prasetyawebworks.web.id,https://satamu.prasetyawebworks.id,https://satamu.prasetyawebworks.web.id
CONTENT_TEXT_PROVIDER=none                 # until the AI runbook's steps are done
CONTENT_HERMES_ENABLED=true                # the route is private (ADR-0021 §4); false is the kill switch
```

No proxy sits in front of Nginx, so Laravel trusts no forwarded headers (`bootstrap/app.php`). If one is ever added (for example Cloudflare's proxy on `platform`), trust only its addresses: that needs a decision first, because Duitku callbacks are checked by source IP.

The demo seeder refuses to run here. Satamu packages are created inactive and re-seeding never changes availability; activate them only with `php artisan platform:package-activate <code> --reason=...` after the prices are approved.

## Scheduler and worker

`/etc/cron.d/platform` runs `schedule:run` every minute as `deploy`: `platform:expire-stale` every five minutes and `platform:prune-idempotency` daily. Password reset mail is sent inline and webhook processing is synchronous.

`platform-queue.service` works the `content-ai` queue only (AI copy drafts). Check it with `systemctl status platform-queue` and `journalctl -u platform-queue`; failed jobs are in `php8.4 artisan queue:failed`.

## Duitku

The callback address is sent on each invoice: `APP_URL` plus `/api/v1/webhooks/duitku`, or `DUITKU_CALLBACK_URL`. It must be public HTTPS on port 443. Follow [`duitku-contract.md`](../api/duitku-contract.md).

## Satamu online payment

Satamu uses the same order and Duitku core ([ADR-0008](../decisions/0008-satamu-payment-activation.md)). Its frontend switches online payment on with the build variable `PUBLIC_PLATFORM_API_URL` (`satamu-invitation/docs/deployment.md`).

### Configuration checklist

| Setting | Production value |
|---|---|
| `PAYMENT_RETURN_URL_SATAMU` | `https://satamu.prasetyawebworks.id/order/status/` |
| `CORS_ALLOWED_ORIGINS` | includes `https://satamu.prasetyawebworks.id`, never a `localhost` origin |
| `PAYMENT_GATEWAY` / `DUITKU_*` | unchanged: Satamu shares the merchant project and callback URL |
| Satamu packages | inactive until the business approves names and prices |

### Rollout

1. Back up the database (see below).
2. Deploy the platform. Satamu packages stay inactive: check `curl -s 'https://platform.prasetyawebworks.id/api/v1/packages?application_code=SATAMU'` returns an empty `data`.
3. Deploy Satamu with `PUBLIC_PLATFORM_API_URL` unset and confirm the order form offers WhatsApp only.
4. Check CORS from the Satamu origin: `curl -si -X OPTIONS https://platform.prasetyawebworks.id/api/v1/orders -H 'Origin: https://satamu.prasetyawebworks.id' -H 'Access-Control-Request-Method: POST' | grep -i access-control-allow-origin`.
5. Staging or local with the fake gateway, then one Duitku sandbox payment from Satamu: callback, transaction check, return, status page, back office.
6. With the owner's approval only, activate each approved package and confirm the price:

   ```sh
   php artisan platform:package-activate SAT-SPESIAL --reason="Harga disetujui <tanggal, oleh>"
   ```

   The command shows code, brand, name, and price and asks for confirmation; the audit log records `package.activated` with the reason.
7. In satamu-invitation, set `PUBLIC_PLATFORM_API_URL: 'https://platform.prasetyawebworks.id'` in `.github/workflows/deploy.yml` and push to `main`.
8. Watch the first orders: Transaksi → Semua filtered by Satamu, Pengaturan → Log Gateway, Transaksi → Perlu Ditinjau, failed jobs, and the `operations` log.

### Rollback

1. Frontend first: set `PUBLIC_PLATFORM_API_URL: ''` in satamu-invitation's `deploy.yml` (or revert the commit that enabled it) and push to `main`. The order form returns to WhatsApp only.
2. Stop new orders: `php artisan platform:package-deactivate <code> --reason="..."` for each Satamu package.
3. Do not delete orders, payments, or webhook events. Callbacks, status checks, and reconciliation keep working for attempts already issued.
4. Roll back a platform release only as described under **Update and rollback**.

## Verify

```sh
curl -s https://platform.prasetyawebworks.id/api/v1/health
```

Then sign in, and on Pengaturan confirm the gateway shows credentials installed and the environment is right. Do not run a real transaction without an explicit decision by the owner: see M12.

## Back-office accounts

Users sign in with a username ([ADR-0009](../decisions/0009-single-access-users-username-login.md)), and any signed-in user manages the others in **Pengguna**. The command line is for the first account and for recovery when nobody can sign in. On the server as `deploy`, in `/var/www/platform/current` (`$PHP` is `/usr/bin/php8.4`):

```sh
$PHP artisan platform:list-users                       # username, name, status, last sign-in
$PHP artisan platform:create-admin <username> "<name>" # asks for the password twice
$PHP artisan platform:reset-password <username>        # new password, ends that user's sessions
```

The release that introduced usernames derived them from the old email addresses (the part before `@`, with `-2`, `-3`, … on collisions). Run `platform:list-users` after deploying it and give each person their username privately. There is no email password reset: another user sets a new password, or use `platform:reset-password`.

## Backup and restore

`/usr/local/sbin/platform-backup` runs nightly at 02:30 as root: a `mysqldump --single-transaction` and a tarball of `storage/app/private/content-assets/` into `/var/backups/platform` (mode 700), keeping the newest 7 of each. Content Studio images are files, not rows, so they are backed up with the database. Never serve that folder publicly.

**Off-server copy** (since 2026-11-29): Cloudflare R2 bucket `prasetya-platform-backups`, with `OFFSITE_REMOTE=r2:prasetya-platform-backups` in `/etc/platform-backup.env` (mode 600). The script only ever runs `rclone copy`, never `sync`.

- **Bucket:**
  - a bucket lock rule keeps every object for 30 days, so not even the server's key can delete or overwrite a backup in that time (a delete answers `ObjectLockedByBucketPolicy`);
  - a lifecycle rule deletes objects after 90 days.
- **Key:** an R2 *Object Read & Write* token for that bucket only, limited to the VPS address. R2 has no write-only permission, so the bucket lock is what protects old backups.
- **rclone remote** (`/root/.config/rclone/rclone.conf`, mode 600, typed by the owner on the server):
  - the remote is `[r2]`, with `type = s3`, `provider = Cloudflare`, `access_key_id`, `secret_access_key`, `endpoint = https://<account id>.r2.cloudflarestorage.com`, `acl = private`, `no_check_bucket = true`;
  - it also needs `no_head = true`. Ubuntu's rclone 1.60 checks each upload with `HEAD ?versionId=`, which R2 answers with 501. The upload itself already carries `Content-MD5`, which R2 verifies.
- **Rotate the key:** create a new token, rewrite the file the same way, run `platform-backup` once, then delete the old token.

Restore into a scratch database:

```sh
sudo mysql -e 'CREATE DATABASE prasetya_platform_restore_test'
gunzip -c /var/backups/platform/db-<stamp>.sql.gz | sudo mysql prasetya_platform_restore_test
```

**Restoration was proven on 2026-11-29**, from the local dump and again from the R2 copy (`rclone copy r2:prasetya-platform-backups/<file> /tmp/…`). Both restored 46 tables, including the sandbox payment, its webhook, and the audit rows. Repeat it after any schema-heavy release. Check the counts of `payments`, `webhook_events`, and `audit_logs`, open one transaction, and drop the scratch database afterwards.

After restoring production, payments confirmed since the backup are missing. Use Duitku's report and manual callback resend to replay them: duplicates are safe.

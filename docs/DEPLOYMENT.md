# Deploying on an Ubuntu VPS

Target: Ubuntu 24.04 LTS, Docker Engine with the Compose plugin, and one domain or subdomain (for example `engine.example.com`).

## 1. Server size

| Contacts | vCPU | RAM | Disk |
|---|---|---|---|
| Up to about 50,000 | 2 | 4 GB | 40 GB SSD |
| 100,000+ with daily campaigns | 4 | 8 GB | 80 GB SSD |

Sizing is based on the load test in `LOAD_TEST.md`: one 2-core machine sustained about 30 messages per second with simulated delivery and read webhooks at the same time.

MySQL's `innodb_buffer_pool_size` is set to 1 GB in `infrastructure/mysql/my.cnf`. On an 8 GB server you can raise it to 2 to 3 GB.

## 2. Prepare the server (as root)

```bash
apt update && apt -y upgrade
adduser deploy && usermod -aG sudo deploy

# Firewall: SSH, HTTP and HTTPS only. MySQL and Redis are never published by docker-compose.yml.
ufw default deny incoming
ufw default allow outgoing
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw enable

# Docker Engine + Compose plugin (official repository)
curl -fsSL https://get.docker.com | sh
usermod -aG docker deploy
```

Docker writes its own iptables rules for published ports, so ufw does not filter them. That is safe here because only nginx publishes ports (80 and 443). Do not add `ports:` to mysql or redis in production.

Also recommended:
- SSH key login only (`PasswordAuthentication no` in `/etc/ssh/sshd_config`)
- `apt install unattended-upgrades fail2ban`

## 3. DNS

Create an **A record** for your domain pointing to the VPS IP. Wait until `dig +short engine.example.com` returns that IP.

## 4. Install the application (as deploy)

```bash
sudo mkdir -p /opt/wme && sudo chown deploy: /opt/wme
cd /opt/wme
# upload the project here (git clone of your private repository, or scp of the release archive)
cp .env.example .env
nano .env    # fill in every REQUIRED value
```

Generate secrets:

```bash
openssl rand -base64 32   # run once each for DB_PASSWORD, DB_ROOT_PASSWORD, DB_BACKUP_PASSWORD, REDIS_PASSWORD
openssl rand -hex 32      # WHATSAPP_VERIFY_TOKEN
docker compose build backend
docker compose run --rm --no-deps backend php artisan key:generate --show   # paste into APP_KEY
```

Keep `APP_KEY` safe and never change it. It encrypts the stored WhatsApp access token, and a new key makes that token unreadable.

## 5. First deployment

```bash
infrastructure/scripts/deploy.sh        # builds images, migrates the database, starts everything
infrastructure/scripts/init-ssl.sh      # obtains the Let's Encrypt certificate and switches nginx to HTTPS
docker compose exec backend php artisan admin:create   # create the administrator (asks for name, email, password)
```

Then open `https://your-domain/login`.

**PHP dependency versions are pinned automatically.** On the first run, `deploy.sh` resolves them once inside the build image and writes `backend/composer.lock`. Commit that file, so every later build installs exactly the same versions. Every deploy also runs `composer audit` and prints a warning if a known security advisory affects an installed package.

**Alerts.** Set these in `.env` to be told when something breaks (checked every five minutes; you get one message when a problem starts and one when it clears):

- `ALERT_EMAIL`: needs the `MAIL_*` settings of any SMTP provider.
- `ALERT_WEBHOOK_URL`, or as well: a Slack incoming webhook, Discord webhook or Google Chat space webhook.

**Settings > System health** shows the same checks.

**Keep a copy of `.env` in a password manager.** Above all keep `APP_KEY`: the stored WhatsApp token is encrypted with it, and a restored database can't read the token without the same key.

## 5b. Connect WhatsApp (use a new Meta app for this engine)

1. Go to developers.facebook.com and create an app of type **Business**, then add the **WhatsApp** product. Add and verify your number in WhatsApp > API Setup, and add a payment method.
2. Fill in `.env`:
   - `META_APP_ID` and `META_APP_SECRET` (App settings > Basic)
   - a new `WHATSAPP_VERIFY_TOKEN`
   - `WHATSAPP_GRAPH_VERSION=v27.0`
   - `WHATSAPP_HTTP_FAKE=false`

   Then run `infrastructure/scripts/deploy.sh`.
3. Create the access token:
   1. Open Business settings > Users > System users and add a user with the **Admin** role.
   2. Assign it the app and the WhatsApp account, both with full control.
   3. Generate a token with expiry **Never** and the permissions `whatsapp_business_messaging` and `whatsapp_business_management`.
4. Set up the webhook. In WhatsApp > Configuration, paste the callback URL and the verify token shown on the dashboard's **WhatsApp connection** page, then click **Verify and save**. Subscribe to these fields:
   - `messages`
   - `message_template_status_update`
   - `message_template_quality_update`
   - `template_category_update`
   - `phone_number_quality_update`
   - `account_alerts`
   - `business_capability_update`
5. Connect the number. On the WhatsApp connection page, enter the WABA ID, the phone number ID and the token. The server checks all three with Meta, subscribes the app and syncs your templates.
6. Click **Send a test** and send an approved utility template to your own phone. The dialog shows Accepted → Sent → Delivered → Read as Meta's webhooks arrive. If it stops at Accepted, the webhook is not reaching the server: check step 4 and the nginx logs.

## 5c. Before your first real campaign

1. Send a test from the WhatsApp connection page and confirm it reaches Delivered and Read.
2. Create a small segment (for example a group with your own numbers) and run a campaign to it end to end.
3. Optionally set `WHATSAPP_PRICE_*` from Meta's rate card so the review step shows an estimate.
4. Start with the default speed (20 messages per second) and raise it on the connection page only while quality stays green.

The scheduler runs `campaigns:reconcile` every five minutes: it closes sends interrupted by a worker restart (never re-sending them) and re-queues jobs lost if Redis restarts.

## 6. Scheduled jobs on the host (crontab -e as deploy)

```cron
# Daily database and storage backup at 02:30 UTC
30 2 * * * /opt/wme/infrastructure/scripts/backup.sh >> /var/log/wme-backup.log 2>&1
# Certificate renewal check, daily
17 3 * * * /opt/wme/infrastructure/scripts/renew-ssl.sh >> /var/log/wme-ssl.log 2>&1
```

Application schedules run inside the `scheduler` container and need no host cron:
- account refresh every 15 minutes, template sync hourly;
- `campaigns:reconcile` and `system:check` every 5 minutes;
- campaign report refresh daily.

`backup.sh` records each successful backup in the app, so the Backups health check (and its alert) notices when backups stop.

Copy `/var/backups/wme` off the server as well, for example with `rclone` to object storage. A backup kept only on the VPS disk is lost if the VPS is lost.

## 7. Updating

```bash
cd /opt/wme && git pull     # or upload the new release
infrastructure/scripts/deploy.sh
```

`deploy.sh` runs migrations once, then calls `horizon:terminate`. Workers finish their current jobs and restart on the new code, so no in-flight send is cut off.

## 8. Restore drill (do this once after going live)

```bash
infrastructure/scripts/backup.sh
infrastructure/scripts/restore.sh /var/backups/wme/db-<stamp>.sql.gz /var/backups/wme/storage-<stamp>.tar.gz
```

`restore.sh` stops the workers and scheduler, asks you to type the database name, restores, re-runs migrations and restarts the workers.

## 9. Operations

| Task | Command |
|---|---|
| Container status and health | `docker compose ps` |
| Logs (rotated at 10 MB × 5 files per container) | `docker compose logs -f backend campaign-worker webhook-worker` |
| Queue dashboard | `https://your-domain/horizon` (signed-in administrator only) |
| Health check | `curl https://your-domain/api/v1/health` |
| Reset the admin password | `docker compose exec backend php artisan admin:create --reset` |
| Recover stuck campaigns now (also runs every 5 minutes) | `docker compose exec backend php artisan campaigns:reconcile` |
| Run the test suite | `infrastructure/scripts/test.sh` (development stack, never sends real messages) |

## 10. Development on your own computer

```bash
cp .env.example .env   # set DOMAIN=localhost, any passwords, and an APP_KEY
docker compose -f docker-compose.yml -f docker-compose.dev.yml up --build
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec backend composer install
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec backend php artisan migrate
docker compose -f docker-compose.yml -f docker-compose.dev.yml exec backend php artisan admin:create
```

Open http://localhost:8080. Code changes reload automatically: Next.js hot reload, and PHP reads files on each request.

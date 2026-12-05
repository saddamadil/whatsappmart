# Operations runbook

What to do when something goes wrong. Run commands from the project folder on the VPS (for example `/opt/wme`). Daily use is in `ADMIN_GUIDE.md`.

## Health checks and alerts

`php artisan system:check` runs every five minutes (scheduler container). Results appear in **Settings > System health**. If `ALERT_EMAIL` or `ALERT_WEBHOOK_URL` is set, you get one message when a check starts failing and one when it recovers.

To run the checks now:

```
docker compose exec backend php artisan system:check
```

| Check | When it warns | What to do |
|---|---|---|
| Database / Redis | Unreachable | `docker compose ps`; `docker compose restart mysql` or `redis`; check `docker compose logs mysql` |
| Queue workers | No Horizon worker, or one group missing | `docker compose up -d campaign-worker webhook-worker`; check `docker compose logs campaign-worker` |
| Queue backlog | Over 20,000 webhooks waiting | Webhooks arrive faster than they're processed. Raise `HORIZON_WEBHOOK_WORKERS` (for example to 4) in `.env`, then `infrastructure/scripts/deploy.sh` |
| Failed jobs | Any in the last hour | Open `/horizon`, Failed jobs, and read the exception. Retry from there once the cause is fixed |
| Webhook processing | Events waiting over 15 minutes | Usually workers were down. `campaigns:reconcile` reprocesses them every five minutes; check workers |
| WhatsApp number | Token error, blocked, red quality, or not refreshed | Token: replace it on the WhatsApp connection page. Blocked or red: check WhatsApp Manager and pause marketing |
| Campaigns | Paused by the engine, or no progress for 30 minutes | Read the pause reason on the campaign. No progress is usually Meta's 24-hour limit (the campaign page says so) |
| Disk space | Under 15% free (critical under 5%) | `docker system prune` (old images), check `/var/backups/wme` retention, check log sizes |
| Backups | None recorded, or older than 26 hours | Check the cron entry and `/var/log/wme-backup.log` |

## Everyday commands

| Task | Command |
|---|---|
| Status of all containers | `docker compose ps` |
| Logs | `docker compose logs -f --tail=200 backend campaign-worker webhook-worker` |
| Queue dashboard | `https://your-domain/horizon` (signed-in administrator) |
| Run the safety net now | `docker compose exec backend php artisan campaigns:reconcile` |
| Restart workers (finish current jobs first) | `docker compose exec campaign-worker php artisan horizon:terminate` (Docker restarts them) |
| Deploy an update | `git pull && infrastructure/scripts/deploy.sh` |
| Back up now | `infrastructure/scripts/backup.sh` |
| Restore | `infrastructure/scripts/restore.sh /var/backups/wme/db-<stamp>.sql.gz [storage-<stamp>.tar.gz]` |
| Reset the admin password | `docker compose exec backend php artisan admin:create --reset` |

## Situations

### A campaign isn't moving

1. Open the campaign. A blue bar means Meta's 24-hour limit is reached: the rest goes out automatically, so nothing needs doing. A yellow bar gives the pause reason.
2. Check **Settings > System health** for workers.
3. Run `campaigns:reconcile`. It re-queues anything a crashed worker left behind and never re-sends a message whose outcome is unknown.

### Delivered and read counts stopped updating

Webhooks aren't arriving or aren't being processed.

1. In Meta's app dashboard, go to WhatsApp > Configuration and check the callback URL is verified and the `messages` field is subscribed.
2. Run `docker compose logs nginx | grep webhooks`. 200 responses mean they arrive. 401 means `META_APP_SECRET` doesn't match the app.
3. Check the Queue backlog check and the webhook worker.

### The access token expired (error 190)

Campaigns pause by themselves. Generate a new system user token in Business settings, paste it on the **WhatsApp connection** page (**Replace**), then **Resume** each paused campaign.

### Meta paused or rejected a template

Campaigns using it pause with the reason shown. Fix the template in WhatsApp Manager or pick another, then duplicate the campaign.

### Restoring after data loss

1. Read the newest checksums file and run `sha256sum -c` on the backup.
2. Run `restore.sh` (it stops the workers, restores, migrates, restarts).
3. Use the same `APP_KEY` as before, or the stored WhatsApp token can't be decrypted. If the key is lost, restore anyway and paste the token again on the WhatsApp connection page.
4. Run `campaigns:reconcile`.

The drill on 5 Dec 2026 restored about 106,000 contacts and 234,000 campaign recipients in 62 seconds on a 2-core machine.

### Moving to a bigger server

Back up, copy the backup and `.env` to the new server, install (`DEPLOYMENT.md`), restore, then point DNS. Raise `innodb_buffer_pool_size` in `infrastructure/mysql/my.cnf` to about 40% of RAM, and adjust `HORIZON_SEND_WORKERS` and `HORIZON_WEBHOOK_WORKERS` (see `LOAD_TEST.md`).

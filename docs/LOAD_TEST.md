# Load test, 5 Dec 2026

Covers spec section 17 (load tests): 100,000 contacts, large imports, campaign preparation, Redis queue processing, webhook bursts and reporting queries.

## Setup, and what it means for your server

- **Machine:** 2 vCPU, 7 GB RAM, MySQL 8.0 (1 GB buffer pool, as in `infrastructure/mysql/my.cnf`), Redis, PHP 8.3-FPM, nginx, Next.js.
- **Same services, not containers:** these are the same services the Docker stack runs, installed directly. Docker images could not be downloaded in the build environment. The code, configuration, queue layout and nginx rules are the production ones.
- **Workers as in production:** two Horizon processes, `--environment=campaign` (up to 5 send workers) and `--environment=webhooks` (2 workers).
- **Mock transport:** sends went through the mock Meta API (`WHATSAPP_HTTP_FAKE=true`), so no network time to Meta is included.
- **Simulated Meta webhooks:** a script played Meta. For every message sent it posted a signed "delivered" webhook through nginx, and "read" for half of them, from 24 parallel connections, while sending was running.
- **Read the results as a lower bound.** Everything shared 2 cores and the machine was overloaded throughout (load average 14). A 4 vCPU server, as `DEPLOYMENT.md` recommends for 100,000+ contacts, has twice the CPU. Meta's default ceiling is 80 messages per second per number anyway.

## Results

### Contacts and import (Phase 2)

- 100,000-row CSV imported in 24.3 s (4,113 rows/s), with duplicates and invalid numbers reported row by row.
- Test database: 105,956 contacts, of which 101,717 opted in.

### Campaign to 101,715 recipients

| Step | Result |
|---|---|
| Review (every check, counts, samples) | 0.62 s |
| Audience snapshot (105,956 rows: 101,715 to send, 4,241 left out with reasons) | under 10 s from launch to first message |
| Sending, average over the whole run | 29 messages/s (100,592 sent in 57 minutes) |
| Sending after the fixes below, with webhooks arriving at the same time | 29 to 31 messages/s |
| Graceful worker restarts during sending | 3, with no message lost or sent twice |

### Integrity after the run (checked in the database)

| Check | Result |
|---|---|
| Contacts who received the message twice | 0 |
| Duplicate WhatsApp message ids | 0 |
| Opted-out, unconsented or suppressed contacts messaged | 0 |
| Duplicate recipient rows | 0 |
| Delivery events stored twice | 0 |
| Final report against messages | 100,592 sent, 100,388 delivered, 50,194 read (exactly what the simulator sent) |

### Webhooks

| Measure | Result |
|---|---|
| Signed webhooks posted through nginx | 150,582 |
| Accepted (HTTP 200) | 150,582 (100%), none rejected or lost |
| Processing while sending at full speed | 21 events/s (CPU shared with sending) |
| Processing with nothing else running, 2 workers | 100 events/s |
| Processing with nothing else running, 4 workers | 110 events/s (CPU-bound on 2 cores) |

Webhooks are stored first and processed from the queue, so a burst never loses events. When they arrive faster than they're processed, delivered and read figures lag and then catch up. On this machine a backlog of 60,000 cleared in about 10 minutes after sending ended.

### Reports and history on 1,011,103 messages

| Endpoint | Before tuning | After tuning |
|---|---|---|
| Message history, first page or page 150 | 5.2 s | 0.03 s |
| Message history, search by name | 4.0 s | 0.09 s |
| Message history, status filter | 0.03 s | 0.03 s |
| Reports, 30 days | 1.3 s | 0.6 s |
| Reports, 90 days | 2.9 s | 1.7 s |
| Dashboard, 30 days | n/a | 0.5 s |
| Dashboard, 90 days | 4.3 s | 0.9 s |
| Campaign report (101,715 recipients) | 0.4 s warm | 0.4 s |
| Campaign recipients, filtered page | 0.15 s | 0.15 s |
| Message history CSV export, 206,368 rows | n/a | 4.8 s (keyset paging, constant memory) |

### Backup and restore drill

| Step | Result |
|---|---|
| Backup during the live campaign (consistent snapshot, read-only backup user) | 9.5 s, 6.2 MB compressed, checksum verified |
| Restore into a fresh database | 62 s |
| Static tables (contacts, consents, segments, templates, users, migrations) | Identical row counts |
| WhatsApp token in the restored copy | Decrypts with the same `APP_KEY` |

## Problems found and fixed

1. **Deadlocks between send and webhook workers.**
   - Inserting a message takes a shared lock on its campaign row (the foreign key). Updating that campaign's counters in the same transaction made concurrent workers wait on each other.
   - 5,367 deadlocks occurred in the first 10 minutes; each was retried, wasting CPU. 1,123 sends were accepted by the mock Meta but couldn't be saved.
   - **Fix:** counters are now updated in their own statement after each commit. There have been 0 deadlocks since.
   - The 1,123 were closed by `campaigns:reconcile` as "interrupted" and never re-sent. The end-of-campaign report counts them as failed.
2. **A message Meta accepted could look unsent if saving failed.** The recipient is now marked sent with Meta's message id in the error text, the event is logged as critical, and it is never re-sent. A test covers this.
3. **Horizon would have filled Redis at production speed.**
   - Horizon kept a 2.6 KB record of every finished job for 60 minutes. At 80 sends/s plus webhooks, that alone would exceed Redis' 512 MB cap, and queueing would fail.
   - **Fix:** the high-volume jobs are left out of the job history (they still count in metrics) and the history keeps 5 minutes.
   - The Redis cap is raised to 1 GB. Peak during this test was 240 MB, with a 60,000-event webhook backlog. The health check warns at 85%.
4. **The reconcile command re-queued webhook events that were just waiting in a backlog,** doubling work. It now retries waiting events only when the queue is empty, meaning their jobs were really lost.
5. **Slow history and report queries at 1M messages.**
   - MySQL chose to hash-join the small campaigns table, scanning every message.
   - **Fix:** the page of messages is fetched first and names are looked up for those 50 rows.
   - A covering index serves the dashboard and report totals.
   - Search finds matching contacts first.
   - The count stops at 10,000 ("10,000+").

## Sizing guidance

| Setting | 2 vCPU / 4 GB | 4 vCPU / 8 GB (recommended for 100k+) |
|---|---|---|
| `HORIZON_SEND_WORKERS` | 5 (default) | 5 |
| `HORIZON_WEBHOOK_WORKERS` | 2 (default) | 3 to 4 |
| `innodb_buffer_pool_size` (`infrastructure/mysql/my.cnf`) | 1 GB | 2 to 3 GB |
| Messages per second to configure (WhatsApp connection page) | up to 20 to 30 | up to 60 to 80 (Meta's default ceiling is 80) |
| Time for a 100,000-message campaign | about 1 hour | about 25 to 60 minutes |

The 4 vCPU figures are an estimate from the 2 vCPU measurements; they were not measured. Workers never send faster than the speed you set and Meta's limits; more workers only make sure the server can keep up with that speed.

## How to rerun

The test scripts are in `infrastructure/loadtest/` (Meta simulator and progress monitor). Run them only against a stack with `WHATSAPP_HTTP_FAKE=true`.

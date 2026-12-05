# Implementation plan

The work is built in the six phases from the specification, in order. Each phase ships backend and frontend together, migrations and tests run after every database change, and nothing is called done until it has been tested.

| Phase | Scope | Status |
|---|---|---|
| 1. Foundation | Repository, Docker, Laravel, Next.js, MySQL, Redis, admin auth, all migrations | **Done** (4 Dec 2026) |
| 2. Contact CRM | Import (CSV/XLSX), phone normalization, duplicates, groups, tags, custom fields, consent, suppression, search, export | **Done** (4 Dec 2026) |
| 3. WhatsApp integration | Meta configuration, Cloud API client, coexistence check, encrypted credentials, template sync, webhooks, connection test | **Done** (4 Dec 2026) |
| 4. Campaign engine | Segment builder, 4-step wizard, personalization, validation, audience snapshot, manual launch, queues, rate limiting, pause/resume/cancel | **Done** (5 Dec 2026) |
| 5. Reporting and inbox | Message history, delivery events, read receipts, failures, conversations, analytics, exports | **Done** (5 Dec 2026) |
| 6. Production | Security audit, load tests (100k contacts, webhook bursts), tuning, VPS deployment, SSL, monitoring, backup/restore drill, final report | **Done** (5 Dec 2026); VPS deployment is verified by you on first deploy (FINAL_REPORT.md) |

## Phase 1 task list

- [x] Audit: new standalone project, separate from the matrixai.store PHP CRM
- [x] Architecture assessment, ER diagram, directory structure (`docs/`)
- [x] Laravel 13 backend with Sanctum 4 (SPA cookie sessions) and Horizon 5
- [x] MySQL 8 and Redis configuration (sessions, cache and queues in Redis)
- [x] All tables from spec section 6 as reversible migrations with foreign keys, indexes and unique constraints
- [x] Eloquent models, enums and the campaign state machine (allowed transitions)
- [x] Access token encrypted at rest (`encrypted` cast) and hidden from serialization
- [x] Admin auth: login, logout, me; per-email and per-IP throttling; generic error messages; audit log
- [x] No public registration; `php artisan admin:create` with a strong-password policy and `--reset`
- [x] Security headers, strict CORS, CSRF on the SPA, JSON error envelope
- [x] Horizon pools per queue (6 queues), separate campaign and webhook worker containers
- [x] Health endpoint (database and Redis) for Docker health checks
- [x] Dashboard stats API computed from stored records (no estimates or mock data)
- [x] Next.js 16 frontend: login, app shell with 10-item navigation, dashboard, settings, honest "not built yet" screens for later phases
- [x] Docker Compose (production and development), Dockerfiles, nginx (HTTP to HTTPS, ACME), MySQL least-privilege users, Redis persistence
- [x] Deploy, SSL, backup, restore and test scripts
- [x] Automated tests: 26 tests, 84 assertions, on MySQL 8

## Phase 2 plan (done; results in PROGRESS.md)

1. Add `giggsey/libphonenumber-for-php` (E.164 normalization and validation) and `openspout/openspout` (streaming XLSX/CSV reader for 100k rows).
2. Import flow: upload → preview of the first 20 rows → field mapping → `ImportContactsJob` in chunks of 1,000, with `checkpoint_row` so imports resume, and an error report CSV.
3. Duplicate policy (skip or update empty fields). An import never creates consent and never clears an opt-out.
4. Contacts API with server-side pagination, filtering and search; contact detail with consent history; archive.
5. Groups, tags and custom fields CRUD with bulk assignment; suppression list management.
6. Export (CSV, streamed) with an audit log entry.
7. Tests: phone normalization, duplicate detection, import resume, consent and suppression rules, plus a 100,000-row import load test.

## Phase 3 plan (done; results in PROGRESS.md)

1. Set `WHATSAPP_GRAPH_VERSION` to the current Graph API version and verify every endpoint used against Meta's documentation for that version.
2. `WhatsAppService`: `sendTemplateMessage`, `sendMediaTemplateMessage`, `sendTextMessage`, `getTemplates`, `syncTemplates`, `getAccountStatus`, `verifyWebhook`, `processWebhook`. Build it on Laravel's HTTP client with a mock transport in development and tests.
3. Connection screen: manual setup (WABA ID, phone number ID, system-user token, validated live) and an optional Embedded Signup. Read the portfolio messaging limit (`whatsapp_business_manager_messaging_limit`), quality rating and throughput.
4. Coexistence eligibility checklist for an existing WhatsApp Business app number.
5. Template sync (scheduled and on demand) with status, category, language, components and quality.
6. Webhook receiver: signature check on the raw body, store and deduplicate, then process on the `webhooks` queue. Handles status updates (out-of-order safe), inbound messages and media, interactive replies, and STOP keywords (opt-out plus suppression).
7. Connection test: send a template to the administrator's own number.
8. Tests: signature validation, duplicate webhooks, out-of-order statuses, opt-out keywords, template parameter validation. Every test uses mocked HTTP; no real messages are sent.

## Phase 4 plan (done; results in PROGRESS.md)

1. Segment builder: an AND/OR rule tree compiled to SQL over every filter in spec section 8, with preview and count. Suppressed, invalid and non-consenting contacts are always excluded.
2. Four-step wizard:
   - Audience
   - Template (approved only), using the template builder from Phase 3
   - Personalization: map variables to contact fields or custom fields, preview sample recipients, flag missing values
   - Review: totals, every exclusion reason (including US marketing), account health, live capacity and estimated charges
3. State machine with every transition audited. Launch uses an idempotency key and a row lock.
4. Launch flow:
   1. `PrepareCampaignJob` revalidates consent and builds the audience snapshot with chunked `INSERT ... SELECT`.
   2. `CreateRecipientBatchJob` splits recipients into batches.
   3. `SendWhatsAppMessageJob` sends each message.
5. Sending limits: a Redis limiter for messages per second per account, and a rolling 24-hour unique-recipient counter checked against the live Meta limit. Retries use exponential backoff and jitter on `message-retry`, with a dead-letter list.
6. Pause, resume and cancel. Cancel stops new sends; messages already sent still receive their statuses.
7. Tests: launch idempotency, duplicate-send protection, limiter behaviour, pause/resume/cancel, and preparation of 100,000 recipients.

## Phase 5 plan (done; results in PROGRESS.md)

1. Inbox: conversation list (unread, last message, 24-hour window state), thread view with delivery ticks, reply with text inside the window or a template outside it, assign status (open, done).
2. Message history: `GET /messages` and `/messages/{id}` with filters (campaign, status, direction, date), event timeline from `message_events`.
3. Reports: campaign comparison (delivered, read, reply and opt-out rates), failures by error code, trends by day, best send hour; `GenerateCampaignReportJob` on the analytics queue writes daily rollups so reports stay fast at 100,000+ messages.
4. Exports: campaign recipients and results as CSV (password re-confirmation, like contact export).
5. Live updates: decided against Reverb. The inbox refreshes every 4 to 5 seconds and the campaign monitor every 3, which is enough for one administrator (see ARCHITECTURE.md).
6. Tests: report queries on 100,000 messages, inbox window rules, reply sending with mocked HTTP.

## Phase 6 plan (done; results in PROGRESS.md, SECURITY.md, LOAD_TEST.md, FINAL_REPORT.md)

1. Security review: dependency audit (composer audit, npm audit), headers and CSP check, session and CSRF settings, rate limits, file upload limits, secrets handling, least-privilege MySQL users, Horizon dashboard access.
2. Load tests on the full Docker stack: 100,000-contact campaign end to end in mock mode, webhook bursts at Meta's peak rates, report queries on 1,000,000 messages; tune worker counts, PHP-FPM and MySQL buffers from the results.
3. Monitoring: health endpoint checks, failed-job and queue-depth alerts, disk and backup-age checks, log rotation review.
4. Backup and restore drill with the scripts, timed and documented.
5. Final documentation: administrator guide (daily use), operations runbook, final status report.

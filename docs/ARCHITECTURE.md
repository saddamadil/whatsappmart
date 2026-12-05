# Architecture assessment

Private WhatsApp Marketing Engine: one administrator, manual segmented campaigns to 50,000 to 100,000+ contacts, sent through the official Meta WhatsApp Cloud API.

## 1. Repository audit (starting point)

- This is a new project. It does not share code or a database with the existing PHP WhatsApp AI CRM (matrixai.store), which stays on Hostinger shared hosting.
- Nothing was overwritten. The Laravel 13 skeleton (v13.11.0) is the backend base. The Next.js frontend is generated fresh.
- Target host: an Ubuntu LTS VPS running Docker Compose. Shared hosting cannot run Redis, Horizon workers or Docker, so it is out of scope.

## 2. Platform facts that shape the design (checked December 2026)

| Fact | Design consequence |
|---|---|
| Messaging limits are set per **business portfolio**, not per number, since 7 Oct 2025. Tiers are 250, 2,000, 10,000, 100,000 or unlimited unique users per rolling 24 hours. They are read from the `whatsapp_business_manager_messaging_limit` field. | The limiter reads the live tier from Meta and never assumes a fixed tier. Sending stops when the rolling 24-hour unique-recipient count reaches the tier. |
| Meta does **not deliver marketing-category templates to US (+1) recipients**. This has been in place since 1 Apr 2025 (error 131049) and is still in Meta's docs as of Nov 2026. Utility, authentication and service messages still deliver. | Campaign validation flags +1 recipients when the template category is MARKETING and excludes them by default. The setting is configurable so it can be turned off if Meta lifts the pause. |
| The Cloud API default throughput is 80 messages per second per number. Coexistence numbers are limited to 20 per second. | Throughput (messages per second) is configurable per account. It is enforced by a Redis rate limiter that is independent of worker count. |
| Coexistence (WhatsApp Business app + Cloud API on one number) needs Business app 2.24.17+ and real activity history, and is onboarded through Embedded Signup. Some countries are excluded. | Phase 3 adds an eligibility checklist and Embedded Signup. Manual connection (WABA ID, phone number ID, system-user token) is always available. |
| Template messages are required outside the 24-hour customer service window. | The campaign wizard only offers APPROVED templates and validates parameter counts per component. |

## 3. Runtime components

```
                    HTTPS (443)
                        |
                    [ nginx ]  TLS, security headers, rate limits, raw-body passthrough
           /------------+-------------+------------------\
   /  (Next.js)   /api, /sanctum   /webhooks/whatsapp    /horizon (admin only)
       |                |                 |
  [frontend]       [backend: php-fpm Laravel 13]
                        |           \
                   [MySQL 8.4]    [Redis 7]  queues, cache, rate limiter, rolling-24h counters
                                     |
       [campaign-worker: Horizon]  queues campaign-control, whatsapp-send, message-retry, analytics, imports
       [webhook-worker:  Horizon]  queue webhooks (separate container, so sending never starves status updates)
       [scheduler]                 schedule:work (template sync, health checks, limit refresh, report rollups)
```

- **Modular monolith.** One Laravel codebase, split by domain under `app/Services/*` (WhatsApp, Campaigns, Contacts, Segmentation, Analytics). It runs as separate processes: php-fpm, two Horizon worker pools and the scheduler. There are no microservices.
- **Same-origin SPA authentication.** nginx serves the Next.js app and the Laravel API on one domain. Laravel Sanctum uses **cookie session auth** (httpOnly session cookie plus XSRF token), so no API token is ever stored in browser JavaScript. CORS is closed to all other origins.
- **Webhook path.** `POST /webhooks/whatsapp` verifies `X-Hub-Signature-256` against the raw body and stores the event under a unique `event_hash`. It returns 200 at once and dispatches `ProcessWebhookJob` to the `webhooks` queue. Out-of-order statuses are handled with a monotonic status rank (sent < delivered < read; failed is terminal).
- **Campaign path.** The flow is launch (idempotency key plus row lock) → `PrepareCampaignJob` (audience snapshot into `campaign_recipients`, consent and suppression revalidated) → `CreateRecipientBatchJob` → `SendWhatsAppMessageJob`. Every send passes the account rate limiter and the rolling 24-hour unique-recipient counter, and checks the campaign status before each send, so pause and cancel take effect immediately.
- **Secrets.** These include the Meta app secret, verify token, APP_KEY and DB passwords. They live only in the server `.env` file. The access token is stored encrypted with Laravel's encrypter (`encrypted` cast) and is never returned by the API or logged.

## 4. Technology versions (resolved December 2026)

| Layer | Choice | Notes |
|---|---|---|
| PHP | 8.3+ (container: 8.4-fpm) | Laravel 13 requires ^8.3 |
| Backend | Laravel 13.x, Sanctum 4.x, Horizon 5.x | Reverb not used: for one administrator, the inbox and campaign screens refresh every 3 to 5 seconds, which avoids running and securing a separate WebSocket server. The spec asks for Reverb only "where real-time updates are needed". |
| Frontend | Next.js (App Router) + React + TypeScript, Tailwind CSS, shadcn/ui, Recharts, React Hook Form, Zod, TanStack Query | TanStack Query adds server-state caching and polling. It is not in the spec but is standard with this stack. |
| Database | MySQL 8.4 LTS | utf8mb4, InnoDB, strict mode |
| Cache and queues | Redis 7 with AOF persistence | |
| Proxy | nginx stable | |

## 5. Scale notes (100,000+ contacts)

- Contacts are only ever served paginated, filtered and searched on the server. The frontend never loads the full list.
- Indexes cover phone (unique), status, country/state/city, source, company, created_at and email. Consent lookups use `(contact_id, captured_at)`.
- Imports are chunked (1,000 rows per job). Progress is stored in `contact_imports`, and the row offset is checkpointed so a failed import resumes where it stopped.
- The audience snapshot is built with `INSERT ... SELECT` in chunks rather than PHP loops. `campaign_recipients` is unique on `(campaign_id, contact_id)`.
- Reports read pre-aggregated counters on `campaigns`, kept current by the status processor. Detailed rows are only read when drilling down.

## 6. Risks and how they are handled

| Risk | Mitigation |
|---|---|
| Duplicate sends after a retry or a worker crash | Unique `(campaign_id, contact_id)` recipient rows. A status check before each send. Meta message ID stored before the job finishes. Retries only for transient errors. |
| Sending beyond the Meta tier | Rolling 24-hour unique-recipient counter in Redis, checked atomically before each send. The live tier is refreshed from Meta. |
| Marketing to people without consent | Launch revalidates consent and suppression. Imports never create consent. An opt-out keyword in an inbound message suppresses the number immediately. |
| Webhook bursts | Persist and acknowledge quickly. A separate webhook worker pool handles processing. Dedupe by event hash and by WhatsApp message ID. Webhooks have their own nginx limit (500 r/s, burst 2,000), so the API's 20 r/s limit never rejects Meta's bursts. |
| Token leakage | Encrypted at rest. Never serialized in API resources. Log context is scrubbed. |

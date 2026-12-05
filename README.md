# WhatsApp Marketing Engine (private)

A private tool for one administrator. It runs manually launched, segmented WhatsApp campaigns to 50,000 to 100,000+ contacts, sent only through the official Meta WhatsApp Cloud API. It has no client sign-up, tenants, billing or resale features.

**Status: all six phases are complete and tested** (148 automated tests; a 101,715-recipient load test with simulated Meta webhooks). Two things can only be proven on your server: the Docker stack on the VPS and live calls to Meta. `docs/FINAL_REPORT.md` has the status against the specification and a first-deploy checklist that verifies both.

## Stack

| Layer | Technology |
|---|---|
| Frontend | Next.js 16 (App Router), React 19, TypeScript, Tailwind CSS 4, shadcn/ui-style components on Radix, TanStack Query, React Hook Form, Zod, Recharts, Bootstrap Icons |
| Backend | PHP 8.3+ (container 8.4), Laravel 13, Sanctum 4 (cookie sessions), Horizon 5 |
| Data | MySQL 8.4, Redis 7 (queues, cache, sessions, rate limiters) |
| Infrastructure | Docker Compose, nginx (TLS via Let's Encrypt), Ubuntu LTS |

## Directory structure

```
whatsapp-marketing-engine/
├── backend/                        Laravel API, workers, scheduler
│   ├── app/
│   │   ├── Console/Commands/       admin:create
│   │   ├── Enums/                  CampaignStatus (state machine), ConsentStatus, ContactStatus
│   │   ├── Http/Controllers/Api/V1/ Auth, Dashboard, Health, Contacts, Consent, Import, Export,
│   │   │                           Bulk, Groups, Tags, Custom fields, Suppression
│   │   ├── Http/Controllers/Webhooks/  WhatsApp webhook (signature check, store once, queue)
│   │   ├── Http/Middleware/        SecurityHeaders
│   │   ├── Http/Requests/          Form requests
│   │   ├── Models/                 24 Eloquent models
│   │   ├── Jobs/                   ImportContactsJob, ProcessWebhookJob, UpdateMessageStatusJob,
│   │   │                           RefreshWhatsAppAccountJob, SyncTemplatesJob, PrepareCampaignJob,
│   │   │                           CreateRecipientBatchJob, SendWhatsAppMessageJob, GenerateCampaignReportJob
│   │   ├── Services/               Audit, Analytics, Contacts (phone normalizer, consent, import,
│   │   │                           spreadsheet reader, filters), WhatsApp (Graph client, mock transport,
│   │   │                           template builder, account manager, webhook processors), Segmentation (rule
│   │   │                           compiler), Campaigns (audience, personalization, send limiter, lifecycle),
│   │   │                           Inbox (replies within Meta's rules), Analytics (reports)
│   │   └── Support/ApiResponse.php Consistent JSON envelope
│   ├── config/horizon.php          One supervisor per queue; campaign and webhook pools separated
│   ├── config/whatsapp.php         Graph version, app secret, US marketing rule, opt-out keywords
│   ├── database/migrations/        22 reversible migrations
│   ├── routes/api.php              /api/v1
│   └── tests/                      Feature + Unit (run on MySQL)
├── frontend/                       Next.js admin dashboard
│   ├── app/login/                  Sign-in
│   ├── app/(app)/                  Signed-in area: dashboard, contacts (list, detail, imports,
│   │                               suppression, tags, custom fields), groups, segments,
│   │                               campaigns, templates, inbox, reports, whatsapp, settings
│   ├── components/{ui,app-shell}/  Design-system components and the app shell
│   ├── hooks/ services/ types/ lib/
│   ├── proxy.ts                    Redirects signed-out visitors to /login
│   └── Dockerfile
├── infrastructure/
│   ├── nginx/                      Reverse proxy, HTTPS, ACME, rate limits
│   ├── php/                        Backend Dockerfile, php.ini, php-fpm pool, entrypoint
│   ├── mysql/                      my.cnf, least-privilege users
│   ├── redis/                      Persistence (AOF), no eviction
│   └── scripts/                    deploy, init-ssl, renew-ssl, backup, restore, test
├── docs/                           Architecture, ER diagram, plan, progress, deployment, OpenAPI
├── docker-compose.yml              Production: nginx, frontend, backend, campaign-worker,
│                                   webhook-worker, scheduler, mysql, redis
├── docker-compose.dev.yml          Development overrides
└── .env.example
```

## Quick start

- **Production VPS:** follow `docs/DEPLOYMENT.md`. In short: fill in `.env`, then run `infrastructure/scripts/deploy.sh`, `infrastructure/scripts/init-ssl.sh` and `docker compose exec backend php artisan admin:create`.
- **Development:** `docker compose -f docker-compose.yml -f docker-compose.dev.yml up --build`, then open http://localhost:8080.

## Administrator setup

1. Create the only account on the server: `php artisan admin:create`. It requires a password of 12+ characters with mixed case, a number and a symbol. There is no sign-up page or registration endpoint.
2. Sign in at `/login`. Five wrong attempts lock that email for 5 minutes. Every sign-in, failure and logout is written to `audit_logs`.
3. Forgot the password? Run `php artisan admin:create --reset` on the server.
4. The queue dashboard is at `/horizon` and is only reachable when signed in.

## Rules the engine enforces (now and in later phases)

- Campaigns launch only after explicit confirmation. There is no automatic launch, and the automation tables exist but are disabled.
- Imports never create consent and never clear an opt-out. Consent history is append-only.
- Suppressed, invalid and non-consenting numbers are always excluded at launch, whatever the segment rules say.
- Sending respects the live Meta portfolio messaging limit (250 / 2K / 10K / 100K / unlimited unique recipients per rolling 24 hours) and a configurable messages-per-second ceiling. It never rotates numbers to get around limits.
- Marketing templates to US (+1) recipients are excluded by default, because Meta does not deliver them (paused since 1 April 2025). Turn this off with `WHATSAPP_EXCLUDE_US_MARKETING=false` if Meta lifts the pause.
- The WhatsApp access token is encrypted with `APP_KEY`. It is never sent to the browser and never logged.
- No unofficial WhatsApp Web automation is used anywhere.

## Documentation

| File | Contents |
|---|---|
| `docs/ARCHITECTURE.md` | Architecture assessment, platform facts, components, risks |
| `docs/ER_DIAGRAM.md` | Database ER diagram, delete rules, additions to the spec |
| `docs/IMPLEMENTATION_PLAN.md` | The six phases and each phase's plan |
| `docs/FINAL_REPORT.md` | Status against the spec's definition of done, deliverables, limitations, first-deploy checklist |
| `docs/ADMIN_GUIDE.md` | Daily use: contacts, segments, campaigns, inbox, reports, statuses, Meta error codes |
| `docs/RUNBOOK.md` | Alerts and what to do about them, everyday commands, recovery |
| `docs/SECURITY.md` | Security review against spec section 15, dependency audit, fixes |
| `docs/LOAD_TEST.md` | Load test method, results, fixes and server sizing |
| `docs/PROGRESS.md` | What was built and verified in each phase, and what could not be verified |
| `docs/DEPLOYMENT.md` | Ubuntu VPS guide: firewall, Docker, SSL, backups, restore, updates |
| `docs/openapi.yaml` | API reference (OpenAPI 3.1) |

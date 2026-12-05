# WhatsApp Marketing Engine (private)

A private tool for one administrator. It runs manually launched, segmented WhatsApp campaigns to 50,000 to 100,000+ contacts, sent only through the official Meta WhatsApp Cloud API. It has no client sign-up, tenants, billing or resale features.

**Status: Phases 1 (Foundation), 2 (Contact CRM) and 3 (WhatsApp integration) are complete and tested.** Phases 4 to 6 follow the plan in `docs/IMPLEMENTATION_PLAN.md`. Screens for later phases say so plainly ("Not built yet") instead of pretending to work.

## Stack

| Layer | Technology |
|---|---|
| Frontend | Next.js 16 (App Router), React 19, TypeScript, Tailwind CSS 4, shadcn/ui-style components on Radix, TanStack Query, React Hook Form, Zod, Recharts, Bootstrap Icons |
| Backend | PHP 8.3+ (container 8.4), Laravel 13, Sanctum 4 (cookie sessions), Horizon 5 |
| Data | MySQL 8.4, Redis 7 (queues, cache, sessions, rate limiters) |
| Infrastructure | Docker Compose, nginx (TLS via Let's Encrypt), Ubuntu LTS |

## Directory structure

- `backend/`: Laravel API, workers, scheduler, migrations and tests
- `frontend/`: Next.js admin dashboard
- `infrastructure/`: nginx, PHP, MySQL, Redis and deployment scripts
- `docs/`: architecture, ER diagram, plan, progress, deployment and OpenAPI
- `docker-compose.yml`: production services
- `docker-compose.dev.yml`: development overrides
- `.env.example`: environment configuration template

## Quick start

- **Production VPS:** follow `docs/DEPLOYMENT.md`. Fill in `.env`, then run `infrastructure/scripts/deploy.sh`, `infrastructure/scripts/init-ssl.sh` and `docker compose exec backend php artisan admin:create`.
- **Development:** run `docker compose -f docker-compose.yml -f docker-compose.dev.yml up --build`, then open http://localhost:8080.

## Administrator setup

1. Create the only account on the server: `php artisan admin:create`. It requires a password of 12+ characters with mixed case, a number and a symbol. There is no sign-up page or registration endpoint.
2. Sign in at `/login`. Five wrong attempts lock that email for 5 minutes. Every sign-in, failure and logout is written to `audit_logs`.
3. Forgot the password? Run `php artisan admin:create --reset` on the server.
4. The queue dashboard is at `/horizon` and is only reachable when signed in.

## Operational safeguards

- Campaigns launch only after explicit confirmation. There is no automatic launch, and the automation tables exist but are disabled.
- Imports never create consent and never clear an opt-out. Consent history is append-only.
- Suppressed, invalid and non-consenting numbers are always excluded at launch.
- Sending respects the live Meta portfolio messaging limit and a configurable messages-per-second ceiling.
- Marketing templates to US (+1) recipients are excluded by default through `WHATSAPP_EXCLUDE_US_MARKETING`.
- The WhatsApp access token is encrypted with `APP_KEY`, never sent to the browser and never logged.
- No unofficial WhatsApp Web automation is used.

## Documentation

- `docs/ARCHITECTURE.md`
- `docs/ER_DIAGRAM.md`
- `docs/IMPLEMENTATION_PLAN.md`
- `docs/PROGRESS.md`
- `docs/DEPLOYMENT.md`
- `docs/openapi.yaml`

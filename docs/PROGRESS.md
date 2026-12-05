# Development progress

## 5 Dec 2026: Phase 6 (Production) complete

**Security** (details in SECURITY.md)
- Reviewed every item of spec section 15.
- Dependency audits: npm 0 vulnerabilities. PHP: 113 packages checked against the FriendsOfPHP advisory database, none affected; Packagist was unreachable from the build machine, so `composer audit` now also runs in `deploy.sh`.
- Fixes:
  - a content security policy, checked on every screen;
  - a 3 MB body limit on webhooks;
  - `composer.lock` generated and audited on deploy;
  - `.env` set to permission 600;
  - a warning when mock mode is on;
  - the unused `OPENAI_API_KEY` removed.
- New test: every API route except health and login refuses anonymous requests (all 80+ routes are called).

**Monitoring**
- `system:check` runs every 5 minutes. It checks the database, Redis memory, Horizon workers per group, queue backlog, failed jobs, stuck webhooks, WhatsApp number health and token, auto-paused or stalled campaigns, disk space and backup age.
- Alerts go by email and/or a chat webhook (Slack, Discord or Google Chat), only when a problem appears or clears.
- **Settings > System health** shows the results, with a "Check now" button.
- `backup.sh` records each successful backup.

**Load test** (details in LOAD_TEST.md)
- A 101,715-recipient campaign ran with 150,582 signed webhooks through nginx, all accepted.
- 0 duplicates and 0 unconsented sends.
- 3 graceful worker restarts during sending.
- Reports and history were measured on 1,011,103 messages.
- Backup and restore drill: 9.5 s backup, 62 s restore, data identical.

**Fixed because of the load test**
- Worker deadlocks (counters now updated after commit; 0 since).
- Fallback for a message Meta accepted but that failed to save.
- Horizon history that would have filled Redis at production speed.
- The reconcile command re-queuing webhook backlogs.
- Slow history and report queries at 1M messages:
  - history page from 5.2 s to 0.03 s;
  - search from 4.0 s to 0.09 s;
  - 90-day dashboard from 4.3 s to 0.9 s.
- Worker counts are now set in `.env` (`HORIZON_SEND_WORKERS`, `HORIZON_WEBHOOK_WORKERS`).

**Documentation**
- FINAL_REPORT.md (definition of done, deliverables, first-deploy checklist)
- ADMIN_GUIDE.md (daily use)
- RUNBOOK.md (alerts and recovery)
- SECURITY.md
- LOAD_TEST.md

**Verified:** `php artisan test` 148 passed (1,495 assertions); frontend type-check, lint and build clean.

**Not verified here:** the Docker stack on a VPS and live Meta calls. FINAL_REPORT.md has the checklist for your first deploy.

## 5 Dec 2026: Phase 5 (Reporting and inbox) complete

**Built**

- **Inbox** (spec sections 13 and 14): conversation list with open, unread and closed filters and search; a WhatsApp-style thread that also shows the campaign and test templates the contact received, with delivery ticks; mark done and reopen.
  - Replies follow Meta's rules, enforced on the server: free text only within 24 hours of the customer's last message, an approved template otherwise (with variables and a preview).
  - No template goes to a contact who opted out or is suppressed. A text reply inside the window is still allowed, so someone who wrote STOP can be told it worked.
  - Meta's errors are explained in plain words, and nothing is recorded when Meta refuses a message.
- **Message history:** every sent and received message with filters (direction, type, status, dates, search by name, number or message id), and a detail view with the content, pricing category and the timeline of delivery events from Meta.
- **Reports:** delivery, read and failure percentages, replies and opt-outs for any date range; a daily chart; campaign comparison; failures by Meta error code. Mock runs are left out unless you tick "Include mock runs", and the screen then says so.
- **Exports:** the campaign comparison as CSV (totals only, no personal data). Message history and a campaign's recipient list as CSV, which need your password again and are recorded in the audit log.
- **Dashboard:** a "Recent campaigns" panel (spec endpoint `GET /dashboard/campaign-performance`).
- **GenerateCampaignReportJob** (analytics queue) recomputes a campaign's final figures from its messages and recipients when it finishes, and daily for three days after, as late delivery and read receipts arrive. Any drift in the live counters is corrected.
- **Behaviour change:** a "STOP" or "Stop promotions" message now counts as an opt-out only, not also as a reply, so reply rates aren't inflated by unsubscribes.
- **Recovery:** `campaigns:reconcile` now also reprocesses webhook events left pending or processing for 10 minutes (a worker killed mid-event). Reprocessing is idempotent.
- **Decision:** no Reverb (WebSocket server). The inbox refreshes every 4 to 5 seconds and the campaign monitor every 3, which is enough for one administrator and avoids running and securing another service.

**Verified**

- `php artisan test`: 140 passed (11 new). Covered:
  - thread assembly and read state;
  - text replies inside the window and template replies outside it;
  - opt-out rules and Meta error handling;
  - report totals, rates and campaign comparison;
  - mock runs excluded from reports;
  - final-report recomputation;
  - all three exports, including the password requirement;
  - message history filters and detail;
  - the report overview on 100,000 messages in 0.39 s.
- **End to end in mock mode:** 567 signed webhooks (statuses and customer replies) sent through nginx, all accepted and processed by Horizon.
- **Browser walkthrough:**
  - inbox reply (French text), the opted-out contact, the closed-window template flow;
  - reports with and without mock runs, report CSV download;
  - message history and detail;
  - campaign recipient export with a wrong then correct password (32,049 rows).
  - At 390 px wide (mobile) the inbox has no horizontal scrolling.

**Not verified here**

- Real WhatsApp delivery and replies. Mock mode does not send status updates for inbox replies, so their ticks stay on "sending" locally.

**Next:** Phase 6, production hardening.

## 5 Dec 2026: Phase 4 (Campaign engine) complete

**Built**

- **Segments** (spec section 8): AND/OR rule groups nested up to 3 levels, over country, state, city, industry, company, source, product interest, name, email, group, tags, contact status, consent, last interaction, date added and every custom field (text, number, date, yes/no, select). Saved as JSON, with a live count and sample while editing. A segment used by an unfinished campaign can't be deleted.
- **Eligibility is fixed in one place** (`AudienceBuilder`) and no rule can switch it off: active number, opted in, not on the suppression list, and no +1 numbers for marketing templates while Meta's US pause is on. Every left-out contact gets a reason.
- **Four-step wizard** (spec section 10):
  1. Audience: saved segment, groups and extra filters, with a live count of who can receive it and why the rest are left out.
  2. Template: approved templates only, with preview, header media link and the US marketing note.
  3. Personalization: each variable mapped to a contact field (with a fallback) or fixed text; line breaks in contact data are cleaned so Meta doesn't reject them.
  4. Review and launch: blocking problems, warnings, totals and every exclusion reason, account health, live 24-hour capacity, speed and time estimate, price estimate (only from rates you set, never guessed), three real sample messages, and an explicit confirmation.
- **Launch safety:** an idempotency key plus a row lock, so a double click or retry launches once; launch is refused if the audience changed since review (the new number must be confirmed). Editing anything that affects the review sends the campaign back to draft. Every status change is audited.
- **Sending pipeline** (spec section 11):
  - `PrepareCampaignJob` (campaign-control) snapshots the audience with chunked `INSERT IGNORE ... SELECT`, rechecking consent and suppression, and freezes the rules used.
  - `CreateRecipientBatchJob` feeds batches of 1,000 to the send queue only as the previous batch drains, so pause and cancel act quickly.
  - `SendWhatsAppMessageJob` (whatsapp-send) claims each recipient with a conditional update (duplicate-send protection), rechecks consent and suppression right before sending, personalizes, and respects two Redis limits shared by all workers: messages per second, and Meta's rolling 24-hour unique-recipient limit (rebuilt from sent messages if Redis restarts).
  - Temporary Meta errors retry on `message-retry` with exponential backoff and jitter; recipient errors fail only that recipient; token, template and account errors pause the whole campaign with the reason shown.
  - A message whose outcome is unknown (worker killed, no response from Meta) is marked failed and never re-sent.
  - `campaigns:reconcile` (every 5 minutes) closes interrupted sends, re-queues lost jobs and finishes campaigns.
- **Pause, resume, cancel.** Cancel stops new sends; messages already accepted keep receiving delivery, read and reply updates.
- **Screens:** Segments list and editor; Campaigns list with status tabs; the wizard; a live monitor with progress, counts and rates, a notice when the 24-hour limit is reached, left-out reasons, errors by code, a recipients table, and duplicate-to-send-again.

**Verified**

- `php artisan test`: 129 passed, 1,168 assertions (21 new campaign and segment tests, all with mocked HTTP). Covered: every rule type, consent/suppression bypass attempts, review blocking, launch confirmation and idempotency, personalization and fallbacks, consent rechecked at send time, a job delivered twice sending once, pause and resume, cancel with later status updates, retries with backoff, token expiry pausing, partial failure, the 24-hour limit holding recipients, reconcile, and a 20,000-contact snapshot (0.9 s).
- **Through the browser, nginx, Laravel and Horizon (mock mode, 95,956-contact dev database):**
  - Segment "Retail buyers" (industry is Retail): 32,049 matching, 19,167 can receive, 1,581 opted out, 11,301 without opt-in.
  - Campaign wizard through to launch: snapshot of 32,049 contacts in about 3 seconds; 2,000 messages sent, then sending held at Meta's 24-hour limit (2,000 for this number) with the notice shown; pause and resume worked; no duplicate messages.
  - Scale check on all 95,956 contacts: review 0.74 s, audience snapshot 4.85 s, cancel stopped 57,402 queued recipients.
  - Mobile (390 px): no horizontal overflow on review or monitor.
- **Fixed during testing:** a MySQL deadlock between batch creation and send workers (removed an unneeded lock; transactions retry on deadlock); recipient times shown in UTC as if local; enum/string comparison stopping the snapshot; JSON key order making an unchanged campaign look edited.

**Not verified here**

- Sending to real WhatsApp numbers. The local run used mock transport; local speed was about 35 messages per second with 2 local send workers (production runs up to 5).

**Next:** Phase 5, reporting and inbox.

## 4 Dec 2026: Phase 3 (WhatsApp integration) complete

**Built**

- **WhatsAppService**, with the methods named in the spec:
  - `sendTemplateMessage`, `sendMediaTemplateMessage`, `sendTextMessage`
  - `getTemplates`, `syncTemplates`
  - `getAccountStatus`
  - `verifyWebhook`, `processWebhook`
- **Graph client:**
  - The version comes from `WHATSAPP_GRAPH_VERSION` (v27.0), with no hard-coded default.
  - The token travels only in the Authorization header.
  - Meta errors are translated into plain sentences.
- **Mock transport** (`WHATSAPP_HTTP_FAKE=true`):
  - Nothing leaves the server.
  - Mock sends are stored with `transport=mock` and left out of every report.
  - The dashboard shows a mock-mode banner.
- **Connect a number:**
  1. Token permissions and expiry are checked with `debug_token`.
  2. The number is confirmed to belong to the WABA.
  3. The app is subscribed to the WABA's webhooks.
  4. The live status is read: messaging limit (`whatsapp_business_manager_messaging_limit`), quality, throughput level, `health_status` and coexistence (`is_on_biz_app`).
  5. The token is stored encrypted and the templates are synced.
  6. If any step fails, nothing is saved.
- **Ongoing checks:**
  - Account status refreshes every 15 minutes and templates sync hourly (scheduler).
  - Template, quality and limit webhooks trigger an immediate refresh.
- **Template builder:**
  - Validates header media, header and body variables (numbered or named) and URL and copy-code button values.
  - Rejects line breaks, tabs, runs of more than 4 spaces and values over 1,024 characters before calling Meta.
  - Renders previews.
- **Webhooks:**
  - `GET` handles the handshake. `POST` checks HMAC-SHA256 against the raw body, stores the event once (body hash) and queues it on `webhooks`.
  - Statuses are safe when out of order: a message never moves backwards, the earliest time per state is kept, "failed" applies only before delivery, and campaign counters change only on a real transition.
  - Inbound text, media, button, interactive, location, reaction and contact messages are saved to the inbox, and the 24-hour window opens.
  - STOP keywords and the "Stop promotions" button opt the person out and suppress the number immediately.
  - Replies and opt-outs are attributed to the campaign that prompted them.
- **Screens:**
  - WhatsApp connection: three-step setup, live account card, sending speed, test send with live delivery progress, token replacement, disconnect, and a coexistence check.
  - Templates: list, filters, sync, WhatsApp-style preview and rejection reasons.

**Verified**

- `php artisan test`: 108 passed, 957 assertions. The new tests use mocked HTTP only.
- **Through nginx → Laravel → Horizon:**
  - Handshake: 200 with the challenge, 403 with a wrong token.
  - Bad signature: 401, and nothing is stored.
  - Out-of-order statuses: sent, then read, then delivered, then a duplicate delivered, end as `read` with 3 events.
  - Inbound "STOP": opted out and suppressed.
  - A burst of 500 signed webhooks: all 500 accepted (HTTP 200) and processed.
- **Bug found and fixed:** the nginx `api` rate limit (20 requests per second) was rejecting webhook bursts with 429, and Meta retries those. Webhooks now have their own limit (500 r/s, burst 2,000), and the app-side limit was raised to 60,000 per minute.
- **Browser walkthrough (mock mode):** connect (with an ID validation error first), connected card, test send with variable validation then success, templates list and detail, rejected template, 390 px mobile without overflow. The only console error is an external image the sandbox can't load.

**Not verified here**

- Calls to the real graph.facebook.com. This machine has no Meta credentials or network route.
- Connect your number on the VPS with `WHATSAPP_HTTP_FAKE=false`, then use "Send a test". That is the live check.

**Decisions**

- Embedded Signup is not built. For one business connecting its own number, a system user token is the standard route. Meta lists Tech Provider or Solution Partner status as a requirement for coexistence onboarding. The coexistence check explains this, and shared numbers are detected and capped at 20 messages per second.
- Webhook events for numbers not in the database are logged, not processed.

**Next:** Phase 4, the campaign engine.

## 4 Dec 2026: Phase 2 (Contact CRM) complete

**Built**

Backend:
- Phone normalization with Google's libphonenumber (lite 9.0). Every number is stored in E.164 format. Landlines, premium numbers and Excel scientific notation (2.12E+11) are rejected, each with a readable reason.
- Contacts API with server-side search, 9 filters, sorting and pagination. It also covers create, update, archive and restore, permanent delete (refused when a contact has history), and bulk actions on selected contacts or on every match of a filter (chunked).
- Consent: append-only history. An opt-in needs the wording and the evidence. An opt-out adds the number to the suppression list. A new evidenced opt-in lifts only an opt-out suppression, never a complaint or manual suppression.
- Suppression list: add, search and remove. Removing an opt-out suppression does not re-subscribe the person.
- Groups, tags and custom fields (text, number, date, yes/no, list), with values validated by type.
- CSV export streamed in chunks, protected by password re-entry (valid 10 minutes), audit-logged, and safe against formula injection.
- Import pipeline:
  - CSV or XLSX upload (delimiter and encoding are detected automatically).
  - Preview of the first 20 rows with a suggested column mapping.
  - Duplicate handling: skip, fill empty fields, or overwrite.
  - Optional group and tag for everyone in the file.
  - Runs in chunks of 1,000 rows. Each chunk commits together with its checkpoint, so a resumed import never duplicates rows.
  - The job re-queues itself every 25,000 rows, so it never hits the worker timeout.
  - Can be cancelled or resumed, and produces a row report CSV with line numbers.
- Imports never create consent and never change phone, status, consent or suppression.

Frontend:
- Contacts list with filters stored in the URL, selection with "select all matching", and bulk actions.
- Contact page: details, custom fields, groups and tags, and a consent panel with its history.
- Three-step import wizard and a live progress page.
- Imports, Suppression list, Tags, Custom fields and Groups screens.

**Verified**
- `php artisan test`: 66 passed, 300 assertions (MySQL 8 + Redis).
- 100,000-row CSV through nginx → Laravel → Horizon (`imports` queue):

  | Measure | Result |
  |---|---|
  | Import time | 24.3 s (4,113 rows/s) |
  | Created | 95,953 |
  | Duplicates | 2,065 |
  | Invalid | 1,982 |
  | Rows accounted for | All 100,000 |
  | Search | 106 ms |
  | Page 2,000 of the list | 135 ms |
  | Dashboard | 52 ms |
  | Export (95,953 rows, 11.4 MB) | 5.9 s |

- Browser walkthrough of every new screen, with no console errors:
  - search, bulk add to group, opt-in validation then opt-in
  - import wizard → completed, with the row report downloaded
  - suppression, custom field, export with password (95,955 rows downloaded)
  - 390 px mobile with no page overflow
- Frontend type-check, lint and production build pass.

**Decisions**
- openspout 4.x is used (supports PHP 8.3). openspout 5 requires PHP 8.4.
- Country is taken from a 2-letter Country column when present, otherwise from the phone number.
- Group and tag options on an import also apply to existing contacts found in the file. The wizard says so.

**Next:** Phase 3, WhatsApp integration.

## 4 Dec 2026: Phase 1 (Foundation) complete

**Built**
- Laravel 13.45 backend with Sanctum 4.5 and Horizon 5.52. Next.js 16.5 frontend with React 19.3, Tailwind 4.3, TanStack Query, React Hook Form, Zod and Bootstrap Icons.
- 17 migrations covering every table in spec section 6, plus `segments`, `contact_imports` and the disabled automation tables. All of them migrate, roll back and re-migrate cleanly on MySQL 8.0.46.
- Admin authentication, an audit log, the admin CLI, real dashboard stats, Docker Compose (production and development), and nginx, backup and restore scripts.

**Verified**
- `php artisan test`: 26 passed, 84 assertions (MySQL 8 + Redis).
- Frontend: `tsc --noEmit`, ESLint and the production `next build` all pass with no errors.
- Browser test through nginx → php-fpm and nginx → Next.js, on one origin as in production:
  - login with a wrong password shows the error, and the correct password reaches the dashboard
  - the dashboard renders real counts
  - the Horizon dashboard is reachable when signed in and redirects to /login when signed out
  - after logout the API returns 401
  - the 390 px mobile layout has no horizontal scroll
- nginx configs (HTTPS, HTTP-only, dev) pass `nginx -t`. `docker compose config` is valid for production and development. All shell scripts pass ShellCheck.
- Horizon: the `campaign` and `webhooks` environments start separate supervisors. A test guards this, because Horizon merges `defaults` into every environment.

**Not verified in this build environment**
- `docker compose build` / `up`: the build machine cannot pull images from Docker Hub. The compose files, Dockerfiles and nginx configs were checked statically, and the same services were run natively (php-fpm, nginx, Next.js, MySQL 8, Redis). Run `infrastructure/scripts/deploy.sh` on the VPS. That first build is the real Docker test.
- `composer.lock` is not included. The build machine reached Composer packages through GitHub rather than Packagist, so a lock generated here would point at the wrong sources. The first `docker compose build` resolves the same version ranges. Commit the `composer.lock` it produces afterwards (see DEPLOYMENT.md).

**Decisions**
- Cookie-based Sanctum sessions on one origin, with no bearer tokens in the browser.
- No default Graph API version is set in config. You must set `WHATSAPP_GRAPH_VERSION` to the current version, so an outdated version can't silently remain in use.
- `WHATSAPP_EXCLUDE_US_MARKETING=true` by default. Meta does not deliver marketing templates to +1 recipients (paused since 1 Apr 2025, still in Meta's docs in Nov 2026).

**Next:** Phase 2, Contact CRM.

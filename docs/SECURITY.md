# Security review

Reviewed 5 Dec 2026 (Phase 6) against spec section 15. Each item says how it is enforced and how it was checked.

## Summary

No known vulnerable dependencies. Four gaps were found and fixed in this review: no content security policy, no body-size limit specific to webhooks, unpinned PHP dependency versions on the server, and an unused `OPENAI_API_KEY` entry in `.env.example`. A regression test now proves that every API route except health and login refuses anonymous requests.

## Spec section 15, item by item

| Requirement | How it is met | Checked by |
|---|---|---|
| Secure administrator authentication | Sanctum cookie sessions (httpOnly, `Secure` and `SameSite=Lax` in production), session ID regenerated at login, inactive accounts refused | `AuthenticationTest` |
| Strong password hashing | bcrypt, 12 rounds; password policy: 12+ characters, mixed case, numbers, symbols | `CreateAdminCommandTest` |
| Login throttling | 5 attempts per email+IP, 20 per minute per IP (app), 10 per minute per IP (nginx) | `AuthenticationTest::login_is_throttled_after_five_failures` |
| CSRF protection | Sanctum stateful CSRF on every mutating request (XSRF-TOKEN cookie and header) | Laravel middleware; browser runs |
| API authentication | `auth:sanctum` on every route except `/health` and `/auth/login` | `SecurityTest::every_api_route_except_health_and_login_requires_sign_in` (checks all 80+ routes, and calls each one anonymously) |
| Strict CORS | Same origin in production; `config/cors.php` allows only `FRONTEND_URL` | Config review |
| Encrypted access tokens | Meta token encrypted with `APP_KEY` (AES-256-CBC), never returned by the API or logged | `FoundationTest::access_token_is_encrypted_at_rest_and_never_serialized`, `ConnectionTest::settings_never_return_the_token` |
| Webhook signature verification | HMAC-SHA256 of the raw body against `META_APP_SECRET`, timing-safe comparison; unsigned requests stored nowhere | `WebhookTest`, `SecurityTest::webhook_route_is_public_but_signed` |
| Input validation | Form validation on every endpoint; segment rules validated against a fixed field/operator list | Feature tests per module |
| SQL injection | Query builder bindings everywhere; the few raw fragments (segment number comparison, report aggregates) use fixed operator maps and bound values | Code review of every `whereRaw`, `selectRaw`, `orderByRaw` |
| XSS | React escapes all output; no `dangerouslySetInnerHTML`; content security policy (below) | Code search; CSP checked in the browser on every page |
| Secure file uploads | CSV/XLSX only (extension and MIME checked), 50 MB limit, stored outside the web root under a random name, read by a streaming parser | `ImportTest::rejects_non_spreadsheet_files` |
| Private media storage | `storage/app/private`, never served by nginx | nginx config review |
| Audit logging | Logins, contact changes, consent, imports, exports, campaign status changes, launches, inbox replies, segment changes | Tests assert audit rows for exports, launches and replies |
| Database backups | `backup.sh`: consistent dump with a read-only backup user, checksums, retention; restore drill done (see `LOAD_TEST.md`) | Drill on 5 Dec 2026 |
| Secrets through environment | `.env` only (chmod 600 by `deploy.sh`); the Meta token is entered in the app and stored encrypted | Repository scan: no secrets committed |
| HTTPS-only production | nginx redirects HTTP to HTTPS, TLS 1.2/1.3, HSTS one year | nginx template review |
| Firewall | `ufw` allows only SSH, 80 and 443; MySQL and Redis have no published ports | `DEPLOYMENT.md` section 2, `docker-compose.yml` |
| Least-privilege database credentials | App user: data and schema rights on one database only (no GRANT, FILE, SUPER). Backup user: read-only | `infrastructure/mysql/init/01-users.sh`; the drill used the backup user's exact grants |
| No public registration | No registration route; the admin is created with `php artisan admin:create` | `AuthenticationTest::there_is_no_public_registration_endpoint` |
| No secrets in frontend or logs | The frontend never receives the token or app secret; the audit logger scrubs token, password and secret fields | `AuditLogger::scrub`, tests |

## Fixed in this review

1. **Content security policy.**
   - App pages may load only from their own origin (images may also come from https, for template header previews).
   - API and webhook responses allow nothing to load.
   - Horizon's dashboard gets its own policy that allows its inline scripts and its font host.
   - Checked in the browser on every screen: no violations.
2. **Webhook body limit.** `client_max_body_size 3m` on `/webhooks/` (Meta's payloads are a few KB). Other routes keep 52 MB for imports.
3. **Pinned PHP dependencies.**
   - The first deploy now generates `backend/composer.lock` inside the build image; commit it.
   - Every deploy runs `composer audit` and prints a warning if an advisory appears.
4. **`.env` permissions** are set to 600 on every deploy. `deploy.sh` also warns if mock mode (`WHATSAPP_HTTP_FAKE=true`) is left on.
5. **Removed `OPENAI_API_KEY`** from the example settings. The engine has no AI feature, so it would only invite a secret that nothing uses.

## Dependency audit (5 Dec 2026)

- **npm:** `npm audit` reports 0 vulnerabilities (all dependencies, including development).
- **PHP:** `composer audit` couldn't reach Packagist from the build machine, so its "no advisories" result was not trusted. Instead, all 113 installed packages were checked against the FriendsOfPHP security-advisories database (cloned from GitHub): none is affected. `deploy.sh` now runs `composer audit` on the server, where Packagist is reachable.

## Recommendations for you

- Keep a copy of the server `.env` (above all `APP_KEY`) in a password manager. A restored database can't decrypt the WhatsApp token without the same `APP_KEY`.
- Use SSH keys only (`PasswordAuthentication no`) and keep Ubuntu's unattended security upgrades on.
- Copy backups off the server (for example with rclone to object storage): a backup on the same disk does not survive losing the VPS.
- Rotate the Meta system user token and `META_APP_SECRET` if they are ever pasted into a chat, ticket or email.

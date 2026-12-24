# Production Security & Deployment Checklist

This document details mandatory production security and operational requirements for the `edutech` application.

---

## 1. Environment & Database Configuration
- [ ] **`APP_DEBUG=false`**: Ensure debug mode is disabled in production to prevent stack traces, configuration leaks, and environment variable exposure.
- [ ] **`LOG_LEVEL=warning`** (or higher): Set logging level to `warning` or `error` in production to avoid cluttering disk and leaking routine operational data.
- [ ] **Dedicated Database User**: Never use the `root` MySQL user in production. Create a dedicated database user with least-privilege permissions granted strictly on the production database.
- [ ] **Audit Log Table Privileges**: In production, revoke `UPDATE` and `DELETE` privileges on the `activity_log` table from the application database user. The audit log is strictly append-only.
- [ ] **HTTPS Enforcement**: Ensure all traffic is forced over HTTPS and TLS 1.3/1.2 (`URL::forceScheme('https')` in production, supported by reverse proxy HSTS).
- [ ] **App & Marketing Domains**: Set `APP_URL=https://app.<domain>`, `APP_DOMAIN=app.<domain>`, and `MARKETING_DOMAIN=<domain>`. Every app route (including login and passkeys) answers only on `APP_DOMAIN`; the marketing site answers only on `MARKETING_DOMAIN`; trusted hosts reject any other `Host` header. 301-redirect `www.<domain>` to `<domain>` at the web server. Fix the final domain before pilot users register passkeys — passkeys are bound to `APP_DOMAIN` and stop working if it changes.
- [ ] **`SESSION_DOMAIN` stays empty**: The login cookie must stay host-only on `APP_DOMAIN`. Never set it to `.<domain>`, which would expose the session cookie to the marketing site and any other subdomain.
- [ ] **Trusted Proxies**: When deployed behind a load balancer, Cloudflare, or AWS ALB, set `TRUSTED_PROXIES` (comma-separated IPs or CIDR ranges, read by `config/trustedproxy.php`) so rate limiting and audit logs see the real client IP. Without it every visitor shares the proxy's IP, and the school-registration limit (3 per IP per day) blocks all sign-ups platform-wide after the third. Never set it to `*` unless the server only accepts traffic from the proxy, or any client can spoof its IP. Laravel Cloud detects its proxies automatically when it is left empty.
- [ ] **Honeypot & Content Security Policy**: The registration honeypot (`spatie/laravel-honeypot`) hides its trap fields with an inline `style` attribute. If a Content Security Policy is ever added, set `HONEYPOT_WITH_CSP=true` (requires `spatie/laravel-csp` for the nonce), or the trap fields become visible and real users may fill them in and be rejected as spam. Watch the logs for `Spam submission blocked by honeypot.` to monitor bot volume.

---

## 2. Encryption Keys & Session Security
- [ ] **`APP_KEY` Backup & Rotation**:
  - Securely backup the production `APP_KEY` in password manager / vault.
  - All Two-Factor Authentication (2FA) recovery codes and secrets are encrypted with `APP_KEY`. Losing `APP_KEY` permanently locks out every 2FA user.
  - When rotating the key, use Laravel's `APP_PREVIOUS_KEYS` setting (comma-separated past keys) to re-encrypt existing secrets without breaking user logins. Never simply replace `APP_KEY` in place.
- [ ] **`SESSION_ENCRYPT=true`**: Ensure sessions stored in the database are encrypted at rest.
- [ ] **`SESSION_SECURE_COOKIE=true`**: Ensure cookies are flagged `Secure` and `HttpOnly`.

---

## 3. Multi-Tenancy & Authorization Rules
- [ ] **Strict Model Protection**: `school_id` must never be in `$fillable` on any school-owned model.
- [ ] **Immutable `school_id`**: Once created, `school_id` cannot be changed (enforced by `App\Models\Concerns\BelongsToSchool`).
- [ ] **Role-Based Authorization Only**: Never assign permissions directly to users via `model_has_permissions`. Assign permissions exclusively through roles.
- [ ] **No Platform Admin Bypass**: Never implement a global "platform admin passes every check" gate shortcut. Platform admins must not silently bypass tenant boundaries or educational record privacy.
- [ ] **Composite Foreign Keys**: From Layer 2 onwards, all relationships between school-owned tables enforce `(school_id, id)` composite foreign keys to guarantee database-level tenant isolation:
  - Referenced tables must have a unique index on `(school_id, id)`.
  - Referencing tables must enforce a composite foreign key on `(school_id, parent_id) -> references (school_id, id)`.
  - Never use "set null on delete" on composite foreign keys (use `restrictOnDelete()` or `cascadeOnDelete()`).
  - Explicitly name constraints to prevent exceeding MySQL's 64-character limit.
- [ ] **Audit Log Privacy & Security**:
  - The audit log is strictly append-only (updates and deletes refused by `App\Models\Activity`).
  - Never log passwords, password hashes, reset tokens, invitation tokens, 2FA secrets/recovery codes, or unmasked Aadhaar numbers.
  - School data isolation: audit entries are scoped by `school_id`.
  - Retention: Do not schedule `activitylog:clean` until data retention duration (e.g. accounting, fee and payment audit trails) is confirmed with a CA.

---

## 4. Queues & Background Workers
- [ ] **Seed Required Roles on Every Deploy**: Run `php artisan db:seed --class=RoleSeeder --force` on every deployment so the canonical `SchoolRole` entries exist in the database. Without the `Owner` role seeded, every school registration fails cleanly inside its transaction.
- [ ] **Seed Required Permissions on Every Deploy**: Run `php artisan db:seed --class=PermissionSeeder --force` on every deployment so permissions and role-permission mappings stay in sync with deployed policies and routes.
- [ ] **Never Run `DemoSeeder` or Plain `db:seed` in Production**: `DemoSeeder` and plain `php artisan db:seed` must never be run on production servers (`DemoSeeder` explicitly throws outside `local`/`testing`, and `DatabaseSeeder` restricts test-user creation to `local`).
- [ ] **Publish DPDP Legal Pages Before Pilot**: Publish Terms of Service and Privacy Policy pages reviewed by a CA/lawyer, link them from the `/register-school` consent checkbox, and bump `SCHOOL_TERMS_VERSION` whenever their wording changes.
- [ ] **Scheduled Unverified Sign-Up Cleanup**: Schedule cleanup for abandoned trial schools whose owners have not verified their email within 7 days of registration.
- [ ] **Laravel Scheduler Cron (`schedule:run`)**: Configure cron to run `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1` so hourly temporary student import cleanup (`prune-student-import-temp-files`) and scheduled maintenance jobs run continuously.
- [ ] **Outbound Email Authentication (SPF, DKIM & DMARC)**: Configure valid SPF, DKIM, and DMARC DNS records for the sending domain and enforce TLS on SMTP (`MAIL_SCHEME=smtps` / `require_tls`) so staff invitations and account verification emails authenticate cleanly.
- [ ] **Queue Worker Process**: Run persistent queue workers (e.g. via Supervisor) in production (`php artisan queue:work`). Without a running worker, queued security and verification notifications (verification link, password reset, email changed) will never send while the UI silently reports success.
- [ ] **Prune Failed Jobs**: Schedule `php artisan queue:prune-failed --hours=48` to prevent failed jobs from persisting indefinitely in `failed_jobs`.
- [ ] **Encrypted Token Payloads**: Every queued job or notification that carries a sensitive token or signed link (email verification links, password reset links, invitation links, OTPs) must implement `Illuminate\Contracts\Queue\ShouldBeEncrypted` so that payloads are encrypted with `APP_KEY` in the database.

---

## 5. Fee Ledger & Receipt Integrity (MariaDB / MySQL)
- [ ] **Verify Database `CHECK` Constraints on Production DB**: On the production MariaDB/MySQL server (and staging after `migrate`), run `SHOW CREATE TABLE fee_charges`, `SHOW CREATE TABLE fee_receipts`, and `SHOW CREATE TABLE fee_receipt_allocations`, and confirm that `fc_amounts_check` (`amount_paise > 0 AND concession_paise <= amount_paise AND (concession_paise + paid_paise) <= amount_paise`), `fr_amounts_check`, and `fra_amount_check` are enforced and reject an attempted overpayment `UPDATE fee_charges SET paid_paise = amount_paise + 1` at the DB level.
- [ ] **Verify `explicit_defaults_for_timestamp = 1` / Clean Timestamp Columns**: Confirm `SHOW CREATE TABLE attendance_sessions`, `fee_charges`, and `fee_receipts` contain no unwanted implicit `ON UPDATE current_timestamp()` on historical timestamps (`taken_at`, `first_printed_at`, `cancelled_at`).

---

## 6. Performance & Build
- [ ] **Redis for Sessions and Cache**: Set `SESSION_DRIVER=redis` and `CACHE_STORE=redis` in production. The `database` drivers used locally read and write the `sessions` table on every request and send every cache and rate-limiter lookup to MySQL. Keep `SESSION_ENCRYPT=true` with Redis.
- [ ] **Optimized Composer Install**: Deploy with `composer install --no-dev --optimize-autoloader` so development packages are never installed and class loading uses a pre-built map.
- [ ] **Framework Caches on Every Deploy**: Run `php artisan optimize` after each deploy (caches config, routes, views, and events). Never edit `.env` on the server without re-running it, because cached config ignores `.env` changes.
- [ ] **Frontend Build**: Run `npm run build` on every deploy. Never run `npm run dev` or leave a `public/hot` file on the server, or pages will try to load assets from a Vite dev server.
- [ ] **OPcache Enabled**: Confirm OPcache is on for PHP-FPM (`php -i | grep opcache.enable`), with `opcache.validate_timestamps=0` and a PHP-FPM reload on each deploy.

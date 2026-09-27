# Architecture

Crew HR is a standalone **PHP 8.1+ / MySQL** application. It needs no framework,
Node.js, Redis or Docker, and runs on standard shared hosting (Hostinger).
Composer is used for exactly two runtime libraries: **Dompdf** (PDF) and **PHPMailer** (SMTP).

## 1. System architecture

```
 Browser (HTML + CSS + small vanilla JS, no CDN)        Biometric device / sync agent
        │  HTTPS, session cookie, CSRF token                   │ HTTPS + API key
        ▼                                                      ▼
 public/index.php ──► Kernel ──► Router ──► Middleware ──► Controller ──► View (PHP templates)
                         │                  auth · csrf · can:perm · throttle · api
                         │                                   │
                         │                           Services (business logic)
                         │     PayrollService ─► PayrollCalculator (pure, unit-tested)
                         │     LeaveService ───► LeaveBalanceResolver (pure, unit-tested)
                         │     AttendanceService · AdvanceService · SalaryService
                         │     PayslipService (Dompdf) · MailService (PHPMailer) · EmailQueueService
                         │     BiometricService · Attendance providers · ReportService · Scheduler
                         ▼                                   │
                  Error handler / Logger                  Database (PDO, prepared statements, transactions)
                                                             │
 bin/cron.php ─► Scheduler (email queue, biometric sync, leave allocation, backups, cleanup)
```

* **Controllers** stay thin. They validate input, call services, and render views or redirect.
* **Services** hold the business rules. The calculation cores (`PayrollCalculator`,
  `LeaveBalanceResolver`) are pure functions with no database access, so they are
  fully unit-tested.
* **Views** are plain PHP templates. Every value is escaped with `e()`.

## 2. Folder structure

```
app/
  Core/          App (service registry), Kernel, Router, Request, Response, View,
                 Database, Session, Csrf, Auth, Validator, Env, Config, Logger
  Middleware/    Auth, Guest, Csrf, Permission (can:x), Portal, Throttle, ApiKey
  Controllers/   One per module (+ Api/AttendanceApiController)
  Services/      Business logic (Payroll/, Leave/ sub-namespaces for pure engines)
  Attendance/    AttendanceProviderInterface, AttendanceEntry, AttendanceImporter,
                 Providers/ Manual, Csv (CSV + XLSX), BiometricApi
  Models/        AttendanceStatus catalogue
  Support/       Money, Days, Period, NumberToWords, Crypto, SvgChart,
                 SpreadsheetReader, XlsxWriter, helpers.php
  Exceptions/    BusinessRuleException, PayrollLockedException
config/          app, database, settings (all business defaults), permissions, roles
routes/          web.php, api.php
views/           layouts/, partials/, one folder per module, pdf/ (payslip + report)
public/          index.php (front controller), .htaccess, assets/ (css, js, img)
storage/         logs, sessions, cache, payslips, uploads, backups (private, 403)
database/        migrations/*.sql, seeds/ (DefaultSeeder, DemoSeeder)
bin/             console, cron.php, build-release.sh, deploy-hostinger.sh, dev-router.php
tests/           Unit/ (pure engines), Integration/ (real MySQL workflows)
docs/            this documentation
```

## 3. Database schema and relationships

The full DDL is in `database/migrations/0001_initial_schema.sql` (31 tables, InnoDB, utf8mb4,
foreign keys, unique constraints and indexes). Money columns are `DECIMAL(12,2)` and day
quantities are `DECIMAL(5,1)`.

```mermaid
erDiagram
    roles ||--o{ role_permissions : has
    permissions ||--o{ role_permissions : grants
    roles ||--o{ users : assigned
    employees |o--o| users : "portal login"
    departments ||--o{ employees : contains
    biometric_devices ||--o{ employees : "maps biometric id"
    employees ||--o{ salary_structures : "salary history"
    employees ||--o{ attendance_records : "one per day"
    leave_types ||--o{ attendance_records : "leave type"
    employees ||--o{ leave_allocations : "one per month"
    biometric_devices ||--o{ biometric_logs : punches
    employees ||--o{ biometric_logs : matched
    payroll_runs ||--o{ payroll_items : "one per employee"
    employees ||--o{ payroll_items : snapshot
    payroll_items ||--o{ payroll_item_lines : "earnings & deductions"
    employees ||--o{ payroll_adjustments : "one-off amounts"
    employees ||--o{ salary_advances : receives
    salary_advances ||--o{ advance_settlements : "repaid by"
    payroll_items |o--o{ advance_settlements : "settled in"
    payroll_runs |o--o{ email_batches : "sent in"
    email_batches ||--o{ email_logs : contains
    payroll_items |o--o{ email_logs : attaches
    users ||--o{ audit_logs : performed
```

Key constraints:

* `attendance_records (employee_id, attendance_date)` is unique, so there is one status per person per day.
* `payroll_runs.period` is unique, and `payroll_items (payroll_run_id, employee_id)` is unique.
* `leave_allocations (employee_id, period)` is unique.
* `biometric_logs (device_key, biometric_user_id, punch_time)` is unique, which makes duplicate punches idempotent.
* `salary_structures` is append-only. The effective salary is the latest `effective_from <= month end`.

## 4. Authentication and authorisation

* Passwords use `password_hash()` / `password_verify()` (bcrypt/argon, rehashed automatically).
* Sessions are native PHP sessions stored in `storage/sessions`, with strict mode,
  HttpOnly, SameSite=Lax and Secure on HTTPS. The session ID is regenerated at
  login and every 15 minutes. The idle timeout (`SESSION_LIFETIME`) defaults to 60 minutes.
* "Remember me" uses the selector/validator token pattern, stores only a hash,
  rotates on use, and revokes every token for the user on mismatch.
* Brute force is blocked by 5 failed attempts per email in 15 minutes (per-IP limits
  also apply) plus route rate limiting.
* CSRF: every non-GET request needs the session token (form field or `X-CSRF-Token` header).
* Authorisation is based on **roles → permissions** (`config/permissions.php`) and
  enforced by `can:` middleware on every route and again in views. Default roles
  are Super Admin (everything), HR / Payroll Manager, and Employee (portal).
  Roles can be added in the UI.
* In the employee portal, every query is scoped to the signed-in user's
  `employee_id`. Another employee's payslip returns 404.

## 5. Payroll, leave and advances

See **docs/BUSINESS_RULES.md**. Engines:
`app/Services/Payroll/PayrollCalculator.php` and `app/Services/Leave/LeaveBalanceResolver.php`.
Orchestration (transactions, snapshots, workflow, locking): `PayrollService`, `LeaveService`,
`AdvanceService`, `PayrollLockService`.

## 6. Payslip PDF architecture

* `PayslipService` renders `views/pdf/payslip.php` with Dompdf, using table
  layout that matches the reference payslip. There is no signature block; the
  footer reads "computer-generated".
* Data comes only from `payroll_items` and `payroll_item_lines` snapshots.
* Files are written to `storage/payslips/YYYY-MM/<id>_<random>.pdf`, outside the web root.
* Downloads go through authenticated endpoints (`/payslips/{id}/download`,
  `/portal/payslips/{id}/download`), and every download is audited.
* The download filename is `Payslip_Employee_Name_Month_Year.pdf`.
* Draft previews of non-final payroll are rendered on the fly with a DRAFT watermark and are never stored.

## 7. Email architecture

* `MailService` wraps PHPMailer (SMTP, PHP mail, or a *log* driver for testing).
  SMTP settings live in the DB, with the password encrypted using AES-256-GCM and `APP_KEY`.
  `.env` values act as defaults.
* `EmailQueueService` stores one `email_logs` row per recipient in an `email_batches` batch.
  * Workers claim rows atomically (`UPDATE … SET claim_token … LIMIT n`), so no message is sent twice.
  * A row becomes **sent** only after PHPMailer's `send()` succeeds.
  * Failures keep the SMTP error and can be retried individually or per batch.
  * Rows stuck in `sending` are marked *failed (unknown)* and are never resent blindly.
* Delivery runs in small batches (default 5, configurable). The browser polls
  `/email/batches/{id}/process` and shows "Sending 23 / 50". The cron job sends
  the rest if the page is closed.

## 8. Biometric integration architecture

* `AttendanceProviderInterface` is implemented by `ManualAttendanceProvider`,
  `CsvAttendanceProvider` (CSV/XLSX, row-per-day or monthly sheet) and `BiometricApiProvider`.
* `AttendanceImporter` resolves employees (by code or biometric ID) and leave types,
  then writes through `AttendanceService`. Locks, leave rebalancing and auditing all apply.
* Raw punches go to `biometric_logs` by:
  * **push**: `POST /api/biometric/logs` with an API key, or
  * **pull**: devices with the `pull_http_json` driver, polled by cron.
* `BiometricService::process()` turns each employee-day into check-in/check-out,
  worked minutes and late minutes, then a status (full day, half-day absent below
  the threshold, or absent). Manual entries win unless the setting says otherwise.
* The design is manufacturer-agnostic. For a specific machine, add a driver in
  `BiometricService::pullDevice()`, or run a small sync agent that posts to the API.
  Details are in `docs/API.md`.

## 9. Security architecture

| Concern | Measure |
|---|---|
| SQL injection | PDO prepared statements everywhere; identifiers only from code |
| XSS | `e()` on all output; strict CSP (`script-src 'self'`, no inline scripts) |
| CSRF | Per-session token on every state-changing request |
| Sessions | Strict mode, HttpOnly, SameSite, Secure, rotation, idle timeout |
| Brute force | Per-account lockout plus per-IP DB rate limiter |
| Authorisation | Permission middleware on every route; portal scoped to own records |
| Files | Uploads MIME-sniffed, extension-whitelisted, size-limited, renamed, stored outside web root |
| Secrets | `.env` outside web root / 403; SMTP and device keys encrypted with AES-256-GCM; API keys stored as SHA-256 |
| Headers | CSP, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, HSTS |
| Errors | Friendly pages in production; details only in `storage/logs` |
| Audit | Append-only `audit_logs` with user, IP, before/after values |
| Exports | CSV formula-injection neutralised |

## 10. Deployment architecture

```
hr.crewinnovations.tech ──► LiteSpeed/Apache ──► public_html/hr/public (document root)
                                                     │  .htaccess: HTTPS, front controller
                                                     ▼
                                              public_html/hr/{app,config,vendor,storage,…}
                                              (403 via .htaccess if ever reachable)
MySQL (hPanel) ◄── PDO                         cron */5 ─► bin/cron.php
```

Step-by-step: **docs/DEPLOYMENT_HOSTINGER.md**. Backups: **docs/BACKUP.md**.

## 11. Extending

* **New permission**: add it to `config/permissions.php`, then run `php bin/console permissions:sync`.
* **New setting**: add it to `config/settings.php`. It appears in the Settings UI automatically.
* **New migration**: add `database/migrations/0002_*.sql`, then run `php bin/console migrate`.
* **New attendance source**: implement `AttendanceProviderInterface` and run it through `AttendanceImporter`.

## 12. Version 1.1: self-service and sign-in

* **OnboardingService**: invitation (creates an Employee-role login plus a 72-hour set-password link),
  profile submission (employee-editable fields only), documents (`employee_documents`, stored in
  `storage/uploads/documents/<employee>/`), and the pending → approved face reference.
* **LeaveRequestService** (`leave_requests`): notice and backdating rules per leave type, and
  approve/reject effects on attendance through `AttendanceService` (payroll locks still apply).
* **WebAttendanceService**: office IP check (`IpMatcher`, IPv4/IPv6/CIDR), face distance (`FaceMatcher`,
  128-d descriptor from self-hosted face-api in the browser, compared on the server), status rules,
  `attendance_punches` log with selfies (`storage/uploads/selfies/`), and the auto-absent scheduler task.
* **NotifyService** (`notifications`): in-app bell, with optional email queued in `email_logs`.
* **AutoUpdater**: applies pending migrations on the first request after an upload (backup first), because Hostinger File Manager deployments have no SSH.
* **Portal UI**: `layouts/portal.php` (app bar + bottom tabs), `manifest.webmanifest`, and `sw.js`
  (caches static assets only; pages and payslips are never cached).

Limits worth knowing: face matching runs in the browser, so someone technically skilled could
forge the face signature. The office-IP restriction, the stored selfie on every sign-in, and HR's
sign-in log are the backstops. This is not certified liveness detection: a printed photo held up to
the camera may pass. For stronger guarantees, use the biometric device integration.

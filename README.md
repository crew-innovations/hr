# Crew Innovations — HR, Attendance & Payroll

A production-ready HR, attendance, leave and payroll system for **CREW INNOVATIONS**,
built as a standalone **PHP + MySQL** application for ordinary shared hosting
(Hostinger). It uses no WordPress, Node.js or Docker. The target URL is **https://hr.crewinnovations.tech**.

## Features

* **Employees**: personal, employment, salary (with full history), bank and biometric mapping,
  photo, status (active / inactive / resigned / terminated), plus search, filters and export.
* **Departments**, **public holidays**, configurable **leave types**.
* **Attendance**: monthly sheet with click-to-mark, daily sheet, bulk update, and CSV/Excel import.
  Statuses are P, A, L, UL, **HDA (half day absent)**, **HDL (half day leave)**, H and WO.
* **Paid leave**: 2 days/month by default (a setting), 0.5-day steps, automatic
  paid/unpaid split when the balance runs out, and optional carry forward.
* **Payroll engine**: exact integer arithmetic, 26 working days by default (a setting),
  earnings, tax and other deductions, advances with installments, proration for mid-month
  joiners and leavers, and optional late-arrival rules.
* **Workflow**: calculate → review → approve → **finalize (locked)** → payslips → email → paid,
  with an authorised, audited reopen.
* **Historical snapshots**: old payslips never change when salaries change.
* **Payslip PDFs** (Dompdf) that follow the company reference design, without a signature
  block. They are stored privately and downloaded only through authenticated endpoints.
* **Email**: SMTP via PHPMailer, a composer with variables, sending to one employee,
  selected employees, a department or everyone, a batched queue with a live progress bar,
  logs and retry.
* **Reports**: attendance, payroll, leave and advances, exported as PDF, Excel or CSV.
* **Audit log** for every sensitive action, with before/after values.
* **Security**: CSRF, prepared statements, password hashing, session hardening,
  brute-force lockout, rate limiting, CSP and security headers, encrypted secrets,
  and private storage.
* **Biometric-ready**: a provider interface plus a push/pull API with API keys that
  converts raw punches into attendance, without tying you to a manufacturer.
* **Employee app** (installable PWA with an app-style bottom tab bar):
  * HR adds name + email + temporary password + role; the login is emailed; the employee must change the password;
  * the app stays locked until the profile is done in order (picture → live selfie → documents → details), HR approves,
    and HR adds the joining date and salary;
  * **Sign in / Sign out** allowed only from the office Wi-Fi IP, from 08:50, with a live selfie,
    a head-turn liveness check and face verification;
  * automatic Present / late → Half Day Absent / late with notice → paid Half Day Leave;
  * leave requests (casual ≥ 12 h notice, sick any time) with HR approval;
  * late-arrival notices, payslips, advances and notifications;
  * **health / travel allowances** for selected employees, with receipt upload and HR approval, paid through payroll.
  Employees only ever see their own records.
* **Slack** alerts (late sign-ins, "you are late" DMs, leave requests, system errors), sent from a background queue.
* **Installer**, **cron scheduler** (with a no-cron fallback), **daily database backups**, a one-click **full backup**
  (database + files), and a `/api/health` endpoint for uptime monitoring.

## Documentation

| Document | Contents |
|---|---|
| [docs/DEPLOYMENT_HOSTINGER.md](docs/DEPLOYMENT_HOSTINGER.md) | Step-by-step go-live on Hostinger (subdomain, DB, SSL, SMTP, cron, checks) |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Architecture, folder structure, ERD, auth, PDF, email, biometric and security design |
| [docs/BUSINESS_RULES.md](docs/BUSINESS_RULES.md) | Exact payroll, leave, half-day and advance rules with worked examples |
| [docs/USER_GUIDE.md](docs/USER_GUIDE.md) | Monthly workflow for the HR team |
| [docs/UPGRADE_1.1.md](docs/UPGRADE_1.1.md) | Upgrading the live site to 1.1 (sign-in, employee app, leave requests) |
| [docs/UPGRADE_1.4.md](docs/UPGRADE_1.4.md) | 1.4: exception leave (paid, not from balance) and Clear data |
| [docs/UPGRADE_1.3.md](docs/UPGRADE_1.3.md) | Upgrading to 1.3 (simple add-employee, locked step-by-step onboarding, compressed files, faster face sign-in) |
| [docs/UPGRADE_1.2.md](docs/UPGRADE_1.2.md) | Upgrading to 1.2 (sign-out, 08:50 opening, liveness, allowances, Slack, full backups) |
| [docs/API.md](docs/API.md) | Attendance / biometric API |
| [docs/BACKUP.md](docs/BACKUP.md) | Backup and restore |

## Quick start (local development)

Requirements: PHP 8.1+ (pdo_mysql, mbstring, openssl, fileinfo; gd and zip recommended),
MySQL 8 or MariaDB 10.4+, and Composer.

```bash
composer install
cp .env.example .env              # set DB_*; set APP_ENV=local, APP_DEBUG=true
php bin/console key:generate      # paste the value into APP_KEY in .env
php bin/console migrate           # schema and default data
php bin/console user:create       # first Super Admin
php bin/console install:lock
php bin/console seed:demo         # optional demo data (Usama Asghar reference case, …)
php -S 127.0.0.1:8080 -t public bin/dev-router.php
```

Or skip the console steps and open `/install` in the browser.

## Tests

```bash
vendor/bin/phpunit --testsuite Unit          # pure payroll/leave engines, no database
TEST_DB_DATABASE=crew_hr_test TEST_DB_USERNAME=... TEST_DB_PASSWORD=... vendor/bin/phpunit
```

The suite covers all ten specification tests plus workflow, locking, rollback,
salary history, proration, payslip and email-queue cases. Integration tests
**drop all tables** in the test database, so never point them at real data.

## Production build

```bash
bash bin/build-release.sh         # build/crew-hr-<version>.zip, including vendor/ and face models (~9 MB)
bash bin/deploy-hostinger.sh      # optional SSH deploy; see the script header for variables
```

## Defaults (all editable in Settings)

Company **CREW INNOVATIONS** · Currency **PKR (Rs.)** · Timezone **Asia/Karachi** ·
Monthly paid leave **2** · Working days **26** · Weekly off **Sunday**.

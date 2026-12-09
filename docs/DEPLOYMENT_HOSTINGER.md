# Deploying to Hostinger — `hr.crewinnovations.tech`

This guide takes you from an empty Hostinger account to a working HR system.
It needs **only hPanel** (File Manager, Databases, Cron Jobs). Node.js and
Docker are not needed, and neither is SSH or Composer on the server.

Tested configuration: Apache/LiteSpeed with `.htaccess`, PHP 8.3 and 8.4, MariaDB 10.11 / MySQL 8.

---

## What you upload

Upload the release ZIP **`crew-hr-1.0.0.zip`**. It already contains the
production `vendor/` folder (Dompdf and PHPMailer). You can build it yourself with
`bash bin/build-release.sh`, which writes it to `build/`.

```
crew-hr/
├── public/          ← the only folder that should be web-visible
├── app/ config/ routes/ views/ database/ bin/ vendor/
├── storage/         ← private data: payslips, uploads, logs, backups
├── .htaccess        ← safety net if the document root is the project folder
└── .env             ← created by the installer (never uploaded to Git)
```

---

## Step 1 — Create the subdomain

hPanel → **Domains → Subdomains** → create `hr` for `crewinnovations.tech`.

* Tick **Custom folder for subdomain** and enter **`hr/public`**. The document root
  then becomes `public_html/hr/public`. This is the recommended setup.
* If you leave the default (`public_html/hr`), it still works: the included
  `.htaccess` routes every request to `public/` and returns **403** for `.env`,
  `app/`, `config/`, `storage/`, `vendor/`, `bin/` and `database/`.

## Step 2 — Create the MySQL database

hPanel → **Databases → Management**:

1. Database name, e.g. `u123456789_crewhr`
2. Username, e.g. `u123456789_crewhr`
3. A strong password (store it in your password manager)

Note the **host**. It is `localhost` on Hostinger shared hosting.

## Step 3 — Set the PHP version

hPanel → **Advanced → PHP Configuration** → choose **PHP 8.2 or newer** (8.3 recommended).
In **PHP extensions**, make sure these are enabled: `pdo_mysql`, `mbstring`, `openssl`, `fileinfo`, `gd`, `zip`, `curl`.
They are enabled by default on Hostinger.

## Step 4 — Upload the application

hPanel → **Files → File Manager** → open `public_html`:

1. Create the folder `hr` if it does not already exist.
2. Upload `crew-hr-1.0.0.zip` into `public_html/hr`.
3. Right-click the ZIP → **Extract** into the current folder, then delete the ZIP.

You should now have `public_html/hr/public/index.php`, `public_html/hr/app/…` and so on.

> **SSH alternative** (Premium/Business plans): set the `HOSTINGER_*` variables
> described in `bin/deploy-hostinger.sh` and run `bash bin/deploy-hostinger.sh`.
> Later updates use the same command, and it keeps `.env` and `storage/`.

## Step 5 — Enable HTTPS

hPanel → **Security → SSL** → install the free SSL for `hr.crewinnovations.tech`,
then enable **Force HTTPS**. The app's `.htaccess` also redirects HTTP to HTTPS and
sends HSTS once HTTPS is active.

## Step 6 — Run the installer (configures the database and creates the admin)

Open **https://hr.crewinnovations.tech/install**:

1. All requirement rows should show **OK**.
2. **Database**: host `localhost`, port `3306`, plus the name, user and password from Step 2.
3. **Company**: `CREW INNOVATIONS`, `Faisalabad, Pakistan`, URL `https://hr.crewinnovations.tech`.
4. **Administrator**: your name, email and a strong password (10+ characters, letters and numbers).
5. Click **Install**.

The installer:

* creates all tables (`database/migrations/0001_initial_schema.sql`),
* loads the default roles, permissions, leave types and departments,
* writes `.env` with a freshly generated `APP_KEY` and `CRON_TOKEN` (file mode 640),
* creates your Super Admin account,
* **locks itself**: `/install` returns 404 from then on.

> If `.env` cannot be written, the installer shows its content. Create
> `public_html/hr/.env` in File Manager, paste the content, and submit again.

**Manual alternative (phpMyAdmin):** import
`database/migrations/0001_initial_schema.sql`, copy `.env.example` to `.env`,
fill it in, then still open `/install`. It detects the imported schema, seeds the
default data and creates the admin.

## Step 7 — Migrations on later updates

When you upload a newer release, run it once over SSH or as a one-off cron job:

```
php /home/u123456789/domains/crewinnovations.tech/public_html/hr/bin/console migrate
```

Migrations are tracked in the `migrations` table, so running the command again is safe.

## Step 8 — Configure email (Hostinger Email)

1. hPanel → **Emails** → create a mailbox such as `hr@crewinnovations.tech`.
2. In the app: **Settings → Email**:
   * Transport: **SMTP**
   * Host `smtp.hostinger.com`, Port **465**, Encryption **SSL/TLS**
   * Username `hr@crewinnovations.tech`, and that mailbox's password (stored encrypted)
   * From email `hr@crewinnovations.tech`, From name `Crew Innovations HR`
3. Click **Send test**. The test email should arrive within a minute.

To improve deliverability, make sure SPF/DKIM are enabled for the domain under hPanel → Emails → **DNS records**.

## Step 9 — Cron job (email queue, push notifications, sign-out reminders, absences, backups)

hPanel → **Advanced → Cron Jobs** → *Custom*, **every minute** (`* * * * *`), or every 5 minutes (`*/5 * * * *`)
if your plan does not allow every minute. With every 5 minutes, timed actions such as the "Please sign out"
reminder and the no sign-out rule can arrive up to 5 minutes late:

```
/usr/bin/php /home/u123456789/domains/crewinnovations.tech/public_html/hr/bin/cron.php
```

Replace `u123456789` with your account username, shown in File Manager's path bar.

If cron is unavailable, the app still works:

* bulk payslip emails are sent while the sending page is open (5 at a time), and
* light tasks also run after normal page loads (`WEB_SCHEDULER=true`).

An HTTP trigger also exists: `https://hr.crewinnovations.tech/cron/run?token=<CRON_TOKEN from .env>`.


## Step 10 — Watchdog (automatic repair + outage emails)

Add a second cron job in hPanel → **Advanced → Cron Jobs**, every 5 minutes (`*/5 * * * *`):

```
/usr/bin/php /home/u123456789/domains/hr.crewinnovations.tech/public_html/bin/watchdog.php --quiet
```

Every run it checks the database, storage, disk space, the public site and whether all Crew
Trackers dropped off at the same moment (employees cannot reach the server). When something is
wrong it repairs what it can by itself (reconnects MySQL, stops hung PHP processes, clears stuck
scheduler locks, deletes expired session files, runs the scheduler). If the problem is still
there after two runs it emails the super admins (plus `ALERT_EMAIL` in `.env`), reminds them
hourly, and emails again when the site is back. Log: `storage/logs/watchdog.log`.

Test the email: `php bin/watchdog.php --test-email`

Backup from outside: `.github/workflows/watchdog.yml` checks the site from GitHub every
30 minutes. If it is down it runs the repair over SSH and opens a GitHub issue that @mentions the
owner (GitHub emails it); the issue is closed automatically when the site is back.

## Steps 10–15 — Go-live checks

| # | Test | Where | Expected |
|---|------|-------|----------|
| 10 | Login | `/login` | Dashboard loads; five wrong passwords lock the account for 15 min |
| 11 | Employee | Employees → Add employee | Profile saved, salary appears in history |
| 12 | Attendance | Attendance → click a day | Badge appears; paid-leave balance updates |
| 13 | Payroll | Payroll → Calculate → Review → Approve → Finalize | Totals are correct; attendance for that month becomes read-only |
| 14 | Payslip | Payroll → Generate Payslips → Payslip | PDF `Payslip_Name_Month_Year.pdf` downloads |
| 15 | Email | Payroll → Send Payslips → *Specific employee* (yourself) | Email with the PDF arrives; Email Logs shows **Sent** |

Also check that these return **403 Forbidden**:
`https://hr.crewinnovations.tech/.env`, `/storage/`, `/config/app.php`, `/vendor/autoload.php`.

## Uptime monitoring

`GET https://hr.crewinnovations.tech/api/health` returns `{"ok":true,…}` with HTTP 200 when the database and file storage
work, and HTTP 503 otherwise. It reveals no private data. Point a free monitor (e.g. UptimeRobot, *HTTP(s) – Keyword*, keyword
`"ok":true`, every 5 minutes) at it to be alerted if the site goes down. With Slack configured (Settings → Slack), unexpected
errors are also posted to the HR channel, at most once every 10 minutes.

## After go-live

* Change `APP_DEBUG` to `false` (the installer already writes this).
* **Backups:** a daily compressed backup is stored in `storage/backups` (Settings → Backups).
  Hostinger also keeps its own backups. Download a copy off the server regularly; see `docs/BACKUP.md`.
* **Updates:** upload the new release, overwriting everything **except** `.env` and `storage/`.
  Then run `bin/console migrate`.
* **Employee portal** (optional): Settings → Employee portal → enable. Then under
  Users → New user, choose role *Employee* and link the user to their employee record.

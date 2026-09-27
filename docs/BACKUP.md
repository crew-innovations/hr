# Backup and restore

The database holds salary records, so back it up in at least two places.

## Automatic (built in)

* The cron job (`bin/cron.php`) writes a compressed dump once a day to
  `storage/backups/backup-YYYYMMDD-HHMMSS.sql.gz`, outside the web root.
* The newest `BACKUP_KEEP` files (default 14) are kept. Set `BACKUP_ENABLED=false` in `.env` to disable this.
* **Settings → Backups** lists the files, can create one on demand, and downloads them.
  Only Super Admins have access.
* It is pure PHP, so no `mysqldump` or shell access is needed on shared hosting.

## Full backup: database + files (1.2)

**Settings → Backups → Create full backup** writes `storage/backups/full-YYYYMMDD-HHMMSS.zip` containing:

* `database/backup-….sql.gz`: a fresh database dump,
* `storage/uploads/…`: employee documents, profile photos, allowance receipts, company logo, and (optionally) sign-in selfies,
* `storage/payslips/…`: generated payslip PDFs,
* `README.txt`: restore steps.

The newest 3 full backups are kept. **`.env` is not included** because it holds the database password. Keep a copy of it
separately: `APP_KEY` is needed to read encrypted settings (SMTP password, Slack token).

To restore files, unzip the archive and copy `storage/` over the app's `storage/` folder. Then restore the database as described below.

## What is kept, and for how long

| Data | Kept |
|---|---|
| Attendance, leave, payroll, payslips, advances, allowances, audit log | forever (never deleted automatically) |
| Sign-in selfies | at least 180 days (Settings → Attendance sign-in), then removed; the sign-in record stays |
| Daily database backups | newest `BACKUP_KEEP` (default 14) |
| Full backups | newest 3 |

## Hostinger backups

hPanel → **Files → Backups** keeps daily and weekly account backups, covering both
files and databases (retention depends on your plan). Use it to restore the whole site.

## Manual backup

* **phpMyAdmin:** hPanel → Databases → phpMyAdmin → select the database → *Export* → *Quick*, SQL.
* **SSH:** `mysqldump -u USER -p DBNAME | gzip > crewhr-$(date +%F).sql.gz`
* **Files:** use *Create full backup*, or download `storage/payslips`, `storage/uploads` and `.env`. Without
  `APP_KEY` the encrypted SMTP password cannot be read; everything else still works.

Keep at least one copy **off the server**, such as an encrypted drive or company cloud storage, and download one monthly after payroll is finalized.

## Restore

1. Create an empty database, or empty the existing one.
2. **phpMyAdmin:** *Import* the `.sql.gz` file directly.
   **SSH:** `gunzip -c backup-….sql.gz | mysql -u USER -p DBNAME`
3. Make sure `.env` points to the database and keeps the same `APP_KEY`.
4. Sign in and check Payroll → History and a recent payslip.

A restore of the built-in backup has been verified to reproduce all tables and values exactly.

## Test your backups

Once a quarter, restore the latest backup into a scratch database and open a
few payslips. A backup that has never been restored is not really a backup.

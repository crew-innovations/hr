# Upgrade to 1.10.0 — Off-server backups & background-job (cron) health alert

Upload `crew-hr-1.10.0.zip` to `public_html`, extract and overwrite, then open the site once.
No database change. Two new settings pages appear under **Settings → Maintenance**.

## Off-server backups (email a copy)
Backups already run on the server, but they sit on the same hosting account. This emails a copy off-site
so a hosting failure cannot take the backups with it.
* **Settings → Maintenance → Email a database backup off the server** (off by default).
* **How often:** every day, or once a week (Monday).
* **Email the backup to:** one or more addresses (commas), or leave empty to send to all admin accounts.
* A small gzip-compressed SQL backup is attached. If it is larger than the limit (default 20 MB) it is not
  attached; you get a note to download it from **Settings → Backups** instead.
* Note: this is the **database** only. The full backup with documents and photos stays under Settings → Backups.
  Keep a copy of your `.env` (APP_KEY) too, so encrypted settings can be read when restoring.

## Background-job (cron) health alert
Reminders, absence marking, the remote time tracker, emails and push all depend on the cron job. If it stops,
attendance quietly breaks. Now you are warned.
* When no scheduled job has run for a while (default **30 minutes**), HR sees a red banner on every admin page
  and gets one notification (and email). It points to hPanel → Advanced → Cron Jobs.
* **Settings → Maintenance:** turn the warning on/off and set the minutes (set a little above your cron interval).
* The warning clears by itself as soon as the cron job runs again.

Reminder: the cron job should run **every minute** (`* * * * *`) for on-time reminders and tracking.

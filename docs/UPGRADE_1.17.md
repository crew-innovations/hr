# Upgrade to 1.17.0 — Store screenshots in Google Drive

Upload `crew-hr-1.17.0.zip`, extract and overwrite, open the site once. No new
migration and no data changes.

## What's new
You can now store remote-tracker screenshots in **your own Google Drive**
(personal Gmail, free 15 GB) as an alternative to Cloudflare R2 / S3 or this
server. Screenshots upload **straight from the worker's computer to Google** — they
never sit on your HR server — are **visible on the dashboard** as usual, and are
**deleted automatically after the keep time** (default 2 days, set in Settings →
Remote work → "Delete screenshots after").

### Turn it on
1. **Settings → Remote work → "Where screenshots are stored" → External — Google Drive.**
2. Follow the on-screen steps (and **docs/REMOTE_STORAGE.md → Option C**):
   create a Google OAuth client, add the redirect URI shown on the page, paste the
   client ID + secret, **Save**, then press **Connect Google Drive** and allow access.

After upgrading, re-download the **Crew Tracker app** (Remote workers → Crew
Tracker app) and give the updated one to staff so it knows how to upload to Drive.

## Good to know
- The app only touches files **it creates** in your Drive (it can't see your other files).
- Deletion relies on the **cron job** running (Google Drive has no auto-expire rule);
  Cloudflare R2 can auto-expire on its own, so R2 is still the lowest-maintenance option.
- Switching storage only affects **new** screenshots; existing ones stay where they are.
- Nothing changes for employees — the desktop app handles it automatically.

## Also in this line (recap)
- 1.16.0: external S3 / Cloudflare R2 storage; **Send message** to any employee.
- 1.15.0: "Your attendance is not marked" reminders (hourly, max 2, skips leave).
- 1.14.0: Crew Tracker desktop app + combined Absence & Unpaid Leave.

# Upgrade to 1.16.0 — Screenshots off the server + send a message to any employee

Upload `crew-hr-1.16.0.zip`, extract and overwrite, open the site once (migration
`0020` runs automatically and adds a few columns to the screenshots table). No
existing data changes; everything keeps working as before.

## 1. Keep tracker screenshots off your server (optional)
When you have many remote workers, saving every screenshot on the HR server can
load a small/shared host. You can now have the **Crew Tracker app upload
screenshots straight to a storage bucket** (Cloudflare R2, Amazon S3, Backblaze
B2, Wasabi…). The pictures never pass through or sit on your HR server, so the
server load from screenshots almost disappears.

Turn it on in **Settings → Remote work → Where screenshots are stored → External
storage**, then fill in the endpoint, bucket and keys. Full step-by-step setup
(with the recommended **Cloudflare R2**, which is cheap and has no download fees)
is in **docs/REMOTE_STORAGE.md**.

- Default stays **This server** — nothing changes unless you switch it on.
- HR views screenshots and downloads the ZIP exactly as before.
- Your secret key is stored encrypted. The bucket stays private.
- Nothing changes for employees; the desktop app handles it automatically.
  (Make sure your workers have the current Crew Tracker app — download it again
  from **Remote workers → Crew Tracker app** after upgrading.)

## 2. Send a message to any employee (or everyone)
New **Send message** page (left menu, under Announcements — for anyone who can
manage announcements). Pick **one employee or everyone**, type a title and
message, and send it as an **app notification + phone alert**, with an optional
**email** copy. Handy for "please mark your attendance", reminders, or a quick
note to one person.

## Good to know
- Both features need the background scheduler/cron running, like the rest of the
  system.
- Switching screenshot storage only affects **new** screenshots; ones already on
  the server stay until they expire.

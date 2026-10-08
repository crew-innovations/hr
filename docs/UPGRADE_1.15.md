# Upgrade to 1.15.0 — "Your attendance is not marked" reminders

Upload `crew-hr-1.15.0.zip`, extract and overwrite, open the site once (a new
migration `0019` runs automatically and adds one small table,
`attendance_reminders`). No existing data changes.

## What's new
Employees who use **app sign-in** and have **not marked attendance** on a
working day now get reminded automatically — an **app notification, a phone
alert and an email**, all saying *"Your attendance is not marked."*

- The first reminder is sent **one interval after their shift starts** (default
  1 hour after), and another **one interval later** — **2 reminders in total**
  by default.
- Reminders stop as soon as they sign in, and once sign-in closes for the day
  (after that the usual auto-absent takes over).
- **Anyone on leave is skipped** — whether their leave is already approved, or
  their leave request is still waiting for HR. Remote workers are skipped too
  (the Crew Tracker app already nudges them).

## Settings (Settings → Attendance)
- **Remind employees who have not marked attendance** — on/off (on by default).
- **Minutes between reminders** — default **60**.
- **How many reminders to send per day** — default **2**.

So the default behaviour matches "remind every hour, twice". Change the numbers
if you want, e.g. 3 reminders 45 minutes apart.

## Good to know
- Reminders ride on the same background scheduler as everything else, so the
  cron job (or regular site visits) must be running — the same requirement as
  auto-absent and emails.
- Each employee needs an app login and (for the email) an email address on file;
  the phone alert needs notifications turned on in their Crew app.

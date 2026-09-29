# Version 1.7 — absence emails, phone notifications, automatic clean-up

## Absence emails
When an employee is marked **Absent** (automatically for no sign-in, by HR, or from the attendance machine):
* the **employee** gets an email, a notification in the app and a push on the phone:
  *"You were marked absent on Tue, 29 Sep 2026"*, with what to do if it is wrong;
* **HR** (everyone who can edit attendance) gets the same by email and notification, with a link to the day.
* Optional: **Settings → Attendance → Also send absence emails to** a shared mailbox such as hr@crewinnovations.tech.
* Only absences of the last 7 days, and only once per employee and day. Correcting an old month sends nothing.
* Each part can be switched off under **Settings → Attendance**.

## Phone push notifications (required for employees)
* Everything that appears under the bell (absence, leave approved or rejected, payslip ready, allowance paid,
  promotion…) also appears as a **notification on the phone**, even when the app is closed.
* Employees see a **Turn on notifications** screen in the app and must press **Allow**. If they blocked
  notifications before, the screen shows how to turn them back on (Android and iPhone).
* iPhone: needs iOS 16.4 or newer, with Crew opened from the home screen (the installed app).
* HR and admin accounts are not forced. They can turn notifications on (and send themselves a test) from the account
  menu → **Phone notifications**.
* Setting: **Settings → Employee portal → Employees must turn on phone notifications**.
* Nothing to set up: the site creates its own push keys on first use. No Firebase or other account is needed.

## Automatic clean-up (keeps the server light)
Every 15 minutes the system deletes records that are no longer needed:
* **Sign-in log entries** (photo, IP, location, face score): 1 hour after each sign-in / sign-out. The attendance
  itself (present / late / absent, sign-in and sign-out times) is always kept. Setting: **Settings → Attendance
  sign-in → Delete sign-in log entries after (minutes)**; 0 keeps them.
* **Notifications** older than 7 days (setting: **Settings → Employee portal**).
* Sent emails older than 30 days, sent push / Slack messages after 1–2 days, sign-in attempts after 7 days,
  "blocked network" records after 7 days.

Never deleted: employees, attendance, leave, payroll, payslips, advances, allowances and the audit log.

Upgrade as usual: upload `crew-hr-1.7.3.zip` to `public_html`, extract and overwrite, then open the site. The
database update runs automatically.

## 1.7.1 — sign-in closes 3 hours after start
* Sign-in now **closes 180 minutes after work start** (09:00 → 12:00). After that the Sign in button is disabled
  with the message *"Sign-in closed at 12:00 PM (more than 3 hours late), so today is marked Absent"*, and everyone
  who has not signed in is **marked Absent at 12:00**, not after office hours. The employee and HR get the absence
  email and notification then.
* Not affected: employees with approved leave or a pending leave request for the day, and anyone with an approved
  **morning half-day leave**, who can still sign in after lunch.
* The employee's sign-in card shows the closing time: *Opens 08:50 · late after 09:15 · closes 12:00*.
* Setting: **Settings → Attendance sign-in → Sign-in closes this many minutes after work start** (180; 0 = open
  until work end).
* Fixed: an employee marked absent automatically got a second, older "Marked absent" notice on top of the new absence
  alert.

## 1.7.2 — push test shows the real result; email footer
* **Test notifications** (account menu, or **Settings → Employee portal → Phone notifications → Turn on & send a
  test to me**) now sends straight away and shows what Google / Apple answered for each registered device, e.g.
  "Android (Google push): sent ✓", or the exact reason it failed.
* Pressing **Turn on notifications** always creates a fresh registration for the device, which fixes phones whose
  earlier registration had expired.
* **Settings → Employee portal** has a **Phone notifications** panel: server checks, how many devices are
  registered, and the last notifications with Delivered / Failed and the reason.
* If a phone's browser uses a notification service Crew does not support, the message names it and says to use
  Google Chrome (Android) or Safari (iPhone).
* **Emails:** the footer "This message contains confidential salary information" now appears only on payslip emails.
  All other emails say "This is an automatic message from … HR system. If something is not right, please contact HR."

## 1.7.3 — CNIC front and back, employee photo, employee guide
* **CNIC:** when the document type is CNIC, the employee (or HR) adds the **front** and the **back** separately. For
  each side they can **Take photo** with the camera or **Choose photo** from the gallery, and see a preview. Both
  sides are joined into **one** document (front above back, labelled). A single PDF or scan that already shows both
  sides still works.
* **Profile photo:** the HR employee form now shows the photo the employee added in the app ("Added by the employee —
  nothing to do here"). HR only picks a file to replace it. The employee's photo is used everywhere.
* **Employee guide — "How to use Crew":** account menu → **How to use Crew** (employees) or **Employee guide (PDF to
  share)** (HR). It covers installing the app, first sign-in and profile, notifications, daily sign-in / sign-out with
  the late rules, running late, leave, payslips, allowances and what to do when something does not work.
  **Download PDF** to share it on WhatsApp or print it. Times and rules are taken from your settings, so the guide
  always matches the office.

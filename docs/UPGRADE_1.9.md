# Upgrade to 1.9.0 — Fix my attendance, remote time tracker, daily break

Upload `crew-hr-1.9.0.zip` to `public_html`, extract and overwrite, then open the site once
(the database update runs automatically). **Set the cron job to every minute** if you have not already
(hPanel → Advanced → Cron Jobs → `* * * * *`), so screenshots, reminders and auto-attendance run on time.

## Fix my attendance (all employees)
* In the app: **Leave → Fix attendance**. The employee picks a recent day and the correct sign-in /
  sign-out times (forgot to sign out, phone problem, …) and sends it. **Nothing changes until HR approves.**
* HR sees it under **Leave requests** ("Fix attendance") with the asked times next to what is recorded,
  and approves or rejects. On approval the normal rules apply to those times (late, leaving early).
* Settings → Attendance: *"Fix my attendance": how many days back* (default 7).

## Remote time tracker (remote workers + approved work-from-home days)
* Set an employee's **Attendance source** to **Remote (time tracker on PC)**, or allow a one-off day:
  the employee asks in **Leave → Work from home**, or HR uses **Allow work from home** on the employee page.
* The employee opens Crew on a **computer** (Google Chrome or Microsoft Edge) → **Time tracker** →
  **Start work**, shares the **entire screen** and allows the activity check.
  * Screenshots are taken at **random moments** (Settings → Remote work → per hour, default 6).
  * Only **active** time counts (keyboard / mouse); idle time, a locked screen and the daily break do not.
  * The first Start of the day is the sign-in (late rules as in the office).
  * There is **no Stop button** in the app: tracking stops by itself at the end of office hours. A browser
    always shows its own "Stop sharing" bar which the employee can press, or they can close the tab — in
    either case **HR is notified at once** and the time stops counting.
  * **Away over an hour** (not started, stopped, or idle): the employee gets a phone reminder that the time
    does not count and the day will be **Absent** if they are not available (Settings → Remote work, default 60 min).
* **Attendance is decided automatically** after office hours from the tracked time — no manual HR entry:
  a full day of active time = Present (late stays late), at least half = Half Day Absent, less = Absent.
  A full day defaults to **office hours minus the break** (e.g. 09:00–18:00 with a 1-hour break = 8 h).
* HR → **Remote Workers**: live status, active / idle time, screenshots, and **Download ZIP** (per person or
  everyone) with a summary CSV.
* **Screenshots are deleted after 48 hours** to keep the server light (Settings → Remote work). HR gets a
  notification every evening to download the ZIP first. Tracked hours are kept.

## Daily break for everyone (e.g. lunch 1–2 PM)
* Settings → Attendance → **Daily break for everyone**, with a start and end time (default 01:00–02:00 PM).
* The remote tracker pauses during the break (no time counted, no screenshots), and the break is not part of
  the hours needed for a full day.

No settings are required to keep the old behaviour: the tracker is only used for employees whose source is
Remote or who have an approved work-from-home day; everyone else signs in as before.

## 1.9.1 — Activity tracking
* The tracker now shows an **activity %** (share of time with keyboard / mouse movement), like Upwork, in
  HR → Remote Workers and on the employee's tracker page. Sitting with the screen shared but not working
  shows a low %, turns **idle** and is **not counted**.
* Idle is detected across the whole computer (also in VS Code) and, as a backup, from activity in the Crew tab.
  Default idle cut-off tightened to **3 minutes** (Settings → Remote work).
* Closing the tab or stopping the share while tracking now shows a **browser warning** first; either way HR is
  notified and the time stops counting.

Upload `crew-hr-1.9.1.zip`, extract and overwrite, open the site once. No new settings required.

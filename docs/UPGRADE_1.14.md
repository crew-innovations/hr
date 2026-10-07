# Upgrade to 1.14.0 — Crew Tracker desktop app + combined Absence & Unpaid Leave

Upload `crew-hr-1.14.0.zip`, extract and overwrite, open the site once (a new
migration `0018` runs automatically and adds one table, `tracker_agents`). No
existing data changes. Shifts, remote-worker attendance and every other module
keep working exactly as before.

## What changed

### 1. The in-browser time tracker is gone; a desktop app replaces it
The old "share your screen in Chrome/Edge" tracker has been **removed from the
employee app**. Employee profiles now work without it. In its place is **Crew
Tracker**, a small desktop app that runs on each remote worker's computer and
talks to the HR system through a secure API. It captures the full screen, idle
time and random screenshots far more reliably and puts almost no load on the
server.

**Set it up (HR):**
1. **Remote workers** page → **Crew Tracker app** (top right) to download the
   installer/zip. Send it to your remote workers (or build a single
   `CrewTracker.exe` with the included `build_exe.bat`).
2. Next to each remote worker, click **Set up app**. A token (`cta_…`) is shown
   **once** — copy it and give it to that worker. Issuing a new token replaces
   the old one; **✕** revokes it.

**Worker:** install (see `SETUP.md` in the download), paste the site address and
token, press **Start**. Their sign-in, hours, activity and screenshots flow into
the same **Remote workers** page as before — now with a "Tracker app" column
showing whether each computer is set up and when it was last seen.

Nothing else about remote work changed: shifts, work-from-home days, the away
alerts and the end-of-day Present/Half-Day/Absent decision are identical.

### 2. Absence & Unpaid Leave are shown together
Because an absence and an unpaid leave are the same thing to the employee (a full
unpaid day off), they are now shown as **one combined figure** everywhere:
* the **payslip** — one "Absence & Unpaid Leave" deduction line and one tile;
* the **employee's Attendance tab** — an "Absence & Unpaid Leave" total for the month;
* the **Attendance report** — the separate "Absent" and "Unpaid Leave" columns
  are merged into one "Absence & Unpaid Leave" column.

The **money is unchanged** — both were always deducted at the same daily rate;
only the presentation is combined.

## Good to know
* Keep a backup before upgrading, as always.
* Remote workers must install the desktop app to be tracked; until they do, their
  "Tracker app" column shows **No token** and they will not be marked present
  automatically on work-from-home days.
* The agent token is per employee and secret — anyone with it can track as that
  person. If one leaks, click **New token** to rotate it instantly.
* The desktop app needs no admin rights and only connects to your HR site.

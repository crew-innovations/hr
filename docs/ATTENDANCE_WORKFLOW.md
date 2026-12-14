# CREW INNOVATIONS HR — Attendance Workflow

This document explains how attendance works in the HR system, end to end: how
employees mark attendance, how the system decides each day's status, how late
arrivals and early leaving are handled, and what HR can do. Times, grace
periods and toggles mentioned here are **settings** (Settings → Attendance /
Employee portal) — the defaults are given, but your live values may differ.

---

## 1. Attendance methods (per employee)

Every employee has an **Attendance source** on their profile. It decides how
their attendance is captured:

| Source | How attendance is marked |
|--------|--------------------------|
| **App sign-in** (`web`) | Employee signs in/out from the Crew app with a selfie, at the office (Wi-Fi + GPS). The normal office method. |
| **Remote tracker** (`remote`) | Remote worker shares their screen on a PC and presses *Start work*; worked time is tracked automatically. |
| **Biometric** (`biometric`) | A fingerprint/face device at the office pushes punches to the system. |
| **CSV import** (`csv`) | HR uploads an attendance file. |
| **Manual** (`manual`) | HR enters attendance by hand. |

Plus one flag:

- **Always present (Work-from-home, no tracker)** (`auto_present`): the person is
  marked **Present** automatically on every working day — HR never has to sign
  them in. Used for trusted WFH staff who don't use the tracker.

---

## 2. Attendance statuses

Every day resolves to one status. Salary impact is in **half-days**.

| Status | Meaning | Salary effect | Leave balance |
|--------|---------|---------------|---------------|
| **Present** | Worked the full day | Full pay | — |
| **Absent** | No work, no leave | −1 day | Not used |
| **Leave (full day)** | Approved paid leave | Paid from balance; unpaid if balance exhausted | −1 day |
| **Unpaid Leave** | Approved leave without pay | −1 day | Not used |
| **Half Day Absent** | Worked half, absent the other half | −0.5 day | Not used |
| **Half Day Leave** | Half-day paid leave | Paid from balance (no deduction while balance remains) | −0.5 day |
| **Half Leave + Half Absent** | Half leave + half absent (e.g. late *and* left early) | −0.5 day + 0.5 from balance | −0.5 day |
| **Public Holiday** | Company holiday | Paid | — |
| **Weekly Off** | Weekly off day | Paid | — |

---

## 3. App sign-in (the main office flow)

### What must be true to sign in

When an employee opens the Crew app and presses **Sign in**, the system checks,
in order:

1. **Portal sign-in is turned on** (Settings).
2. **Profile is approved** by HR.
3. **Face is enrolled** (if face verification is on).
4. **At the office** — this is the "place check":
   - **Wi-Fi / network:** the request must come from an office internet address
     (office IP). If the office router restarts and gets a new address, HR is
     notified so they can mark it "Use as office network".
   - **GPS location:** the phone's location must be within the office radius
     (default 150 m), and precise enough. (Whether Wi-Fi, GPS, or either is
     required is a setting — default: **either** one is enough.)
5. **It's a working day** (not a weekly off or public holiday) and the person is
   employed on that date.
6. **Within the sign-in window:**
   - Opens at **08:50 AM** (default) — before that, "Sign-in opens at…".
   - Office end (default 06:00 PM) — after that, "Office hours are over".
   - Sign-in **closes** a set time after start (default 3 hours). After it
     closes, the day is **Absent** (unless HR acts).

### Taking the selfie (face + liveness)

- The employee takes a **live selfie**. The browser computes a face descriptor
  and the server compares it to their enrolled face.
- If a **liveness** check is on, they must complete a head-turn first (stops
  photos-of-photos).
- **Face doesn't match →** the attempt is rejected, the employee gets an instant
  push + email ("Face rejected…") as a security alert, and after **3 failed
  face attempts in a day** HR is notified to check the sign-in log.
- Every attempt (accepted or rejected) is logged with its photo, IP, GPS, and
  face-match score.

### What status the sign-in produces

Based on sign-in time vs. office start + grace (default 15 min):

- **On time** (≤ start + grace) → **Present**.
- **Late, with a late notice** → **Half Day Leave** (paid half day). The
  employee must have sent an *"I'll be late"* notice before start time.
- **Late, without a notice** → **Half Day Absent** (0.5 day deducted).

When someone is marked late, HR is notified, and optional Slack alerts/DMs can
fire. (The Slack DM even reminds the employee to use "I'll be late" next time.)

---

## 4. Sign-out & leaving early

The employee presses **Sign out** when leaving.

- **Normal sign-out** (at/after the allowed time, default office end − grace):
  the day stays as it was (Present, etc.), and worked hours are recorded.
- **Leaving early** (before the allowed sign-out time, on a Present day):
  - **With an approved "Leave early" request** → **Half Day Leave** (paid).
    *Note:* signing out after the "counts as present" time (default **4:00 PM**)
    keeps it a full **Present** day even with early-leave approval.
  - **Without approval** → **Half Day Absent** (0.5 day deducted). If HR later
    approves a "Leave early" request for that day, it becomes Half Day Leave.
- HR is notified of early sign-outs (approved or not).

---

## 5. Forgot to sign out (missing sign-out)

Handled automatically after office hours:

1. **Reminder** — a set time after office end (default 15 min), anyone still
   signed in gets a "Please sign out" push.
2. **Penalty** — if still not signed out by the deadline (default 60 min after
   office end), the day is downgraded:
   - **Present → Half Day Absent**
   - **Half Day Absent → Absent**
   - **Late day (Half Day Leave for late arrival) → Absent**
   - A genuine half-day-leave day keeps its leave; only a reminder is sent.
3. **Recovery** — if the employee **signs out later from the office** (or HR
   edits the day), the original status is **restored**.

---

## 6. Remote worker time tracker

For employees whose source is **Remote tracker**:

- They open the portal on a **PC (Chrome/Edge)**, **share their whole screen**,
  and press **Start work**. Tracking only runs **inside office hours**.
- The browser sends a **heartbeat every minute** reporting keyboard/mouse
  activity — **only active time counts**. Idle time (default 5 min of no
  activity) and locked-screen time don't count.
- **Screenshots** are taken at random (default ~10 per hour) for HR review, and
  **deleted after 48 hours** (HR can download a ZIP before that).
- **Distraction windows:** certain window titles (e.g. YouTube) count as idle.
  HR can **allow specific apps per employee** (e.g. "whatsapp" for a support
  person) so they're never flagged, and those stay recorded.
- **End of day:** the tracked active time decides the status:
  - Full day → as signed in (Present, or Half Day Absent if late start)
  - At least half a day → **Half Day Absent**
  - Less → **Absent**

---

## 7. Biometric devices

For the **Biometric** source:

```
raw punches  →  biometric_logs  →  daily summary  →  attendance_records
```

- Devices send punches by **push** (`POST /api/biometric/logs`, API key
  required) or the system **pulls** from them (every 5 min).
- Each employee-day's punches become **check-in (first)** / **check-out (last)**,
  worked and late minutes, and a status (Present / Half Day Absent / Absent).
- HR manages devices and API keys under **Settings → Biometric**, and can run a
  manual **Sync** or **Process** at any time.

---

## 8. HR tools

Under **Attendance** in the admin panel:

- **Attendance board / day view** — see everyone's status for a day; drill into
  a person.
- **Manual entry** — HR records a sign-in/out or a status for any employee
  (phone/camera/Wi-Fi problem, forgot to sign out, leave, etc.). A **reason is
  required**; the entry is audited, shown as "Manual (HR)" in the log, and the
  employee is notified.
  - Status **"Auto"** applies the same late/early rules as the app.
  - Any specific status (Present, Absent, Leave…) is used as given. Marking a
    day **Present** clears any stale late charge.
- **Sign-in log** — every sign-in/out attempt with photo, IP, GPS map link,
  face-match score, liveness and result.
- **Import** — upload a CSV/attendance file.
- **Mark absentees now** — force the auto-absent run immediately; it also
  **explains why** anyone isn't marked yet (sign-in still open, pending leave,
  day off, etc.).

**Important:** attendance for a month **cannot be changed once that month's
payroll is finalized/locked** (the system refuses the edit).

---

## 9. Automated background jobs (cron)

These run on a schedule and keep attendance correct without HR:

| Job | What it does |
|-----|--------------|
| **Mark absentees** | After sign-in closes, marks **Absent** anyone (app/remote) with no record and no pending leave. Can be toggled off. |
| **Mark auto-present** | Marks WFH "always present" staff **Present** on each working day. |
| **Sign-in reminders** | Nudges app employees who haven't signed in (push + email), a couple of times, until sign-in closes. |
| **Missing sign-out check** | Sends sign-out reminders and applies the no-sign-out penalty (section 5). |
| **Remote tracker close** | Finalises remote workers' day from tracked time. |
| **Biometric sync** | Pulls punches from pull-type devices and processes them. |
| **Prune sign-in log / selfies** | Deletes old sign-in photos to save storage (records are kept). |

All jobs **catch up** over the last few days in case a run was missed, and they
**skip locked payroll months**.

---

## 10. Quick reference — key settings

- **Office hours:** work start / end, per-shift windows supported.
- **Grace period:** minutes after start still counted on-time (default 15).
- **Sign-in opens at:** default 08:50 AM.
- **Sign-in closes after:** minutes after start before the day is Absent
  (default 180 = 3 hours).
- **Office network (IPs) / Office location + radius / Office check mode**
  (wifi / location / both / either).
- **Face verification** on/off, **liveness** on/off, **face-match threshold**.
- **Early leave:** "counts as present after" time (default 4:00 PM), leave type
  used.
- **Late notice / early leave** leave types.
- **Missing sign-out:** reminder minutes, penalty minutes.
- **Auto-absent** on/off; **sign-in reminders** on/off, count, interval.
- **Remote tracker:** on/off, screenshots per hour, idle minutes, distraction
  words, per-employee allowed apps.
- **Slack late alerts / DMs** on/off.

---

## 11. Crew SRM (sales system) integration — sales staff only

Business developers also have a daily **sales target** in the Crew SRM. When the
SRM integration is switched on (**Settings → SRM integration**, OFF by default)
and an employee is in the **SRM employees** list, these extra rules apply on top
of the normal attendance rules above. Everyone not in that list is unaffected.

- **One login.** HR is the master for logins. When a sales employee's password
  is set/changed/reset — or right after they next sign in to HR — it is sent to
  the SRM, so they use the **same email + password** in both. Passwords are
  never stored or logged. The settings screen shows an **"SRM login readiness"**
  box (how many have sent their password, who is still waiting).
- **Sign-out gate.** A sales employee may not sign out of the office until their
  SRM target is reached (or the SRM admin gives extra time / excuses the day).
  When they press Sign out, HR asks the SRM first; if the target isn't met, the
  sign-out is refused with a message. An approved **Leave early** or a leave for
  the day bypasses the gate (normal HR rules apply). If the SRM can't be reached,
  the sign-out is **allowed** (people are never locked in) and HR is notified.
- **Daily-target attendance.** The SRM decides each sales day (target reached →
  Present; 1st/2nd miss of the month → warning, still Present; 3rd miss+ →
  half day). HR applies exactly what the SRM says: on a **half day** the HR
  status is downgraded (Present → Half Day Absent; Half Day Leave → Half Leave +
  Half Absent; Half Day Absent → Absent). If the SRM later excuses/completes the
  day, HR **restores** the earlier status. Locked payroll months are never
  changed (HR is notified instead).
- **Warnings.** On a 1st/2nd miss the employee gets an HR warning (push + email);
  on a 3rd miss+ a half-day notice. If the day is later excused, the notice is
  withdrawn.
- **Office hours** come from HR; the SRM aligns to them automatically — the SRM
  admin sets nothing. HR sends the company hours to the SRM (and each person's
  shift hours), and the SRM uses a person's **work-end** as their target deadline.
- **Who is an SRM person** is set on the **employee form** ("SRM access" + SRM
  role: Team member / Admin). Turning access off signs them out of the SRM.
- **Behind target after office end → work from home.** A sales person may leave
  and keep working from home; they do **not** sign out (the place check would
  fail). HR signs them out automatically when the SRM day closes (target reached,
  deadline passed, or excused) — no selfie, no place check, no penalty.
- **No sign-out by office end** is still a Half Day Absent under the normal HR
  rule, **except** for a sales person whose SRM day is still open (on extra time).

*Everything above is how the system behaves today. If you want any rule changed
(grace time, how late maps to a status, the office radius, etc.), it's a settings
change — tell HR or the developer the value you want.*

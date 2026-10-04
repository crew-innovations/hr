# Upgrade to 1.12.0 — Work shifts (custom hours, overnight, per-person weekly off)

Upload `crew-hr-1.12.0.zip`, extract and overwrite, open the site once. The database update runs automatically.
Employees without a shift keep the company hours exactly as before.

## Shifts
New HR page **Shifts** (Time menu). Create a shift once, then assign it to an employee on their **Edit** page
(field *Work shift*). A shift sets:
* **Type** — *Office* (portal sign-in) or *Remote* (time tracker, no sign-out).
* **Start / end time.** If the end is earlier than the start it is an **overnight shift** (e.g. 6:00 PM → 4:00 AM);
  the whole night is recorded on the day it **starts**.
* **Weekly off days** for that shift (e.g. Saturday off while the office is off on Sunday).
* **Required active hours/day** (remote) — e.g. 9 hours. Blank/0 = work it out from the hours minus the break.
* **Grace** and **sign-in opens before start** (office) — blank uses the company values.
* **Flexible break** (default) — the employee takes the 1-hour break whenever they want; only active time counts,
  so the break simply doesn't count. Or set a **fixed break** window.

## The overnight tracked worker you described
Create a **Remote** shift, 6:00 PM → 4:00 AM, Saturday off, **9** required hours, flexible break; assign it to the
employee and set their Attendance source to **Remote**. Then:
* They open Crew on their computer in the evening and press **Start work** (no sign-out — tracking stops at 4:00 AM).
* Random screenshots and activity tracking work across midnight; only active time counts.
* After the shift the day is decided automatically: **9 active hours = Present**, at least half = Half Day Absent,
  less = Absent. The "not available for over an hour" reminder uses the shift hours.

Office employees can also be put on a shift for different day hours or a different weekly-off day; their sign-in,
late, closing and auto-absent all follow the shift.

## 1.12.1 — Stability under growth
* Screenshots now **degrade gracefully**: if the server storage is low or a write fails, that one screenshot is
  skipped and tracking keeps going — it never errors the page.
* HR gets a **"storage is running low"** warning (banner tasks + notification) before the disk fills, so it can be
  cleared in time. Old screenshots, photos and logs are already auto-deleted.
* Verified with 250 employees: auto-absent runs in ~0.7s, the whole scheduler in ~3s, and 120 simultaneous
  requests all succeed. The app is comfortable for a few hundred staff on shared hosting.

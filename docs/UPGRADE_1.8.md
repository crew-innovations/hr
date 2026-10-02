# Version 1.8 — document requests, employee profile PDF, leaving early needs approval

## HR asks for documents
* Employee → **Profile & documents**: **Ask for a document** (any type, with a message), or **Ask to re-upload** next to
  an existing document (e.g. "The CNIC photo is blurred").
* The employee gets a notification in the app, on the phone and by email. The app shows *"HR asks you for …"* on
  Home and Profile with **Upload now**, and the upload form opens with the right document type selected.
* When the employee uploads it, the request is closed automatically and HR is notified. A re-uploaded document
  replaces the old one. Open requests are listed on the employee page and can be cancelled.

## Employee profile PDF
Employee page → **Profile PDF**: a designed one-page profile with photo and company logo, employee ID, joining date and
time with the company, personal, contact and emergency details, salary with allowances (only for users who may see
salaries), bank details (account numbers masked), this month's attendance and leave, and the list of documents.
Every download is recorded in the audit log.

## Leaving early needs HR approval
* Signing out **before the end of office time** without approval turns a **Present** day into **Half Day Absent**.
  The app warns first ("… you will be marked HALF DAY ABSENT. Ask HR first. Sign out anyway?") and HR is notified.
* Employees ask in the app: **Leave → Leave early** (date, time, reason). HR approves or rejects it under
  **Leave requests**, where it shows as *Leave early*.
* With an **approved** request the employee can sign out from that time and stays **Present**. If HR approves after
  the employee already left, the day changes back to Present automatically.
* The sign-in card shows "Sign out from 06:00 PM · Need to leave earlier? Ask HR first", or the approved time.
* Setting: **Settings → Attendance sign-in → Signing out this many minutes before work end is not "leaving early"**
  (0 = from the work end time exactly).
* The employee guide (How to use Crew) has a new section on leaving early.

Upgrade as usual: upload `crew-hr-1.8.0.zip` to `public_html`, extract and overwrite, then open the site. The
database update runs automatically.

## 1.8.1 — Saturday hours, notifications during onboarding

### Saturday office hours
* **Settings → Attendance → Saturdays have different office hours**, then set the **Saturday start time** and
  **Saturday end time** (e.g. 10:00 AM – 02:00 PM). Saturday must not be ticked as a weekly off day.
* On Saturdays the late time, the sign-in closing time (e.g. 3 hours after the start), early sign-out and absence
  marking all follow the Saturday hours. The sign-in button opens the same number of minutes before the Saturday
  start as on other days (08:50 for 09:00 → 09:50 for 10:00).
* "Leave early" and "I'll be late" requests for a Saturday use the Saturday hours. Biometric days need
  proportionally fewer minutes for a full day.
* The employee guide shows the Saturday hours.

### Notifications and new employees
* **Settings → Employee portal → Employees must turn on phone notifications**: untick to switch the notifications
  screen off for everyone.
* New option (on by default): **Ask for notifications only after the profile is complete**. New employees can
  finish their photo, selfie, CNIC and documents first; the notifications screen appears once HR has approved the
  profile and set the joining date.

Upgrade: upload `crew-hr-1.8.1.zip` to `public_html`, extract and overwrite. No database change.

## 1.8.2 — Leaving without signing out

* **15 minutes after the office closes** (e.g. 05:15 PM when it closes at 05:00 PM), employees who signed in but not
  out get a **"Please sign out"** notification on the phone.
* **Still not signed out 60 minutes after closing** (06:00 PM):
  * an on-time (**Present**) day becomes **Half Day Absent**;
  * a **late** day (Half Day Absent, or a paid half day from a late notice) becomes **Absent** (full day).
  The employee gets a notification and email; HR gets a notification (and an email when the day becomes Absent).
* If the employee was really still in the office (overtime) and signs out from the office later that day, the day
  goes back to what it was. HR can always correct a day under Attendance.
* Settings → **Attendance sign-in**: *Remind employees to sign out this many minutes after office end* (15) and
  *No sign-out this many minutes after office end counts against the day* (60). 0 switches either off.
* The employee guide explains the rule.

Upgrade: upload `crew-hr-1.8.2.zip` to `public_html`, extract and overwrite, then open the site once (the database
update runs automatically).

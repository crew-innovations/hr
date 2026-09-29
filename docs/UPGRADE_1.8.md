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

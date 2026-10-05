# Upgrade to 1.13.0 — Income tax on payslips (optional, editable slabs)

Upload `crew-hr-1.13.0.zip`, extract and overwrite, open the site once. No change to existing data;
income tax is **OFF by default** — nothing changes until you turn it on.

## Turn it on
**Settings → Payroll:**
* **Deduct income tax on payslips** — tick to switch on.
* **Calculate tax on** — Gross earnings (basic + allowances + bonus), or Basic + fixed allowances.
* **Income tax slabs** — one band per line: `yearly-limit rate%`. Pre-filled with the Pakistan salaried
  slabs for tax year 2026:
  ```
  600000 0
  1200000 1
  2200000 11
  3200000 23
  4100000 30
  max 35
  ```
  `max` (or 0) is the top, open-ended band. Tax is worked out on the **yearly** salary and split across
  12 months, then shown as an **"Income Tax"** deduction on each payslip.

## Good to know
* Tax starts above the first 0% band — with the default slabs that's **Rs. 600,000/year = Rs. 50,000/month**.
  Anyone at or below Rs. 50,000/month pays nothing.
* Rates change every July in the budget — just edit the slab lines when they do; no update needed.
* If HR enters a manual "Income Tax" line for someone that month, the automatic one is skipped (manual wins).
* Please have your accountant confirm the first payroll after turning it on.

## 1.13.1 — Permanently delete an employee
* An employee's page now has **Delete permanently** (only for roles with the new
  "Permanently delete employees" permission — Super Admin by default).
* It removes the employee and **all** their records (attendance, payroll & payslips, salary history,
  advances, leave, documents, photos, sign-in & tracker data, and their app login), and the files on disk.
  Affected payroll run totals are refreshed automatically.
* **It cannot be undone.** To confirm, HR must type the employee's exact full name. For most cases prefer
  **Change status → Resigned/Terminated**, which keeps the records and just stops access. Take a backup first.

## 1.13.2 — Medical allowance tax exemption
* A medical allowance is tax-free up to a % of basic salary (Pakistan rule, default 10%); only the excess is taxed.
* Mark which allowance is medical: **Allowances → types → Edit → "Medical allowance — tax-exempt up to 10% of basic"**.
* Set the % in **Settings → Payroll → Medical allowance tax-exempt up to (% of basic)**.
* Only employees who actually get that allowance are affected. Example: Basic 45,000 + Medical 5,000 →
  exempt 4,500 (10% of 45,000) → taxable medical 500 → taxable income 45,500.

## 1.13.3 — "Mark absentees now" button
* Attendance page has a **Mark absentees now** button (HR). It immediately marks everyone who had not
  signed in (after the sign-in close time) as Absent, instead of waiting for the background job.
* Reminder: automatic absent-marking needs the **cron job running** (every minute is best) and only runs
  **after the sign-in close time** (Settings → Attendance sign-in → "Sign-in closes after"; 0 means it
  waits until after work ends). It applies to app/remote employees with no record and no pending leave.

## 1.13.4 — "Mark absentees now" explains itself
* The button now runs even if the automatic toggle is off, and when nobody is marked it tells you **why**
  for each person (still before the sign-in close time, pending leave request, attendance source is not app
  sign-in, day off, or profile not approved) — so you can see exactly what is blocking it.

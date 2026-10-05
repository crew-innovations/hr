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

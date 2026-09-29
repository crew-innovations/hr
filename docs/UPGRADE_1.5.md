# Version 1.5 — allowances inside the salary, promotions, receipts from the 28th

## Allowances are part of the salary (no more double payment)
Before, a salary had its own lump **Allowances** amount *and* allowances could be added separately under the
employee's Allowances tab, so the same health or travel money could be paid twice.
Now there is only one place: the **salary**.

* When you add or change a salary, tick each allowance the employee gets and enter the amount:
  * **Fixed every month:** added to every salary automatically.
  * **With receipts:** the employee uploads receipts in the app and is paid up to that amount each month
    (0 = no limit).
* The separate "Add allowance" button is gone. The employee's Allowances tab now only shows what they get and their
  receipts.
* **Upgrade:** an old lump *Allowances* amount becomes a **General Allowance** line with the same amount (paid the same
  way). Allowances you had added separately are moved into the salary automatically. Open each employee's **Salary**
  tab once to check, and replace *General Allowance* with the real allowances (Health, Travel…) if you like.
* Allowance types (Health, Travel, Fuel, Mobile…) are managed under **Allowances → Allowance types**. There's also a
  shortcut from the salary form.
* If *Settings → Payroll → Deduction base* is "Basic salary + fixed allowances", fixed allowances count in the
  deduction for absent days.

## Receipts are paid automatically, from the 28th
* Employees can upload receipts from the **28th** until the last day of the month. On the 28th they get a reminder in
  the app. Before that, the app shows when uploads open.
* A receipt within the monthly amount is **added to that month's salary straight away**, with no approval needed.
  Anything above the amount is refused with how much is left.
* HR can see every receipt under **Allowances → Paid** and **Reverse** a claim (for example, an unreadable receipt)
  until that month's payroll is finalized.
* Both settings are under **Settings → Employee portal**: *Receipt uploads open on day of month* (0 = any day) and
  *Pay allowance receipts automatically* (untick to approve each claim by hand).

## Promotions and salary revisions
Employee → **Salary** → **Promote or revise salary**:
* Choose **Increment**, **Promotion**, **Salary revision** or **Correction**, then set the new basic salary,
  allowances and the effective date.
* A **promotion** also sets the new designation (and optionally a new department). It is applied on the effective
  date, so a promotion from next month shows as *Upcoming* until then.
* The employee is notified in the app (e.g. "Congratulations on your promotion!").
* **Promotions & salary history** lists every change with the old → new designation, monthly total and % change.
  Earlier payrolls and payslips keep the salary that applied at the time. A change cannot start inside a finalized
  payroll month.

Upgrade as usual: upload `crew-hr-1.5.1.zip` to `public_html`, extract and overwrite, then open the site. A backup is
taken and the database is updated automatically. With automatic deployment from GitHub, nothing needs to be uploaded.

## 1.5.1 — office internet address changes after a router restart
Most office connections get a new public IP address when the router restarts, and sign-in then stops working.
* **Automatic (recommended):** turn on *Dynamic DNS* in the office router (free names from No-IP / DynDNS, e.g.
  `crewoffice.ddns.net`) and enter that name in **Settings → Attendance sign-in → Office network IP addresses**. The
  system looks it up every 5 minutes, so a new address works on its own. If the lookup ever fails, the last known
  address keeps working. A static IP from your internet provider also solves it.
* **Alert + one click:** when an employee can't sign in *only* because of the network (right time, working day, not
  signed in yet), HR gets a notification with the new address. **Settings → Attendance sign-in** lists these networks
  and who tried; press **Use as office network** to switch. An HR user on that same network sees a banner at the top
  of every admin page: **Make this the office network**.
* The employee's message says HR has been told.

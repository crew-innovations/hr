# Monthly workflow — HR / Payroll team

## Adding a new employee (1.3)

1. **Employees → Add employee**: enter name and email, keep or change the temporary password, choose the role
   (normally *Employee*), and click **Create & email login details**.
2. The employee signs in, chooses their own password and completes the profile in order: picture → live selfie →
   documents → details → submit. You get a notification, and a red count appears on **Employees**.
3. Open the employee → **Profile & documents**. Check that the selfie matches the picture and that the documents are
   correct, then click **Approve** (or **Request changes** with a note).
4. You are taken to **Employment details**. Fill in the joining date, department, designation and salary, then save.
   The employee's app unlocks and they are notified.

```
1. Attendance → 2. Review leave → 3. Calculate payroll → 4. Review salary
→ 5. Review deductions → 6. Advances → 7. Approve → 8. Finalize
→ 9. Generate payslips → 10. Email payslips → 11. Payroll history
```

## 1. Attendance (daily or at month end)

* **Attendance → Daily sheet** marks everyone for one day. *Set unmarked to Present*
  fills the blanks, then you adjust the exceptions.
* **Attendance** (monthly sheet): click any day to set its status. Leave statuses
  also ask for a leave type.
* **Bulk update**: set a status for a date range and for all staff, a department,
  or selected employees. Weekends and holidays are skipped automatically.
* **Import**: upload a CSV/Excel file (download the template first).
* Public holidays: **Leaves → Holidays**.

Choosing the right half-day status:

* **Half Day Absent (HDA)**: the employee worked only half the day. **0.5 day is
  always deducted.** The leave balance is not touched.
* **Half Day Leave (HDL)**: approved half-day leave. **0.5 is taken from the paid
  balance.** It is only unpaid if the balance has run out.

### When an employee cannot sign in from the app

Phone, camera or Wi-Fi problem, or they forgot to sign out? Use **Add attendance manually**, found on
Attendance → **Daily sheet** (or the **Times** button on the employee's row), the **Sign-in log** and the employee's **Attendance** tab.
Enter the sign-in and/or sign-out time and a **reason**. With **Automatic**, the same rules as the app apply
(on time = Present, late = Half Day Absent, or paid half day if they sent a late notice). Pick a status yourself to override,
e.g. **Present** if they were on time but the app failed. The entry appears in the Sign-in log as **Manual (HR)**, is saved in
the audit log, and the employee gets a notification.

## 2. Review leave

**Leaves** shows each person's allocation, used, remaining and unpaid days for the
month. A `*` on a leave badge in the attendance sheet means part of that leave was
unpaid because the balance ran out. Use **Adjust** for compensatory leave
(always with a reason).

### Exception leave (bad weather, personal matters, more than 2 leaves)

* **One person:** Attendance → click the day → **L** (or **HDL** for a half day) → leave type **Exception Leave** →
  write the reason (e.g. *Bad weather*) → Save.
* **Everyone, e.g. a bad-weather day:** Attendance → **Bulk update** → Leave → Exception Leave → reason → apply.
* **Leave request:** Leave Requests → **Approve as exception** → reason.

It is paid and does not reduce the employee's 2-day monthly balance.

### Clearing test data

Settings → **Clear data** (Super Admin): choose *Activity only* (keeps employees) or *Everything* (fresh start),
type CLEAR and your password. A full backup is saved first (Settings → Backups).

### Allowance claims (before payroll)

Open **Allowances** (the red number shows pending claims). For each claim open the receipts, then **Approve**
(amount and salary month) or **Reject** with a reason. Approve everything for the month **before** calculating payroll.
Claims still pending show up as a payroll warning. Fixed monthly allowances (no receipts) need no action.
To give someone an allowance: Employees → employee → **Allowances** tab.

## 3–5. Calculate and review payroll

**Payroll** → pick the month → **Calculate Payroll**. For each employee check:

* paid leave, unpaid days, deductions, advance and net pay,
* warnings (for example unmarked days or an advance only partly deducted),
* **View** for the full breakdown and the snapshot of how it was calculated.

One-off **bonus, overtime, commission, income tax, loan or penalty** entries go
under **Earnings & deductions**. Recalculate afterwards. If anything changes after
calculating, the page shows *Recalculation needed*.

## 6. Salary advances

**Salary Advances → New advance**: choose the amount, the first payroll month,
and either full settlement or a monthly installment. It is deducted automatically
and recorded as settled when the payroll is finalized.

## 7–8. Approve and finalize

**Mark Reviewed → Approve → Finalize Payroll.** Finalizing:

* records advance settlements,
* **locks the month**, so attendance, leave and deductions can no longer change.

If a correction is really needed, a Super Admin can **Reopen** the payroll with a reason. The reopen is audited.

## 9–10. Payslips

* **Generate Payslips** creates PDFs for everyone.
* **Send Payslips** sends to a specific employee, selected employees, a department,
  or the entire company. You can edit the subject and body; the variables are
  `{{employee_name}}`, `{{employee_id}}`, `{{payroll_month}}`, `{{net_salary}}` and `{{company_name}}`.
* Keep the progress page open ("Sending 23 / 50"). Cron finishes the rest if you close it.
* **Email Logs** shows sent and failed messages, with **Retry**.
* **Mark as Paid** once salaries have been transferred.

## 11. History and reports

* **Payroll → History** lists every month.
* **Reports** covers attendance, payroll, leave and advances, as PDF, Excel or CSV.
* **Audit Logs** shows who changed what, with before and after values.

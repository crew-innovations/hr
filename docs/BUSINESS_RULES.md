# Business rules — payroll, leave and advances

All defaults below are **settings** (Settings → Payroll / Leave / Attendance),
not constants in code.

## Units and precision

* Money is stored as `DECIMAL(12,2)`. In PHP it is handled as **integer paisa**
  (`App\Support\Money`). Floats are never used.
* Day quantities are `DECIMAL(5,1)` in 0.5 steps. In PHP they are handled as **integer
  half-days** (`App\Support\Days`, where 1.5 days = 3).
* Deductions are computed as **one exact fraction** and rounded **once**, half
  away from zero, to the paisa. They are then split across categories with the
  largest-remainder method, so the parts always add up to the total.

## Attendance statuses

| Code | Status | Salary effect | Leave balance |
|------|--------|---------------|---------------|
| P | Present | none | — |
| A | Absent | 1 day deducted | not used |
| L | Leave (full day) | none while balance lasts | uses 1.0 |
| UL | Unpaid Leave | 1 day deducted | not used |
| **HDA** | **Half Day Absent** | **0.5 day deducted, always** | **not used** |
| **HDL** | **Half Day Leave** | none while balance lasts | **uses 0.5** |
| H | Public Holiday | none (paid) | — |
| WO | Weekly Off | none (paid) | — |

Half Day Absent and Half Day Leave are separate statuses with separate columns
on the payslip and in reports, and separate tests.

## Paid leave

* Monthly allocation: **Default Monthly Paid Leave = 2** (setting).
* Leave in a month is consumed in **date order**. Each leave request takes what
  it can from the remaining balance, and any shortfall becomes unpaid.
  * Balance 2.0 and a half-day leave → 1.5 left.
  * Balance 0.5 and a full-day leave → **0.5 paid + 0.5 unpaid**.
  * Balance 0 and a full-day leave → 1 unpaid day.
* The paid/unpaid split of every record in the month is **recomputed** whenever
  attendance in that month changes (`LeaveService::rebalanceMonth`). Deleting an
  earlier leave therefore frees balance for later ones.
* Leave types have a *uses balance* flag. "Unpaid Leave" never uses the balance.
* **Carry forward** (setting, default off): unused balance is added to next month,
  optionally capped. When it is disabled, each month gets exactly the allocation.
* HR can make a ±0.5-step **adjustment** for a month, with a reason. It is audited.
* **Exception leave (1.4):** the leave type *Exception Leave (EX)* is **paid** and does **not** use the monthly
  balance. It is for bad weather, personal matters, or extra leave approved beyond the 2 days. It works for full and half
  days, from the attendance sheets (also in bulk, e.g. a bad-weather day for everyone) or with *Approve as exception* on a
  leave request. A reason is always required and is stored in the remarks. HR only; employees cannot request it directly.
  Example: balance 2.0, two casual leaves plus one exception day → used 2.0, remaining 0, unpaid 0.
* History is never deleted. The used balance is always derived from attendance records.

## Salary calculation

```
Deduction base   = Basic salary            (setting: or Basic + Allowances)
Working days     = 26                      (setting; or actual working days; or calendar days)
Daily salary     = Deduction base / Working days
Unpaid days      = unpaid leave + absences + half-day absences
                   + late-arrival half days (if enabled)
                   + working days before joining / after exit (if enabled)
Attendance deduction = Deduction base × Unpaid days / Working days   (rounded once)
Gross earnings   = Basic + Allowances + Bonus + Commission + Other + one-off earnings (overtime, …)
Total deductions = Attendance deduction + Income tax + Other deductions + Advance settlement
Net salary       = Gross earnings − Total deductions      (optional rounding setting)
Days paid        = Working days − Unpaid days
```

* Unpaid days are capped at the working days, so the attendance deduction never exceeds the base.
* **Unmarked working days** are treated as present by default and flagged as a
  warning in review. The setting can deduct them as absent instead.
* **Reference case** (the provided payslip): Rs. 40,000, 26 days, 2 paid + 2
  unpaid leave → daily Rs. 1,538.4615, deduction **Rs. 3,076.92**, net **Rs. 36,923.08**, days paid 24.

## Salary advances

* An advance has an amount, a **first settlement month**, and either *full*
  settlement or a **monthly installment**.
* During calculation, advances due that month are deducted after all other
  deductions, oldest first. The deduction is limited by the installment, the
  remaining balance **and the net pay left**, so net pay never goes negative.
  Anything not deducted stays outstanding.
* A calculation only *plans* the settlement. The settlement is **recorded when the
  payroll is finalized**. Reopening a payroll reverses its settlements.
* Remaining = amount − sum of settlements. Manual cash repayments can also be recorded.

## Payroll workflow and locking

```
Calculate → Review → Approve → Finalize → (Generate payslips) → Email → Paid
```

* Calculation runs inside **one database transaction**. Either the whole month
  is written, or nothing is.
* If inputs change after calculation (attendance, leave, salary, advances,
  adjustments, holidays or payroll settings), the run is flagged
  **needs recalculation**. Review, approval and finalization are blocked until
  it is recalculated.
* **Finalized, Paid and Emailed** months are **locked**. Attendance, leave
  adjustments, earnings/deductions, advances starting in that month and holidays
  are refused with *"This payroll has already been finalized. Changing
  attendance may affect the finalized payroll."*
* Only users with **payroll.reopen** (Super Admin by default) can reopen a locked
  month. A reason is required and the action is audited.

## Historical snapshots

Each `payroll_items` row stores everything the payslip needs:

* name, code, department, designation and bank details **as they were**,
* salary components, working days, leave, unpaid days, the daily rate and every deduction,
* a JSON `calculation_snapshot` with the settings, attendance counts and salary structure that were used.

Payslips are rendered **only** from this snapshot. Salary changes create new
`salary_structures` rows with an effective date, so a raise from Rs. 40,000 to
Rs. 50,000 never changes an earlier payslip.

## Portal sign-in (attendance) — version 1.1

Applies to employees whose attendance source is **Portal sign-in**, after HR has approved their profile.

**Sign-in is accepted only when all of these hold:**
0. It is **08:50 or later** (Settings → *Sign-in button opens at*). Before that, the app shows a countdown. *(1.2)*
1. The request comes from an **office network IP** (Settings → Attendance sign-in). The server checks the address the request actually came from, so the employee cannot choose it.
2. A **live selfie** is taken with the camera; uploading a photo from the gallery is not possible. The browser computes a face signature, and the **server** compares it with the face enrolled at onboarding (distance ≤ 0.50 by default). Every attempt is logged with its selfie, IP and score in **Attendance → Sign-in log**. After 3 failed face matches in one day, HR is notified.
3. It is a working day within office hours, and the employee has not already signed in.

**Automatic status:**

| Sign-in time | Late notice sent before office start? | Attendance |
|---|---|---|
| ≤ start + grace (09:15) | — | **Present** |
| after 09:15 | no | **Half Day Absent**: 0.5 day deducted |
| after 09:15 | yes (pending or approved) | **Half Day Leave**: paid from the balance (leave type set in Settings, default Casual) |

* If HR **rejects** the late notice, that day changes to Half Day Absent.
* An approved half-day leave for the same day stays as it is; the sign-in only records the arrival time.
* **Sign-out** records the leaving time and worked minutes. It also needs the office Wi-Fi and a live selfie. The app shows **Sign in** and **Sign out** side by side; Sign out is enabled after signing in.
* **Liveness (1.2):** before the photo, the employee turns their head to a random side and looks back. A flat photo cannot change its nose-to-eye geometry, so it fails. The photo is then taken automatically and the face signature is the average of 3 consistent frames. With *Block sign-in when the head-turn liveness check is not completed* off, a sign-in without the head turn is still accepted and marked "Not done" in the Sign-in log. With it on, such a sign-in is refused.
* **Manual entry by HR:** when the app cannot be used, HR enters the sign-in/sign-out times with a required reason. *Automatic* applies exactly the rules above; HR may instead choose the status. Future dates and finalized months are refused, and the sign-out must be after the sign-in. Entries are shown as *Manual (HR)* in the Sign-in log and audited, and the employee is notified.
* **Records:** attendance records are never deleted. Sign-in selfies are kept for at least 180 days, then removed by the daily clean-up (the sign-in record stays).
* **No sign-in** means the day is marked **Absent** automatically 30 minutes after office end, unless a leave request for that day is still pending (HR decides first).

## Leave requests

| Leave type | When it can be requested |
|---|---|
| Casual, Other paid, Unpaid | at least **12 hours before the working day starts**, e.g. by 9:00 PM the evening before |
| Sick | **any time**, including the same day and up to 7 days back |

(Editable per type under Leaves → Leave types.)

* **Approve** writes Leave or Half Day Leave for each working day in the range. It is paid while the balance lasts, and the rest is unpaid.
* **Reject** marks past days without a sign-in as **Absent**. Future days become Absent automatically if the employee doesn't sign in.
* Requests for months whose payroll is finalized are refused.

## Allowances (health, travel, …) — version 1.2

Allowances are **given per employee**. An employee without an assigned allowance never sees it and cannot claim it.

| Receipts required? | What is paid | When |
|---|---|---|
| **No** | the fixed **monthly amount** | automatically with every salary from *Starts from*, while active |
| **Yes** | the sum of **approved claims** for that month, capped at the **monthly limit** (0 = no limit) | in the payroll month chosen when approving |

* A claim needs a date (up to 90 days back, not in the future), an amount (not above the monthly limit), a description and
  **1–5 receipts** (JPG, PNG, WEBP or PDF, max 5 MB each; the real file type is checked). Receipts are stored privately and
  can only be opened by HR and by the employee who uploaded them.
* **Approve:** HR may approve less than claimed. The amount can never exceed what is left of the monthly limit for the chosen month.
  The pay month defaults to the expense month, or the next month whose payroll is not finalized. Approving flags that month's
  payroll for **recalculation**.
* **Reject** requires a reason, which is shown to the employee. Employees can cancel a claim while it is pending.
* **Payroll:** allowances appear as separate earning lines on the payslip (e.g. *Health Allowance (receipts)*). They are **not**
  part of the attendance-deduction base, so absences never reduce a reimbursement. Claims still pending for the month are
  listed as a warning in payroll review.

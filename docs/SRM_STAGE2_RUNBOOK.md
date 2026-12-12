# SRM integration — Stage 2 runbook (staging + real SRM, one test employee)

Goal: prove the HR ↔ SRM link works against the **real** SRM, touching **only one
test employee**. The module is OFF for everyone else, and no real employee is
affected. Do this on a **staging** copy if you have one; if not, it is still safe
on live because only the one test employee is in scope.

## 0. Prepare (once)
1. Deploy this build (v1.56.1) and run the update (migrations 0057/0058).
2. In the SRM (as Super Admin) → **Settings → System → Attendance and HR portal**:
   - Press **Create API key**, copy the `srmhr_…` key (shown once).
3. In HR → **Settings → SRM integration**:
   - Paste the API key, press **Save settings**, then **Test connection**
     → should say "Connected to the SRM — N account(s) found."
   - Copy the **Webhook URL** shown and paste it into the SRM's HR-portal settings.
   - Turn the module **ON** and leave the **SRM employees** list empty for now.

## 1. Automated API check (no clicking)
On the server, run:

```
php bin/console srm:selftest --email=srmtest@crewinnovations.tech
```

Expected output — four steps, all OK:
```
[ 1 GET /employees ] ... OK (N SRM account(s))
[ 2 PUT /employees  set name + password ] ... created/updated, changed=[password]
[ 3 PUT /employees  change password ] ... changed=[password]
[ 4 GET /sign-out-check ] ... reason=NO_TARGET, allowed=true
Final test password for srmtest@…: Crew-Test-xxxxxx-X2
```
Then sign in to the **SRM** with that email + the printed password → it should work.
(Paste the output to Claude to confirm.) This proves the one-login API path end to end.

## 2. One-login through the HR flow
1. Create an HR employee **"SRM Test"** with email `srmtest@crewinnovations.tech`
   and a login. Tick **SRM Test** in the SRM employees list, Save.
2. `GET /employees` (Test connection, or selftest step 1) should list them.
3. Sign in to the SRM with the same email + password → works.
4. Change the password in HR → the **old** password fails in the SRM, the **new**
   one works. (HR sends it automatically on change.)

## 3. Sign-out gate (needs the SRM admin)
1. SRM owner gives "SRM Test" a task with **target 2**, end time 1–2 hours ahead.
2. In HR, as SRM Test, press **Sign out** → refused: "Send 2 more rows… (0/2)".
3. Send 2 rows for approval in the SRM → press Sign out again → now allowed
   (continues to the normal selfie/place check).

## 4. Warnings → half day (needs the SRM admin)
1. Next day: target 2, end time ~20 min ahead, send nothing.
2. After the deadline: SRM day **MISSED**, **warning 1** → HR shows a warning,
   employee gets push + email, HR status stays **Present**.
3. Repeat for **warning 2**, then a **3rd miss** → HR status becomes **Half Day
   Absent** automatically.
4. SRM admin **excuses** that day → HR restores **Present** and withdraws the notice.

## 5. Extra time after office end (needs the SRM admin)
Give "SRM Test" extra time until after office end and stay signed in past office
end. Expected:
- the **no-sign-out penalty is skipped** while the SRM day is OPEN (they're not
  allowed to sign out yet);
- when the target is reached (or the day closes), HR **auto signs them out** at
  that time — no penalty, no selfie, source "SRM auto".

## 6. Nightly checks
Run `php bin/console schedule:run --force` (or wait for cron). The SRM settings
page should show the **login readiness** box filling up and no errors.

---

### Safety during Stage 2
- Only **SRM Test** is in scope; every other employee is untouched (module logic
  only runs for listed employees).
- If the SRM is ever unreachable, sign-out is **allowed** (no one is locked in)
  and HR is notified.
- A locked payroll month is never changed.

When Stages 2 is clean, Stage 3 is the real 1–2 person pilot for 3 days, then
Stage 4 (everyone) only on your approval.

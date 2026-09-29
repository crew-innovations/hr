# Version 1.6 — sign in by office location (GPS)

Sign-in no longer has to depend on the office internet address, which changes whenever the router restarts. The
app can check that the phone is **at the office** using its location.

## Set it up (2 minutes, once)
1. Stand **inside the office** with a phone or laptop, sign in to the HR system and open
   **Settings → Attendance sign-in**.
2. Press **Use my current location** next to *Office location*. Allow location when the browser asks, and wait
   about 10 seconds. The latitude and longitude are filled in. Use **Check on map** to confirm the pin is on the
   office. You can also copy the numbers from Google Maps: long-press the office and they appear at the top.
3. **Allowed distance:** e.g. **20 m** for "only inside our office" (the minimum is 10 m). Save the office location
   from the **middle** of the office, so the whole office is within the distance.
4. **How the app checks the employee is in the office:**
   * **Office location OR office Wi-Fi (recommended):** on the office Wi-Fi nothing extra happens. On any other
     connection (new office IP, mobile data) the phone's location is checked instead. A changed IP no longer
     blocks anyone.
   * **Office location only:** always checks the location and ignores the Wi-Fi.
   * **Office location AND office Wi-Fi:** the strictest; both must match.
   * **Office Wi-Fi only:** as before.
5. Press **Save settings**.

## What employees see
* When they press **Sign in** or **Sign out**, the app shows "Checking you are at the office…" for a few seconds,
  then opens the camera as usual.
* The first time, the phone asks to allow location for the Crew app. They must choose **Allow**. If they block it,
  the app explains how to turn it back on.
* Away from the office they see, for example, "You are about 2.3 km from the office. Sign-in is only possible at the
  office."

## What HR sees
**Attendance → Sign-in log** shows, for every sign-in and sign-out (accepted or refused), how far the phone was from
the office and how precise the location was, with a map link.

## Good to know
* Location works without the office Wi-Fi, so employees on mobile data in the office can sign in too.
* Phones are usually accurate to 5–30 m, but less inside some buildings. A reading is accepted when it lies within
  the allowed distance, allowing for how precise the phone says it is (never more than the distance itself). For a
  20 m office:
  * a reading 12 m away is accepted;
  * a reading 30 m away but only precise to ±15 m is also accepted, because the person may well be inside;
  * a reading 45 m away (across the street) is refused;
  * a reading less precise than ±60 m is refused with "stand near a window and try again".
  The app waits up to 10 seconds for a precise reading before sending it.
* Like any app, a determined person could fake their phone's location with special apps. The live selfie with face
  match and head turn, plus the location recorded in the log, make that hard to get away with. For the strictest
  setup, use **Office location AND office Wi-Fi**.
* Location is only read when Sign in / Sign out is pressed. The app does not track employees at any other time.

Upgrade as usual: upload `crew-hr-1.6.1.zip` to `public_html`, extract and overwrite, then open the site. The
database update runs automatically. Nothing changes until an office location is saved.

## 1.6.1 — clearer salary changes
* The Salary tab shows the salary that applies **now** and, underneath, any change saved for a later date
  (**From 01 Oct 2026**) with its own allowances. Before, only a small "Upcoming" line was shown, so a change saved
  for next month looked as if it had not been saved.
* **Cancel this change** removes an upcoming change saved by mistake. It's also in the history table, next to every
  upcoming row. Salaries that already apply stay in history; fix them with a Correction.
* Choosing **Correction** sets the date to when the current salary started, so it fixes the current salary instead of
  starting next month.
* A note explains **General Allowance**: it is the old single "Allowances" amount. If it is really a health or travel
  allowance, untick it, tick the right one and save as a Correction.

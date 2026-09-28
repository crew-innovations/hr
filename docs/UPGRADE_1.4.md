# Version 1.4

* **Exception leave:** paid leave or half day that does **not** use the 2-day monthly balance (bad weather, personal
  matters, extra leave). Mark it on the attendance sheet (per person or in bulk), or approve a leave request
  **as exception**. A reason is required. See the User guide.
* **Payslip:** exception leave has its own figure and a line listing the dates and reasons
  (e.g. "25 Sep — Personal matter · 26 Sep — Bad weather"). *Paid Leaves* counts only leave taken from the monthly
  balance. The payroll screen and the attendance/payroll reports show exception leave in their own column.
* **Clear data** (Settings → Clear data, Super Admin): removes test data at the end of testing, either activity only
  (keeps employees) or everything (fresh start). Settings, admin logins, departments, leave types and holidays are kept.
  A full backup is taken first.

Upgrade the same way as before: upload `crew-hr-1.4.4.zip` to `public_html`, extract and overwrite, then open the site.
The database update runs automatically. If automatic deployment from GitHub is set up, nothing needs to be uploaded.

## Fixed in 1.4.1
* In **Attendance → Bulk update**, the *Leave type* box now appears when *Leave* or *Half Day Leave* is chosen. Before,
  bulk leave always used the first leave type. The same fix applies to the *Change status* dialog on an employee's page.
* Employees still onboarding (no joining date yet) are no longer offered for salary advances, payroll adjustments or
  attendance entry.
* The live selfie capture skips a blurred or turned frame instead of starting over, and builds the face reference only
  from straight, consistent frames.

## 1.4.2 — company logo everywhere
The official CREW INNOVATIONS logo replaces the placeholder "C" mark everywhere: browser tab icon, sidebar, employee
app header, home-screen app icon, sign-in page, installer and payslips.
If an older logo was uploaded under **Settings → Company**, remove it there (or upload the new one), because an
uploaded logo takes priority on the sign-in page and payslips.

## 1.4.3 — office Wi-Fi IP detection
* The *"This site is behind a CDN / proxy"* warning on Settings → Attendance sign-in no longer appears just because
  Hostinger adds forwarding headers. It only appears when a proxy really reports a different visitor address.
* When the host's own internal front server relays requests, the employee's real address is taken from the address
  that server adds (which a phone cannot fake). Forged headers from a phone are ignored.
* A **Connection details** section on that page shows what the server sees, for troubleshooting.

## 1.4.4 — storage clean-up, employee app, new sign-in page
* **Sign-in photos are deleted automatically.** The live selfie photos taken at sign-in and sign-out are deleted
  permanently (not moved to a trash) once everyone has signed out for the day, or 3 hours after office end if someone
  forgot. Earlier days' photos are removed too. The sign-in log (who, time, IP address, face match) and attendance are
  always kept; the log shows *Photo deleted* instead of the picture. Each employee's enrolled profile face photo is kept.
  To keep photos for a while instead, set **Settings → Attendance sign-in → Delete sign-in photos after (days)**.
* **Employees must use the installed app.** An employee who opens the portal in a normal browser tab sees an
  *Install the Crew app* screen with steps for their phone (Android, iPhone, or a link opened inside WhatsApp and
  similar apps) and cannot continue there. Sign-in for attendance is only accepted from the installed app. HR and admin
  accounts are not affected. Turn it off under **Settings → Employee portal** if ever needed.
* **New sign-in page.** A neutral team-workspace page that no longer describes the system (no mention of HR,
  attendance or payroll), with a hidden trap that blocks automated sign-in bots. The app is now named **Crew**.

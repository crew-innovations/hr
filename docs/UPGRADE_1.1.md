# Upgrading the live site to version 1.1 (Hostinger, File Manager only)

Version 1.1 adds:
* employee onboarding (invitation, complete-profile flow, documents, photo, live selfie),
* leave requests with HR approval,
* late-arrival notices,
* **attendance sign-in** from the office Wi-Fi with a live selfie face check,
* the employee app (installable on phones).

Your data stays as it is. The update takes a database backup automatically before it changes anything.

## 1. Upload the new version
1. Download **`crew-hr-1.1.0.zip`**.
2. hPanel → **File Manager** → open **`public_html`** (the folder that contains `app`, `public`, `vendor`…).
3. **Upload** the zip. Right-click → **Extract** into the same folder. If asked, choose **overwrite / replace existing files**.
   The zip contains no `.env` and no stored files, so your settings, payslips, uploads and backups are kept.
4. Delete the zip.

## 2. Open the site
Open **https://hr.crewinnovations.tech** and sign in as admin. On this first page load the app:
* backs up the database (Settings → Backups),
* applies the update (Settings → **System update** should say *up to date*).

If System update still lists a pending update, click **Back up & update database**.

## 3. Turn off the CDN for this site (important)
The office Wi-Fi check needs to see each employee's real internet address, and a CDN hides it.
hPanel → select **hr.crewinnovations.tech** → **Performance → CDN** → switch it **off**.

## 4. Settings → Attendance sign-in
1. Connect a laptop or phone to the **office Wi-Fi**, then open Settings → **Attendance sign-in**.
2. The page shows **"Your current IP address is …"**. Click **Add … to the list**, then **Save settings**.
   * If the office has two internet connections, add the IP of each (open the page on each Wi-Fi).
   * If your office IP changes from time to time (a dynamic IP), ask your internet provider for a static IP,
     or update the list whenever it changes. Employees see "Not on office Wi-Fi" if it has changed.
3. Keep **live selfie face match** switched on, with strictness **Balanced (0.50)**.
4. Check **work start time** and **grace period** under Settings → **Attendance**. For example, 09:00 with 15 minutes
   means "late" starts at 09:16.

## 5. Settings → Employee portal
Tick **Enable employee self-service portal** and **Employees can request leave**, then click **Save**.

## 6. Invite employees
* **New employees**: Employees → Add employee. Enter name, email, joining date, department, designation and salary, keep
  **"Create a portal login and email an invitation"** ticked, and click **Create**.
* **Existing employees**: open the employee → **Profile & documents** tab → **Create login & send invitation**.

Emails go out through the SMTP settings (Settings → Email). If an invitation email does not arrive, the page also
shows the invitation link, which you can send on WhatsApp. It is valid for 72 hours.

## 7. Approve profiles
When an employee submits their profile, you get a notification (bell icon) and a red badge on **Employees**.
Open the **Profile & documents** tab and:
* check the documents (CNIC, transcripts),
* check that the **live selfie is the same person** as the profile picture. The selfie becomes the face used for every sign-in.
* click **Approve profile**, or **Request changes** with a note.

After approval the employee can sign in for attendance from the office Wi-Fi.

## 8. Tell employees
> Open **hr.crewinnovations.tech** on your phone, sign in, and tap **Install the app** (Android/Chrome), or on
> iPhone tap **Share → Add to Home Screen**. Every morning, on the office Wi-Fi, open the app and tap
> **Sign in**, then take the selfie. Running late? Use **I'll be late** before 9:00 AM.
> Need leave? Use **Leave → Request leave**: casual leave at least 12 hours before the day starts; sick leave any time.

## 9. Cron job
If you added the cron job from the deployment guide, nothing changes. It now also marks **Absent** for employees
who didn't sign in, 30 minutes after office hours. Without cron, this runs when anyone opens the site.

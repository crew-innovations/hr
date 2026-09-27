# Upgrading the live site to version 1.2 (Hostinger, File Manager only)

Version 1.2 adds:
* **Sign in *and* Sign out** buttons side by side in the app. The Sign in button opens at **08:50**, with a countdown before then.
* **Live-face check with a head turn** (liveness). A printed photo or a photo on another phone cannot pass. The photo is taken automatically when the face is centred and well lit, and the face signature is averaged over 3 frames for more reliable matching.
* **Health and travel allowances** for **selected employees only**. For each employee HR chooses the amount and whether **receipts are required**. Employees upload receipts in the app, and HR checks and approves them. Approved amounts are paid with that month's salary.
* **Slack** alerts (optional): "you are late" messages to the employee, late sign-ins and leave requests to an HR channel, and system error alerts.
* **Add attendance manually**: when an employee cannot sign in or out from the app, HR enters the times with a reason
  (Attendance → Daily sheet → *Add attendance manually*, or *Times* on the employee's row).
* **Full backup** (database + all files) in one zip, and a **health check** URL for uptime monitoring.

Your data stays as it is. The update takes a database backup automatically before it changes anything.

## 1. Upload the new version
1. Download **`crew-hr-1.2.0.zip`**.
2. hPanel → **File Manager** → open **`public_html`** (the folder that contains `app`, `public`, `vendor`…).
3. **Upload** the zip. Right-click → **Extract** into the same folder. If asked, choose **overwrite / replace existing files**.
   The zip contains no `.env` and no stored files, so your settings, payslips, uploads and backups are kept.
4. Delete the zip.

## 2. Open the site
Open **https://hr.crewinnovations.tech** and sign in as admin. On this first page load the app:
* backs up the database (Settings → Backups),
* applies the update (Settings → **System update** should say *up to date* and show version **1.2.0**).

## 3. Check the sign-in settings (Settings → Attendance sign-in)
* **Sign-in button opens at**: `08:50` (change it if needed).
* Leave **Block sign-in when the head-turn liveness check is not completed** **off** for the first week.
  Employees still do the head turn. If someone's phone cannot detect it, they can take the photo anyway, and
  the Sign-in log shows **"Not done"** for that sign-in. Once everyone signs in without trouble, switch it **on**.
* **Keep sign-in selfies for**: 180 days (the minimum). Attendance records themselves are never deleted.

Remind employees that the app works **anywhere** (leave, payslips, allowances), but **Sign in / Sign out work only on
the office Wi-Fi**.

## 4. Give allowances to the right people
Allowances are **per employee**. Nobody gets one until you add it.
1. Employees → open the employee → **Allowances** tab → **Add allowance**.
2. Choose **Health Allowance** or **Travel Allowance** and fill in:
   * **Receipts required** ticked: the employee submits receipts in the app. Only **approved** claims are paid,
     up to the **monthly limit** you enter (0 = no limit).
   * **Receipts required** not ticked: the **fixed monthly amount** is added to every salary automatically.
   * **Starts from**: the first payroll month.
3. To stop an allowance, click **Edit** and untick **Active**.

Claims arrive under **Allowances** in the menu (with a red count). Open **Receipt 1, 2…** to check them, then **Approve**
(you can approve less than claimed and choose the salary month) or **Reject** with a reason. The employee is notified.
If that month's payroll is already finalized, the claim is paid the next month.

Need another kind, such as a mobile allowance? Allowances → **Allowance types** → **Add type**.

## 5. Slack (optional)
Settings → **Slack**:
1. **Channel alerts**: in Slack add the **Incoming Webhooks** app to a channel (e.g. `#attendance`), copy the webhook URL,
   paste it and click **Save settings**, then click **Send test**.
2. **"You are late" direct messages**: create a Slack app with the `chat:write` bot scope, install it to your workspace
   and paste the **bot token** (`xoxb-…`). Then enter each employee's **Slack member ID** on their profile
   (Employees → Edit → *Slack member ID*; in Slack: profile → ⋮ → *Copy member ID*).

Messages are sent in the background once a minute, so Slack never slows down sign-in.

## 6. Backups
Settings → **Backups** → **Create full backup** makes one zip with the database and every stored file (documents, photos,
receipts, payslip PDFs). Download it once a month after payroll and keep it off the server. Also keep a copy of your `.env` file.

## 7. Uptime monitoring (recommended)
Create a free monitor at **uptimerobot.com** (or a similar service):
* Type **HTTP(s) – Keyword**, URL `https://hr.crewinnovations.tech/api/health`, keyword `"ok":true`, every 5 minutes.
* Add your email or phone as the alert contact.

You get an alert whenever the site, the database or file storage has a problem. With Slack configured, system errors
are also posted to your HR channel (at most once every 10 minutes).

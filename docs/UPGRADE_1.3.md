# Upgrading to version 1.3 (Hostinger, File Manager only)

Version 1.3 changes how new employees are onboarded, and makes files smaller and the face sign-in faster.

**New onboarding workflow**
1. **HR adds the employee with only name, email, a temporary password and a role** (Employees → Add employee).
   The login details are emailed automatically, and also shown on screen once in case the email doesn't arrive.
2. **First sign-in:** the employee must choose their own password. Until onboarding is complete, **everything
   else in the app is locked** and only the profile page opens.
3. **The employee completes the profile in this order:** ① profile picture → ② live selfie → ③ documents (CNIC and
   transcript/degree) → ④ personal details → **Submit to HR**. Each step is saved as soon as it is done.
4. **HR approves** the profile (Employees → the employee → *Profile & documents* → Approve), or asks for changes.
5. HR is then taken straight to **Employment details**: joining date, department, designation, employment type
   and salary. When saved, the employee's app **unlocks fully** and they are notified.

Until the joining date is saved, the employee is not included in attendance, payroll or reports.

**Smaller files (automatic)**
* Photos of documents and receipts are resized to 1600 px and saved as compact JPEG (a 1.5 MB phone photo becomes about 160 KB).
* PDFs are stored gzip-compressed and decompressed automatically when opened or downloaded.
* Profile pictures are stored at 800 px (about 60 KB) and selfies at 480 px (about 20 KB).
* Files uploaded before 1.3 are compressed gradually in the background (about 20 per hour), with no action needed.
* Leave requests, attendance and payroll are database records of a few bytes each, so there is nothing to compress there.

**Faster, more accurate face sign-in**
* The face recognition files load while the camera starts, and the app downloads them in the background ahead of time.
* Faster live face tracking. The photos used for matching are analysed at higher precision, and the profile selfie
  averages 5 frames, which gives a better reference face.

## Upload
Same as before. Upload **`crew-hr-1.3.0.zip`** to `public_html`, **Extract** it and **overwrite** the existing files,
delete the zip, then open the site and sign in as admin. The database is backed up and updated automatically.
**Settings → System update** should show **1.3.0**.

## Existing employees
* Employees who were already set up (with a joining date and approved profile) are **not affected**.
* Employees who were invited earlier but never finished their profile now see the new step-by-step profile and
  the lock. To send them a temporary password, open the employee → **Profile & documents** → **Create login & send
  login details**. This replaces any old invitation link.

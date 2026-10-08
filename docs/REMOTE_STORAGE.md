# Keeping tracker screenshots off your server (external storage)

By default, remote-tracker screenshots are stored on your HR server and deleted
after ~48 hours. With a few remote workers that is fine. With many workers, the
uploads and files can load a small/shared host (like Hostinger).

Crew HR can instead have the **Crew Tracker desktop app upload each screenshot
straight to a storage bucket** — the pictures never pass through or sit on your
HR server. Your server only hands out a short-lived upload link and remembers
where the picture is. That removes almost all of the screenshot load.

Any **S3-compatible** storage works. We recommend **Cloudflare R2** because it is
cheap and has **no download fees**.

## Option A — Cloudflare R2 (recommended)

1. Create a free Cloudflare account and open **R2**.
2. **Create a bucket**, e.g. `crew-screenshots`. Keep it **private**.
3. R2 → **Manage R2 API Tokens** → **Create API token**:
   - Permissions: **Object Read & Write**.
   - Scope it to your bucket.
   - Create it and copy the **Access Key ID** and **Secret Access Key** (shown once).
4. Note your **S3 API endpoint**, shown on the R2 overview page. It looks like:
   `https://<your-account-id>.r2.cloudflarestorage.com`
5. (Recommended) Set an **Object lifecycle rule** on the bucket to delete objects
   after **2 days**, so old screenshots are removed automatically even without
   the server. R2 → your bucket → **Settings** → **Object lifecycle rules**.

Now in Crew HR → **Settings → Remote work**:
- **Where screenshots are stored** → *External storage (S3 / Cloudflare R2)*
- **Storage endpoint URL** → `https://<your-account-id>.r2.cloudflarestorage.com`
- **Region** → `auto`
- **Bucket name** → `crew-screenshots`
- **Access key ID** → from step 3
- **Secret access key** → from step 3

Save. New screenshots now go straight to R2. (Older screenshots already on the
server stay there until they expire.)

## Option B — Amazon S3

Same as above, but:
- **Endpoint**: `https://s3.<region>.amazonaws.com` (e.g. `https://s3.us-east-1.amazonaws.com`)
- **Region**: your bucket's region, e.g. `us-east-1`
- Create an **IAM user** with `s3:PutObject`, `s3:GetObject` and `s3:DeleteObject`
  on the bucket, and use its access key / secret.
- Keep the bucket **private** (default). A lifecycle rule to expire objects after
  2 days is recommended.

Backblaze B2 and Wasabi work the same way with their own S3 endpoints.

## Option C — Google Drive (your own Google account)

Store screenshots in your personal Google Drive (free 15 GB). Uploads go
straight from the worker's computer to Google; the HR server only opens the
upload and shows the pictures on the dashboard.

**One-time setup:**

1. Go to <https://console.cloud.google.com/> → create a project (any name).
2. **APIs & Services → Library** → search **Google Drive API** → **Enable**.
3. **APIs & Services → OAuth consent screen**:
   - User type **External**, fill the app name and your email, save.
   - **IMPORTANT — set Publishing status to "In production"**: on the OAuth
     consent screen, under **Publishing status**, click **Publish app** → confirm
     **Push to production**. You do NOT need Google verification for your own use.
     *(If you leave it in "Testing", Google expires the connection after 7 days and
     you'd have to reconnect every week — so publish it.)*
   - *(Alternative to publishing, if you prefer to stay in Testing: add your own
     Gmail under **Audience → Test users → Add users** — but remember the 7‑day
     expiry above.)*
4. **APIs & Services → Credentials → Create credentials → OAuth client ID**:
   - Application type **Web application**.
   - **Authorised JavaScript origins**: leave empty, or add just the domain
     `https://hr.crewinnovations.tech` (NO path — it rejects a path or trailing "/").
   - **Authorised redirect URIs** (this is the one that matters): click
     **+ Add URI** and add exactly, *with* the path:
     `https://hr.crewinnovations.tech/settings/gdrive/callback`
     (use your real HR site address).
   - Create it and copy the **Client ID** and **Client secret**.
5. In Crew HR → **Settings → Remote work**:
   - **Where screenshots are stored** → *External — Google Drive*.
   - Paste the **Google OAuth client ID** and **client secret**, press **Save settings**.
   - Press **Connect Google Drive**, choose your Google account and allow access.
     (If Google warns the app is unverified, click **Advanced → Go to … (unsafe)** —
     it is your own app.)

Done. New screenshots go into a **Crew Screenshots** folder in your Drive and
are deleted automatically after the keep time (Settings → Remote work → "Delete
screenshots after"). HR views them on the dashboard as usual (the pictures stay
private — only Crew HR can show them).

Notes:
- The app only gets access to files **it creates** (`drive.file` scope) — it can't
  see the rest of your Drive.
- Keep the background job (cron) running so old screenshots are deleted; Google
  Drive has no automatic 2‑day rule of its own.
- If uploads stop working, open **Settings → Remote work** and press **Connect
  Google Drive** again.

## Which should I pick?
- **Cloudflare R2** — best overall: cheapest, a true 2‑day auto‑delete rule, fully
  private links, least maintenance.
- **Google Drive** — handy if you already live in Google and don't want another
  account; 15 GB free; deletion relies on the cron job.
- **This server** — fine for a few remote workers.

## How it works / good to know
- The app asks Crew HR for a **short-lived upload link** (valid ~15 minutes),
  uploads the JPEG directly to your bucket, then tells Crew HR it's done.
- HR views screenshots through a **short-lived private link** — the bucket stays
  private; nobody can browse your pictures without going through Crew HR.
- The **ZIP download** still works: HR's server fetches the day's pictures from
  the bucket only at that moment (not continuously).
- Deletion: Crew HR deletes objects after the keep time **and** you can set a
  bucket lifecycle rule as a backstop.
- Your secret key is stored **encrypted** in the database.
- Nothing changes for employees — the desktop app handles it automatically.

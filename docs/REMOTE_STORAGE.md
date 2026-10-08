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

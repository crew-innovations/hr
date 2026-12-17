# Auto‑deploy (CI/CD) — one‑time setup

Once this is set up, deploying is **one click**: GitHub runs all tests, builds the
release, uploads it to Hostinger over SSH (keeping your `.env`, uploads, payslips
and backups), **backs up the database, runs migrations**, purges the CDN and
health‑checks the site. If any test fails, nothing ships.

The pipeline lives in `.github/workflows/deploy.yml` + `bin/deploy-hostinger.sh`.
It does **not** deploy on every work‑in‑progress push — you decide when.

## Step 1 — Turn on SSH and add a deploy key (Hostinger)
1. hPanel → **Advanced → SSH Access** → make sure SSH is **enabled**. Note the
   **IP address**, **Port** (usually `65002`) and **Username** (e.g. `u328873569`).
2. Create a key pair for the robot (on any computer, or ask me to generate one):
   `ssh-keygen -t ed25519 -f crew-deploy -N ""` → gives `crew-deploy` (private) and
   `crew-deploy.pub` (public).
3. In hPanel → SSH Access → **SSH keys** → paste the **public** key (`crew-deploy.pub`).

## Step 2 — Add the GitHub secrets
GitHub repo → **Settings → Secrets and variables → Actions → New repository secret**.
Add these:

| Secret | Value |
|---|---|
| `HOSTINGER_SSH_HOST` | the server IP from SSH Access |
| `HOSTINGER_SSH_PORT` | `65002` |
| `HOSTINGER_SSH_USER` | `u328873569` |
| `HOSTINGER_SSH_KEY` | the **private** key (`crew-deploy`), whole file incl. the BEGIN/END lines |
| `HOSTINGER_APP_PATH` | `/home/u328873569/domains/hr.crewinnovations.tech/public_html` |
| `HOSTINGER_API_TOKEN` | *(optional)* a Hostinger API token, to purge the CDN automatically. Make it at hPanel → account → **API**. Leave it out and the CDN purge is just skipped (assets still update via their `?v=` cache‑buster). |

> The private key never leaves GitHub's encrypted secrets. `.env` and everything
> in `storage/` on the server are never overwritten.

## Step 3 — Deploy
Three ways, whichever you like:
- **Button:** GitHub → **Actions → "Test and deploy" → Run workflow** → pick the
  branch (e.g. `claude/crew-innovations-hr-system-3rr2mz`) → Run. 
- **Merge to `main`** — deploys automatically.
- **Tag a release** — `git tag v1.59.0 && git push --tags` deploys that version.

Watch the run in the Actions tab. Green = tests passed, deployed, migrated, CDN
purged, site healthy. If the SSH secrets aren't set yet, the run **skips the
deploy with a warning** (it won't fail), so it's safe to commit before setup.

## What it does on the server (safe)
`bin/deploy-hostinger.sh`: uploads the zip → extracts over the app folder but
**keeps** `.env` and `storage/` → `php bin/console backup` (DB safety copy) →
`php bin/console migrate` → done. Then the workflow purges the CDN and checks
`/api/health`.

## Don't forget the cron (once)
For scheduled jobs (attendance auto‑absent, SRM sync/pull, emails, backups),
hPanel → **Advanced → Cron Jobs**, every 5 minutes:

```
/usr/bin/php /home/u328873569/domains/hr.crewinnovations.tech/public_html/bin/cron.php
```

## Rollback
Each deploy takes a DB backup first (in `storage/backups`). To roll back code,
re‑run the workflow on an older tag; to roll back data, restore the backup from
Settings → System or the file in `storage/backups`.

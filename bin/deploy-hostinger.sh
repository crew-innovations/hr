#!/usr/bin/env bash
# Deploys a release build to Hostinger over SSH (Premium/Business plans and up).
#
# Required environment variables (never commit them):
#   HOSTINGER_SSH_HOST      e.g. 185.xxx.xxx.xxx   (hPanel > Advanced > SSH Access)
#   HOSTINGER_SSH_PORT      usually 65002
#   HOSTINGER_SSH_USER      e.g. u123456789
#   HOSTINGER_SSH_PASSWORD  or use an SSH key loaded in ssh-agent instead
#   HOSTINGER_APP_PATH      absolute path of the app folder, e.g.
#                           /home/u123456789/domains/crewinnovations.tech/public_html/hr
#
# The script uploads the ZIP, extracts it over the app folder while KEEPING
# .env and storage/ (payslips, uploads, logs), runs migrations, and prints the
# cron command. Run bin/build-release.sh first.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${HOSTINGER_SSH_HOST:?set HOSTINGER_SSH_HOST}"
: "${HOSTINGER_SSH_USER:?set HOSTINGER_SSH_USER}"
: "${HOSTINGER_APP_PATH:?set HOSTINGER_APP_PATH}"
PORT="${HOSTINGER_SSH_PORT:-65002}"
ZIP="$(ls -t "$ROOT"/build/crew-hr-*.zip 2>/dev/null | head -1 || true)"
[ -n "$ZIP" ] || { echo "No build found. Run: bash bin/build-release.sh"; exit 1; }

SSH=(ssh -p "$PORT" -o StrictHostKeyChecking=accept-new "$HOSTINGER_SSH_USER@$HOSTINGER_SSH_HOST")
SCP=(scp -P "$PORT" -o StrictHostKeyChecking=accept-new)
if [ -n "${HOSTINGER_SSH_PASSWORD:-}" ]; then
    command -v sshpass >/dev/null || { echo "Install sshpass or use an SSH key."; exit 1; }
    export SSHPASS="$HOSTINGER_SSH_PASSWORD"
    SSH=(sshpass -e "${SSH[@]}"); SCP=(sshpass -e "${SCP[@]}")
fi

echo "Uploading $(basename "$ZIP")..."
"${SCP[@]}" "$ZIP" "$HOSTINGER_SSH_USER@$HOSTINGER_SSH_HOST:crew-hr-release.zip"

"${SSH[@]}" bash -s -- "$HOSTINGER_APP_PATH" <<'REMOTE'
set -euo pipefail
APP="$1"
mkdir -p "$APP"
TMP="$(mktemp -d)"
unzip -qo ~/crew-hr-release.zip -d "$TMP"
# keep runtime data and configuration
rm -rf "$TMP/storage"
cp -a "$TMP/." "$APP/"
mkdir -p "$APP"/storage/{logs,sessions,cache,payslips,backups,uploads/photos,uploads/company,uploads/imports}
chmod -R u+rwX,go-rwx "$APP/storage"
[ -f "$APP/.env" ] && chmod 640 "$APP/.env"
rm -rf "$TMP" ~/crew-hr-release.zip
cd "$APP"
if [ -f .env ] && [ -f storage/installed.lock ]; then
    php bin/console backup     # safety copy before any database change
    php bin/console migrate
else
    echo "First deployment: open https://<your-subdomain>/install to finish setup."
fi
echo "Cron (hPanel > Advanced > Cron Jobs, every 5 minutes):"
echo "  $(command -v php) $APP/bin/cron.php"
REMOTE
echo "Deployed."

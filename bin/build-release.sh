#!/usr/bin/env bash
# Builds a ready-to-upload ZIP (includes production vendor/, no dev tools,
# no tests, no .env, empty storage). Upload it with Hostinger File Manager
# or use bin/deploy-hostinger.sh.
#
#   bash bin/build-release.sh            -> build/crew-hr-<version>.zip
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
VERSION="$(php -r 'echo (require "'"$ROOT"'/config/app.php")["version"] ?? "1.0.0";' 2>/dev/null || echo 1.0.0)"
OUT="$ROOT/build"
STAGE="$OUT/crew-hr"
rm -rf "$STAGE" && mkdir -p "$STAGE"

# copy sources
( cd "$ROOT" && tar --exclude='./build' --exclude='./.git' --exclude='./vendor' --exclude='./tests' --exclude='./.env' \
    --exclude='./storage/*' --exclude='./phpunit.xml' --exclude='./.phpunit*' --exclude='./bin/dev-router.php' -cf - . ) | ( cd "$STAGE" && tar -xf - )
# empty runtime folders, protected
for d in logs sessions cache payslips backups uploads/photos uploads/company uploads/imports; do mkdir -p "$STAGE/storage/$d"; done
cp "$ROOT/storage/.htaccess" "$STAGE/storage/.htaccess"
cp "$ROOT/storage/README.md" "$STAGE/storage/README.md"

# production dependencies only
( cd "$STAGE" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --quiet )
# slim vendor: no VCS metadata, tests, docs or examples
find "$STAGE/vendor" -type d \( -name .git -o -name tests -o -name test -o -name Tests -o -name docs -o -name examples \) -prune -exec rm -rf {} +
find "$STAGE/vendor" -type f \( -name '*.md' -o -name 'phpunit.xml*' -o -name '.gitignore' -o -name '.gitattributes' \) -delete
rm -f "$STAGE/vendor/phpmailer/phpmailer/get_oauth_token.php"
printf '<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n' > "$STAGE/vendor/.htaccess"

ZIP="$OUT/crew-hr-$VERSION.zip"
rm -f "$ZIP"
( cd "$STAGE" && zip -qr -X "$ZIP" . )
echo "Release: $ZIP ($(du -h "$ZIP" | cut -f1))"

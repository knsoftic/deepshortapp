#!/bin/bash
# Deep Shot deploy on cPanel (account deepsho). A cron job runs this every minute:
#   /bin/bash /home/deepsho/deepshot/deploy/cpanel-deploy.sh
# It does nothing unless the code changed (cPanel Git "Update from Remote" pulled a new commit)
# or /home/deepsho/deepshot-setup.done was deleted. Output goes to ~/deepshot-setup.log.
HOME_DIR=/home/deepsho
APP=$HOME_DIR/deepshot
DONE=$HOME_DIR/deepshot-setup.done
PHP=/usr/local/bin/php
LOG=$HOME_DIR/deepshot-setup.log

REV=$(cat "$APP/.git/refs/heads/main" 2>/dev/null || echo unknown)
[ -f "$DONE" ] && [ "$(cat "$DONE")" = "$REV" ] && exit 0

{
echo "=== $(date) $REV ==="
cd "$HOME_DIR" || exit 1

# The web root must be a real folder (LiteSpeed does not follow a linked one).
if [ -L public_html ] && [ -d public_html.old ]; then
  rm public_html && mv public_html.old public_html && echo "public_html restored"
fi

# Copy the app's public files (index.php, assets, icons) into the web root.
if command -v rsync >/dev/null 2>&1; then
  rsync -a --delete --exclude .well-known --exclude cgi-bin --exclude deepshot-path.php "$APP/public/" public_html/
else
  cp -a "$APP/public/." public_html/
fi
echo "public files copied"

cd "$APP/laravel" || exit 1
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
         storage/logs storage/app/private bootstrap/cache
chmod -R u+rwX storage bootstrap/cache

grep -q "^APP_KEY=base64" .env || $PHP artisan key:generate --force
if grep -q "^DB_PASSWORD=[^[:space:]]" .env; then
  $PHP artisan migrate --force && $PHP artisan optimize && echo "SETUP OK" && echo "$REV" > "$DONE"
else
  echo "Waiting: DB_PASSWORD is empty in .env"
fi
} >> "$LOG" 2>&1

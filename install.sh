#!/usr/bin/env bash
# =============================================================================
#  Deep Shot — installer and updater
#
#  First install (asks a few questions):   bash install.sh
#  Update after new code (no questions):   bash install.sh --update
#
#  Options:
#    --php=/path/to/php        use this PHP (8.2 or newer)
#    --webroot=/path/folder    copy the site files into this web folder (e.g. ~/public_html)
#    --update                  keep the current settings; just update files, database and caches
#
#  Read "Installation Guide.txt" first. Passwords you type here are hidden and are
#  only written to laravel/.env (which only your hosting account can read).
# =============================================================================
set -u

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LARAVEL="$APP_DIR/laravel"
PUBLIC="$APP_DIR/public"
CONF="$LARAVEL/storage/app/install.conf"
ENV_FILE="$LARAVEL/.env"

PHP_BIN=""
WEBROOT=""
UPDATE=0
for arg in "$@"; do
    case "$arg" in
        --php=*) PHP_BIN="${arg#*=}" ;;
        --webroot=*) WEBROOT="${arg#*=}" ;;
        --update) UPDATE=1 ;;
        -h|--help) sed -n '2,15p' "$0"; exit 0 ;;
        *) echo "Unknown option: $arg (see: bash install.sh --help)"; exit 1 ;;
    esac
done

# ---------- small helpers -----------------------------------------------------
# Answers are read from the keyboard (kept on fd 3); every other program gets no input, so none can swallow them.
exec 3<&0 </dev/null
if [ -t 1 ]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; N=$'\e[0m'; else B=""; G=""; Y=""; R=""; N=""; fi
step() { echo; echo "${B}== $* ==${N}"; }
ok()   { echo "${G}✔${N} $*"; }
warn() { echo "${Y}!${N} $*"; }
fail() { echo "${R}✘ $*${N}"; exit 1; }
ask() {          # ask VAR "Question" "default"
    local __var="$1" __q="$2" __def="${3:-}" __ans
    if [ -n "$__def" ]; then read -u 3 -r -p "$__q [$__def]: " __ans || fail "No answer given (input closed)."; else read -u 3 -r -p "$__q: " __ans || fail "No answer given (input closed)."; fi
    printf -v "$__var" '%s' "${__ans:-$__def}"
}
ask_secret() {   # ask_secret VAR "Question"  (typed text is not shown)
    local __var="$1" __q="$2" __ans
    read -u 3 -r -s -p "$__q: " __ans || fail "No answer given (input closed)."; echo
    printf -v "$__var" '%s' "$__ans"
}
confirm() {      # confirm "Question" Y|N
    local __ans __def="${2:-Y}"
    read -u 3 -r -p "$1 [$( [ "$__def" = Y ] && echo Y/n || echo y/N )]: " __ans || fail "No answer given (input closed)."
    __ans="${__ans:-$__def}"
    [[ "$__ans" =~ ^[Yy] ]]
}
conf_get() { [ -f "$CONF" ] && sed -n "s/^$1=//p" "$CONF" | tail -n 1; }
artisan() { (cd "$LARAVEL" && "$PHP_BIN" artisan "$@" < /dev/null); }
artisan_ask() { (cd "$LARAVEL" && "$PHP_BIN" artisan "$@" <&3); }   # for the one step that asks questions

[ -f "$LARAVEL/artisan" ] && [ -f "$PUBLIC/index.php" ] || fail "Run this from the Deep Shot folder (the one that has laravel/ and public/ inside)."

echo "${B}Deep Shot installer${N}  —  $APP_DIR"
[ "$UPDATE" = 1 ] && echo "Mode: update (current settings are kept)"

# ---------- 1. PHP ----------------------------------------------------------------
step "1/9  Checking PHP"
[ -z "$PHP_BIN" ] && PHP_BIN="$(conf_get PHP_BIN)"
php_ok() { [ -x "$1" ] || command -v "$1" >/dev/null 2>&1 || return 1; [ "$("$1" -r 'echo PHP_VERSION_ID >= 80200 ? 1 : 0;' 2>/dev/null)" = 1 ]; }
if [ -n "$PHP_BIN" ] && ! php_ok "$PHP_BIN"; then
    fail "$PHP_BIN is not PHP 8.2 or newer."
fi
if [ -z "$PHP_BIN" ]; then
    for cand in php /usr/local/bin/php /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php \
                /opt/cpanel/ea-php82/root/usr/bin/php /usr/bin/php8.4 /usr/bin/php8.3 /usr/bin/php8.2 /usr/local/bin/ea-php83 /usr/local/bin/ea-php82; do
        if php_ok "$cand"; then PHP_BIN="$(command -v "$cand" || echo "$cand")"; break; fi
    done
fi
[ -n "$PHP_BIN" ] || fail "PHP 8.2 or newer was not found. In cPanel open 'Select PHP Version' (or MultiPHP Manager) and pick 8.2/8.3, or run: bash install.sh --php=/path/to/php"
ok "PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') ($PHP_BIN)"

MISSING="$("$PHP_BIN" -r '
    $need = ["pdo_mysql", "mbstring", "openssl", "gd", "zip", "fileinfo", "curl", "ctype", "tokenizer", "xml", "dom", "session", "filter"];
    $miss = array_values(array_filter($need, fn ($e) => ! extension_loaded($e)));
    if (extension_loaded("gd") && ! function_exists("imagettftext")) $miss[] = "gd with FreeType (fonts)";
    if (! defined("PASSWORD_ARGON2ID")) $miss[] = "Argon2 password hashing (sodium or argon2)";
    echo implode(", ", $miss);')"
[ -z "$MISSING" ] || fail "PHP is missing: $MISSING. In cPanel → Select PHP Version → Extensions, tick them, then run this again."
ok "PHP extensions are all there"

# ---------- 2. Composer packages -----------------------------------------------------
step "2/9  Installing the code libraries (Composer)"
COMPOSER=()
try_composer() {   # works as a PHP file (phar) run by our PHP, or as a command on its own
    local p="$1"
    [ -n "$p" ] && [ -f "$p" ] || return 1
    if "$PHP_BIN" "$p" --no-ansi --version < /dev/null 2>/dev/null | grep -q "Composer version"; then COMPOSER=("$PHP_BIN" "$p"); return 0; fi
    if [ -x "$p" ] && "$p" --no-ansi --version < /dev/null 2>/dev/null | grep -q "Composer version"; then COMPOSER=("$p"); return 0; fi
    return 1
}
for cand in "$LARAVEL/composer.phar" "$(command -v composer 2>/dev/null)" "$(dirname "$(command -v composer 2>/dev/null || echo /x)")/composer.phar" \
            /usr/local/bin/composer /opt/cpanel/composer/bin/composer; do
    try_composer "$cand" && break
done
if [ ${#COMPOSER[@]} -eq 0 ]; then
    echo "Composer was not found; downloading it from getcomposer.org (checked against its published SHA-256)…"
    get() { if command -v curl >/dev/null 2>&1; then curl -fsSL "$1"; else wget -qO- "$1"; fi; }
    get https://getcomposer.org/download/latest-stable/composer.phar > "$LARAVEL/composer.phar" || fail "Could not download Composer."
    SUM="$(get https://getcomposer.org/download/latest-stable/composer.phar.sha256 2>/dev/null | cut -c1-64)"
    HAVE="$("$PHP_BIN" -r 'echo hash_file("sha256", $argv[1]);' "$LARAVEL/composer.phar")"
    if [ -z "$SUM" ] || [ "$SUM" != "$HAVE" ]; then rm -f "$LARAVEL/composer.phar"; fail "The downloaded Composer did not match its checksum, so it was deleted."; fi
    COMPOSER=("$PHP_BIN" "$LARAVEL/composer.phar")
fi
(cd "$LARAVEL" && COMPOSER_ALLOW_SUPERUSER=1 "${COMPOSER[@]}" install --no-dev --optimize-autoloader --no-interaction --no-progress --no-ansi < /dev/null) \
    || fail "Composer could not install the libraries (see the messages above)."
ok "Libraries installed"

# ---------- 3. Settings (.env) ----------------------------------------------------------
step "3/9  Site settings and database"
mkdir -p "$LARAVEL/storage/app"
NEW_ENV=0
if [ ! -f "$ENV_FILE" ]; then
    [ "$UPDATE" = 1 ] && fail "laravel/.env is missing. Run 'bash install.sh' (without --update) to create it."
    cp "$LARAVEL/.env.example" "$ENV_FILE"; NEW_ENV=1
fi
chmod 600 "$ENV_FILE" 2>/dev/null || true

ASK_SETTINGS=0
if [ "$NEW_ENV" = 1 ]; then ASK_SETTINGS=1
elif [ "$UPDATE" = 0 ] && ! confirm "laravel/.env already exists. Keep its settings?" Y; then ASK_SETTINGS=1; fi

if [ "$ASK_SETTINGS" = 1 ]; then
    echo "Create a MySQL/MariaDB database and a user for it first (cPanel → MySQL Databases),"
    echo "and give that user ALL PRIVILEGES on the database."
    SITE_URL=""
    until [[ "$SITE_URL" =~ ^https?://[^/[:space:]]+ ]]; do ask SITE_URL "Site address, for example https://example.com" ""; done
    SITE_URL="${SITE_URL%/}"
    for try in 1 2 3; do
        ask DB_HOST "Database host" "localhost"
        ask DB_PORT "Database port" "3306"
        ask DB_DATABASE "Database name" ""
        ask DB_USERNAME "Database user" ""
        ask_secret DB_PASSWORD "Database password (hidden)"
        ERR="$(DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE="$DB_DATABASE" DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" "$PHP_BIN" -r '
            try { new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD"), [PDO::ATTR_TIMEOUT => 8]); }
            catch (Throwable $e) { echo $e->getMessage(); }')"
        [ -z "$ERR" ] && { ok "Connected to the database"; break; }
        warn "Could not connect: $ERR"
        [ "$try" = 3 ] && fail "Check the database name, user and password in cPanel → MySQL Databases, then run this again."
    done

    # Write the values with PHP so any character in a password is stored safely (never shown on screen)
    SITE_URL="$SITE_URL" DB_HOST="$DB_HOST" DB_PORT="$DB_PORT" DB_DATABASE="$DB_DATABASE" DB_USERNAME="$DB_USERNAME" DB_PASSWORD="$DB_PASSWORD" \
    "$PHP_BIN" -r '
        $file = $argv[1];
        $env = file_get_contents($file);
        $quote = function ($v) {
            if ($v === "" || preg_match("/^[A-Za-z0-9_.:\/@+-]+$/", $v)) return $v;
            if (strpos($v, "\x27") === false) return "\x27".$v."\x27";
            return "\"".addcslashes($v, "\\\"\$")."\"";
        };
        $https = str_starts_with(getenv("SITE_URL"), "https://");
        $set = [
            "APP_ENV" => "production", "APP_DEBUG" => "false", "APP_URL" => getenv("SITE_URL"), "LOG_LEVEL" => "warning",
            "SESSION_SECURE_COOKIE" => $https ? "true" : "false",
            "DB_CONNECTION" => "mysql", "DB_HOST" => getenv("DB_HOST"), "DB_PORT" => getenv("DB_PORT"),
            "DB_DATABASE" => getenv("DB_DATABASE"), "DB_USERNAME" => getenv("DB_USERNAME"), "DB_PASSWORD" => getenv("DB_PASSWORD"),
            "DEMO_WHATSAPP" => "", "DEMO_PASSWORD" => "",
        ];
        foreach ($set as $k => $v) {
            $line = $k."=".$quote($v);
            $env = preg_match("/^".$k."=.*$/m", $env) ? preg_replace_callback("/^".$k."=.*$/m", fn () => $line, $env) : rtrim($env)."\n".$line."\n";
        }
        file_put_contents($file, $env);' "$ENV_FILE" || fail "Could not write laravel/.env"
    unset DB_PASSWORD
    ok "Settings saved in laravel/.env"
    [[ "$SITE_URL" == https://* ]] || warn "The address is not https://. Phones only install the app and allow notifications on HTTPS — turn on SSL (cPanel → SSL/TLS Status → Run AutoSSL)."
else
    ok "Keeping the current laravel/.env"
fi

grep -q "^APP_KEY=base64:" "$ENV_FILE" || { artisan key:generate --force >/dev/null && ok "Secret app key created"; }

# ---------- 4. Folders --------------------------------------------------------------------
step "4/9  Folders and permissions"
mkdir -p "$LARAVEL"/storage/framework/{cache/data,sessions,views} "$LARAVEL"/storage/{logs,app/private} "$LARAVEL/bootstrap/cache"
chmod -R u+rwX "$LARAVEL/storage" "$LARAVEL/bootstrap/cache"
chmod 600 "$ENV_FILE" 2>/dev/null || true
ok "storage/ and bootstrap/cache/ are writable; .env is private"

# ---------- 5. Database tables --------------------------------------------------------------
step "5/9  Database tables"
if [ "$UPDATE" = 1 ] && artisan migrate:status >/dev/null 2>&1; then
    artisan down --retry=30 >/dev/null 2>&1 && trap 'artisan up >/dev/null 2>&1' EXIT && echo "Site paused for the update (it comes back by itself)."
fi
artisan migrate --force || fail "Creating the tables failed (see above). Check the database settings in laravel/.env."
ok "Tables are up to date"

# ---------- 6. Web folder --------------------------------------------------------------------
step "6/9  Web folder (what your domain shows)"
[ -z "$WEBROOT" ] && WEBROOT="$(conf_get WEBROOT)"
if [ -z "$WEBROOT" ] && [ "$UPDATE" = 0 ]; then
    echo "  1) My domain's document root points to: $PUBLIC   (best — nothing to copy)"
    echo "  2) Copy the site files into my domain's folder (for example $HOME/public_html)"
    ask CHOICE "Choose 1 or 2" "2"
    if [ "$CHOICE" = 2 ]; then ask WEBROOT "Folder of your domain" "$HOME/public_html"; else WEBROOT="-"; fi
fi
if [ -n "$WEBROOT" ] && [ "$WEBROOT" != "-" ]; then
    WEBROOT="${WEBROOT%/}"
    mkdir -p "$WEBROOT" || fail "Cannot create $WEBROOT"
    [ "$(cd "$WEBROOT" && pwd)" = "$PUBLIC" ] && fail "That is the app's own public/ folder; choose option 1 instead."
    [ -f "$WEBROOT/index.html" ] && mv "$WEBROOT/index.html" "$WEBROOT/index.html.old" && warn "Renamed an old index.html to index.html.old (it would hide the site)."
    if command -v rsync >/dev/null 2>&1; then rsync -a "$PUBLIC/" "$WEBROOT/"; else cp -a "$PUBLIC/." "$WEBROOT/"; fi
    # Tell index.php where the app is when it is not next to the web folder
    if [ ! -d "$WEBROOT/../laravel" ] && [ ! -d "$WEBROOT/../deepshot/laravel" ]; then
        printf "<?php\n// Written by install.sh: where the Deep Shot app lives.\nreturn %s;\n" "$("$PHP_BIN" -r 'echo var_export($argv[1], true);' "$LARAVEL")" > "$WEBROOT/deepshot-path.php"
    else
        rm -f "$WEBROOT/deepshot-path.php"
    fi
    ok "Site files copied to $WEBROOT"
else
    ok "Domain uses $PUBLIC directly"
fi

# Remember choices for updates (no secrets in this file)
{ echo "PHP_BIN=$PHP_BIN"; echo "WEBROOT=${WEBROOT:--}"; echo "INSTALLED_AT=$(date '+%Y-%m-%d %H:%M')"; } > "$CONF"

# ---------- 7. Speed-up caches ----------------------------------------------------------------
step "7/9  Speed-up caches"
artisan optimize:clear >/dev/null 2>&1
artisan optimize >/dev/null || fail "Building the caches failed. Run: cd laravel && $PHP_BIN artisan optimize"
ok "Config, routes and pages cached"

# ---------- 8. First admin ---------------------------------------------------------------------
step "8/9  Admin account"
if [ "$UPDATE" = 1 ]; then
    ok "Skipped on updates (add more admins in Admin → Users, or: cd laravel && $PHP_BIN artisan deepshot:create-admin)"
else
    echo "The main admin logs in with a WhatsApp number and password (an existing admin is kept)."
    until artisan_ask deepshot:create-admin --if-none; do confirm "Try again?" Y || break; done
fi

# ---------- 9. Scheduled jobs (cron) -------------------------------------------------------------
step "9/9  Scheduled jobs"
CRON_LINE="* * * * * cd \"$LARAVEL\" && \"$PHP_BIN\" artisan schedule:run >> /dev/null 2>&1"
if command -v crontab >/dev/null 2>&1 && crontab -l 2>/dev/null | grep -F "$LARAVEL" | grep -q "schedule:run"; then
    ok "The every-minute job is already set"
elif [ "$UPDATE" = 0 ] && command -v crontab >/dev/null 2>&1 && confirm "Add the every-minute job (notifications, reminders, clean-up) to cron now?" Y; then
    (crontab -l 2>/dev/null; echo "$CRON_LINE") | crontab - && ok "Cron job added"
else
    warn "Add this cron job (cPanel → Cron Jobs → Once Per Minute):"
    echo "    $CRON_LINE"
fi

# ---------- Done -------------------------------------------------------------------------------------
URL="$(sed -n 's/^APP_URL=//p' "$ENV_FILE" | tr -d "\"'")"
echo
echo "${G}${B}Deep Shot is ready.${N}  Open: $URL"
[ "$UPDATE" = 1 ] && exit 0
cat <<EOF

Next steps (in the site, signed in as admin):
  • Admin → Site settings: name, words, preview switch, device limits, contact numbers
  • Admin → Payments → Payment settings: gateway merchant ID / secret (typed there, never in files)
  • Admin → AI settings: optional key for "From an image"
  • Admin → Templates → Import: bring templates from another Deep Shot site (.zip from "Export all")
  • Turn on HTTPS if it is not on yet — phones need it to install the app and get notifications.

Updating later: put the new code in this folder (git pull, or upload), then run:
    bash install.sh --update
Logs: $LARAVEL/storage/logs/
EOF

#!/usr/bin/env bash
#
# Brings production to the release marked "Latest" on GitHub. Cron on the hosting runs
# it every minute: GitHub cannot connect to the hosting, so the hosting comes for the
# release itself. A rollback is the same path: mark an older release as "Latest".
#
# It lives outside the app folder, next to its settings (see config.example), and does
# not update itself: a broken release must not break the way to install the next one.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"
source ./config

ARCHIVE=rent-radar.tar.gz
KEEP_BACKUPS=5

# Cron looks for commands only in /usr/bin and /bin, sendmail is not there
PATH=$PATH:/usr/sbin

# What cPanel and the app itself keep in the app folder; a release must not touch it
KEEP_FILES=(
    --exclude=/.env
    --exclude=/storage
    --exclude=/public/.well-known
    --exclude=/public/.user.ini
    --exclude=/public/php.ini
    --exclude=/public/cgi-bin
    --exclude=/public/storage
)

log() {
    echo "$(date -u '+%Y-%m-%d %H:%M:%S') $*"
}

# An admin sets the address in the panel, an empty one means "no letters". It comes from the
# database and not from the app, because a letter is needed most when the app is broken.
# MAIL_TO is only for the case when the database cannot tell: it does not answer, or the
# release has no such column
mail_to() {
    local address
    if address=$(database mariadb --connect-timeout=10 --batch --skip-column-names \
        --execute="SELECT COALESCE(technical_email, '') FROM settings" "$(env_value DB_DATABASE)" 2> /dev/null); then
        echo "$address"
    else
        echo "$MAIL_TO"
    fi
}

# There is no GitHub job to look at, so the result comes by mail
report() {
    local to
    log "$1"
    to=$(mail_to)
    [[ -n "$to" ]] || return 0

    printf 'From: Rent Radar <%s>\nTo: %s\nSubject: Rent Radar: %s\n\n%s\n' \
        "$MAIL_FROM" "$to" "$1" "Details: $PWD/update.log" \
        | sendmail -t -i || log 'The mail was not sent.'
}

# GitHub answers this address with a redirect to .../releases/tag/v1.2.3. Its API would give
# the same, but only 60 times an hour for all the sites that share the address of the hosting
latest_version() {
    local page
    page=$(curl -fsS --max-time 30 -o /dev/null -w '%{redirect_url}' "$GITHUB_URL/releases/latest") \
        && echo "${page##*/}"
}

download() {
    curl -fsSL --max-time 300 -o "incoming/$1" "$GITHUB_URL/releases/download/$version/$1"
}

artisan() {
    "$PHP" "$APP_DIR/artisan" "$@" --no-interaction --no-ansi
}

env_value() {
    sed -n "s/^$1=//p" "$APP_DIR/.env" | tail -n 1 | sed 's/^"\(.*\)"$/\1/'
}

# Runs mariadb or mariadb-dump as the app. The password goes through a file: the command
# itself is visible to the other users of the server
database() {
    local command=$1 status=0
    shift

    (
        umask 077
        printf '[client]\nhost="%s"\nport="%s"\nuser="%s"\npassword="%s"\n' \
            "$(env_value DB_HOST)" "$(env_value DB_PORT)" \
            "$(env_value DB_USERNAME)" "$(env_value DB_PASSWORD)" > database.cnf
    ) && "$command" --defaults-extra-file=database.cnf "$@" || status=$?

    rm -f database.cnf
    return "$status"
}

backup_database() {
    local file
    file="backups/$(date -u '+%Y%m%d-%H%M%S')-before-$version.sql.gz"

    (
        umask 077
        database mariadb-dump --single-transaction "$(env_value DB_DATABASE)" | gzip > "$file"
    ) || { rm -f "$file"; return 1; }

    find backups -name '*.sql.gz' | sort -r | tail -n "+$((KEEP_BACKUPS + 1))" | xargs -r rm -f
}

# Nothing cached by another version may survive in bootstrap/cache. It is emptied once more
# at the end: /up answers in maintenance mode too, and a request in the middle of the copying
# makes Laravel save the list of packages while vendor is still old
put_code() {
    rsync -a --checksum --delete "${KEEP_FILES[@]}" "$1/" "$APP_DIR/" \
        && rsync -a --ignore-existing "$1/storage/" "$APP_DIR/storage/" \
        && rm -f "$APP_DIR"/bootstrap/cache/*.php
}

# A failed release is not tried again every minute; delete the file "failed" to retry
give_up() {
    echo "$version" > failed
    report "$1"
    exit 1
}

mkdir -p backups
exec 8> update.lock
flock -n 8 || exit 0

# 1. Is there something to install?

version=$(latest_version) || { log 'GitHub did not answer.'; exit 1; }
if [[ ! "$version" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    log 'There is no release to install.'
    exit 1
fi

installed=$(cat installed 2> /dev/null || true)
[[ "$version" == "$installed" ]] && exit 0
[[ "$version" == "$(cat failed 2> /dev/null || true)" ]] && exit 0

if [[ ! -f "$APP_DIR/.env" ]]; then
    log "No $APP_DIR/.env, create it first."
    exit 1
fi

# 2. Download and unpack while the installed version keeps working

log "Installing $version, now: ${installed:-nothing}."
rm -rf incoming
mkdir -p incoming/app
download "$ARCHIVE" && download "$ARCHIVE.sha256" \
    || { log 'The download failed, the next run will try again.'; exit 1; }
(cd incoming && sha256sum --check --quiet "$ARCHIVE.sha256") \
    || give_up "$version was not installed: the archive is damaged"
tar -xzf "incoming/$ARCHIVE" --no-same-owner -C incoming/app \
    || give_up "$version was not installed: the archive cannot be unpacked"

# 3. Close the app and wait for the scheduler, which holds the same lock while it works

[[ -z "$installed" ]] || artisan down --render=errors::503 --retry=60 \
    || log 'Maintenance mode did not turn on, going on.'
exec 9> app.lock
if ! flock -w 300 9; then
    [[ -z "$installed" ]] || artisan up
    log 'The scheduler is still busy, the next run will try again.'
    exit 1
fi

if ! backup_database; then
    [[ -z "$installed" ]] || artisan up
    give_up "$version was not installed: the database was not backed up"
fi

# 4. Install. The database is never rolled back: a migration must leave it usable for
#    the previous version, so after a failure it is enough to return the previous code

if put_code incoming/app && artisan migrate --force && artisan optimize && artisan up; then
    echo "$version" > installed
    rm -rf current failed
    mv incoming/app current
    rm -rf incoming
    report "$version is installed"
elif [[ -d current ]] && put_code current && artisan optimize && artisan up; then
    give_up "$version failed, $installed is back"
else
    give_up "$version failed, the app is down"
fi

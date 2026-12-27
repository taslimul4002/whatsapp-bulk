#!/usr/bin/env bash
set -Eeuo pipefail
umask 0002

base=/srv/namaa-whatsapp
domain=whatsapp.namaaalqimmah.com
switched=0

if [[ ${SSH_ORIGINAL_COMMAND:-} =~ ^(check|deploy)[[:space:]]([0-9a-f]{40})$ ]]; then
    operation=${BASH_REMATCH[1]}
    revision=${BASH_REMATCH[2]}
else
    echo "Expected a deployment request containing a full commit SHA." >&2
    exit 1
fi

if [[ $(id -un) != namaa-deploy ]]; then
    echo "Deployments must run as namaa-deploy." >&2
    exit 1
fi

for path in "$base/.git" "$base/.env" "$base/storage" "$base/public/.user.ini"; do
    if [[ ! -e $path ]]; then
        echo "Required deployment path is missing: $path" >&2
        exit 1
    fi
done

if [[ ! -L $base/current || ! -d $base/current ]]; then
    echo "The current release link is missing or invalid." >&2
    exit 1
fi

exec 9>"$base/.deploy.lock"
if ! flock -n 9; then
    echo "Another deployment is already running." >&2
    exit 1
fi

previous=$(readlink "$base/current")
release=

rollback() {
    local error=${1:-$?}
    trap - ERR HUP INT TERM

    if (( switched )); then
        echo "Deployment failed; restoring the previous release." >&2
        if ln -s "$previous" "$base/.rollback-$$" &&
            mv -Tf "$base/.rollback-$$" "$base/current"; then
            if ! php "$base/current/artisan" queue:restart --no-interaction; then
                echo "Could not restart workers after rollback; check Supervisor." >&2
            fi
        else
            echo "Could not restore the previous release; manual intervention is required." >&2
        fi
    fi

    echo "Deployment failed with exit status $error." >&2
    exit "$error"
}

trap 'rollback $?' ERR
trap 'rollback 129' HUP
trap 'rollback 130' INT
trap 'rollback 143' TERM

export HOME="$base"

git -C "$base" fetch --no-tags origin master
if [[ $(git -C "$base" rev-parse 'FETCH_HEAD^{commit}') != "$revision" ]]; then
    echo "The requested commit is not the latest master commit; refusing deployment." >&2
    exit 1
fi

mkdir -p "$base/releases"
release=$(mktemp -d "$base/releases/$revision.XXXXXXXX")
chmod 0755 "$release"
git -C "$base" archive "$revision" | tar -x -C "$release" --exclude=storage --exclude='storage/*'

ln -s "$base/.env" "$release/.env"
ln -s "$base/storage" "$release/storage"
ln -s "$base/public/.user.ini" "$release/public/.user.ini"
ln -s "$base/storage/app/public" "$release/public/storage"

cd "$release"
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
npm ci --include=dev --include=optional --no-audit
npm run build

chgrp -R www-data bootstrap/cache
chmod -R g+rwX bootstrap/cache
find bootstrap/cache -type d -exec chmod g+s {} +

if ! php artisan migrate:status --pending=1 --no-ansi --no-interaction; then
    echo "Migration status check failed or migrations are pending; review them manually." >&2
    echo "Staged release: $release" >&2
    exit 1
fi

if [[ $operation == check ]]; then
    echo "Release preparation succeeded without changing the live app: $release"
    exit 0
fi

link="$base/.current-${release##*/}"
ln -s "$release" "$link"
switched=1
mv -Tf "$link" "$base/current"

php "$base/current/artisan" queue:restart --no-interaction
status=$(curl --noproxy '*' --resolve "$domain:443:127.0.0.1" \
    --connect-timeout 5 --max-time 15 --fail --silent --show-error \
    --output /dev/null --write-out '%{http_code}' "https://$domain/up")
if [[ $status != 200 ]]; then
    echo "Health check returned HTTP $status instead of 200." >&2
    false
fi

switched=0
trap - ERR HUP INT TERM
echo "Deployed $revision successfully."

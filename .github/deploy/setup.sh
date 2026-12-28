#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

base=/srv/namaa-whatsapp
nginx=/etc/nginx/sites-available/namaa-whatsapp
cron=/etc/cron.d/namaa-whatsapp
installed=/usr/local/sbin/namaa-whatsapp-deploy
key=/root/namaa-whatsapp-github-key
backup=

fail() {
    echo "$*" >&2
    exit 1
}

trap 'echo "Setup failed on line $LINENO. Do not retry until the error is reviewed. Configuration backups: ${backup:-not created}." >&2' ERR

[[ $(id -u) == 0 ]] || fail "Run setup as root."
id namaa-deploy >/dev/null
[[ $(passwd -S namaa-deploy | awk '{print $2}') == L ]] || fail "The deployment account password must be locked."
mapfile -d '' -t worker_configs < <(find /etc/supervisor/conf.d -maxdepth 1 -type f -name '*.conf' -exec grep -lZFx '[program:namaa-whatsapp-worker]' {} +)
[[ ${#worker_configs[@]} == 1 ]] || fail "Could not uniquely identify the Supervisor worker configuration."
supervisor=${worker_configs[0]}
for path in "$base/.git" "$base/.env" "$base/storage" "$base/public/.user.ini" "$nginx" "$supervisor" "$cron"; do
    [[ -e $path ]] || fail "Required path is missing: $path"
done
for path in "$base/current" "$base/releases" "$base/.ssh" "$installed" "$key" "$key.pub"; do
    [[ ! -e $path && ! -L $path ]] || fail "Path already exists; refusing to overwrite: $path"
done
grep -Fq 'root /srv/namaa-whatsapp/public;' "$nginx" || fail "Unexpected Nginx root."
if ! grep -Eq '/srv/namaa-whatsapp/artisan[[:space:]]+queue:work([[:space:]]|$)' "$supervisor"; then
    grep -Eq '(^|[[:space:]])artisan[[:space:]]+queue:work([[:space:]]|$)' "$supervisor" || fail "Unexpected Supervisor worker command."
    grep -Eq '^[[:space:]]*directory[[:space:]]*=[[:space:]]*/srv/namaa-whatsapp[[:space:]]*$' "$supervisor" || fail "Unexpected Supervisor directory."
fi
grep -Fq '/srv/namaa-whatsapp/artisan schedule:run' "$cron" || fail "Unexpected scheduler command."
nginx -t

revision=$(runuser -u namaa-deploy -- git -C "$base" rev-parse 'FETCH_HEAD^{commit}')
backup=$(mktemp -d /root/namaa-whatsapp-setup.XXXXXXXX)
cp -p "$nginx" "$backup/nginx"
cp -p "$supervisor" "$backup/supervisor"
cp -p "$cron" "$backup/cron"
runuser -u namaa-deploy -- git -C "$base" show "$revision:.github/deploy/deploy.sh" > "$backup/deploy.sh"
bash -n "$backup/deploy.sh"
install -o root -g root -m 0755 "$backup/deploy.sh" "$installed"

ssh-keygen -q -t ed25519 -N '' -C namaa-whatsapp-github-actions -f "$key"
install -d -o namaa-deploy -g namaa-deploy -m 0700 "$base/.ssh"
install -o namaa-deploy -g namaa-deploy -m 0600 /dev/null "$base/.ssh/authorized_keys"
printf 'restrict,command="/usr/local/sbin/namaa-whatsapp-deploy" ' >> "$base/.ssh/authorized_keys"
cat "$key.pub" >> "$base/.ssh/authorized_keys"
usermod -aG www-data -s /bin/bash namaa-deploy
install -d -o namaa-deploy -g namaa-deploy -m 0755 "$base/releases"
ln -s . "$base/current"

sed -i 's|root /srv/namaa-whatsapp/public;|root /srv/namaa-whatsapp/current/public;|' "$nginx"
sed -i -E 's|/srv/namaa-whatsapp/artisan([[:space:]]+queue:work)|/srv/namaa-whatsapp/current/artisan\1|; s|^([[:space:]]*directory[[:space:]]*=[[:space:]]*)/srv/namaa-whatsapp[[:space:]]*$|\1/srv/namaa-whatsapp/current|' "$supervisor"
sed -i 's|/srv/namaa-whatsapp/artisan schedule:run|/srv/namaa-whatsapp/current/artisan schedule:run|' "$cron"

nginx -t
systemctl reload nginx
supervisorctl reread
supervisorctl update namaa-whatsapp-worker
supervisorctl status namaa-whatsapp-worker

echo "Setup completed for commit $revision."
echo "Configuration backups: $backup"
echo "The GitHub deployment private key is in $key; do not share it in chat."

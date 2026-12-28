#!/usr/bin/env bash
# Installs or updates the BeamLink server on a Linux machine (Ubuntu or Debian).
#
#   tools/deploy-server.sh root@161.0.2.3                      reached by its IP address
#   tools/deploy-server.sh root@161.0.2.3 pos.example.co.zw    reached by a domain
#
# Signs in with your SSH key. Safe to run again: passwords and data stay.
set -euo pipefail

server=${1:?Usage: tools/deploy-server.sh root@address [domain]}
domain=${2:-${server#*@}}
[[ $domain =~ ^[A-Za-z0-9.-]+$ ]] || { echo "That is not an address or domain name: $domain" >&2; exit 1; }
cd "$(dirname "$0")/.."
[[ -f vendor/autoload.php && -d public/resources ]] || { echo "First run: composer install --no-dev && npm install && npm run build" >&2; exit 1; }

echo "1/3 Preparing the server"
ssh -o BatchMode=yes "$server" 'bash -se' <<'REMOTE'
export DEBIAN_FRONTEND=noninteractive
if ! docker compose version >/dev/null 2>&1; then
    . /etc/os-release
    apt-get update -q
    apt-get install -yq ca-certificates curl
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/$ID $VERSION_CODENAME stable" > /etc/apt/sources.list.d/docker.list
    apt-get update -q
    apt-get install -yq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
command -v rsync >/dev/null || apt-get install -yq rsync
mkdir -p /opt/beamlink/app /opt/beamlink/updates
chmod 700 /opt/beamlink
REMOTE

echo "2/3 Copying the program"
# Only what the server runs: no .env, uploads, logs or other local data.
rsync -rlptz --delete \
    --include='/app/***' --exclude='/public/uploads/print_jobs' --exclude='/public/uploads/*.*' --exclude='/public/uploads/item_pics/*.*' --include='/public/***' --include='/vendor/***' \
    --include='/writable/' --include='/writable/.htaccess' --include='/writable/index.html' --include='/writable/logs/' --include='/writable/cache/' --include='/writable/session/' \
    --include='/writable/uploads/' --include='/writable/uploads/importCustomers.csv' \
    --include='/spark' --include='/preload.php' --include='/LICENSE' --include='/composer.json' --include='/Dockerfile' --include='/.dockerignore' --include='/docker-compose.hq.yml' --include='/docker/' --include='/docker/server.Caddyfile' \
    --exclude='*' ./ "$server:/opt/beamlink/app/"

echo "3/3 Starting"
ssh -o BatchMode=yes "$server" "domain='$domain' bash -se" <<'REMOTE'
cd /opt/beamlink
umask 077
if [ ! -f hq.env ]; then
    secret() { openssl rand -hex "$1"; }
    printf 'HQ_DOMAIN=%s\nHQ_NAME=Head office\nADMIN_PASSWORD=%s\nDB_PASSWORD=%s\nDB_ROOT_PASSWORD=%s\nENCRYPTION_KEY=%s\n' \
        "$domain" "$(secret 10)" "$(secret 24)" "$(secret 24)" "$(secret 32)" > hq.env
fi
sed -i "s/^HQ_DOMAIN=.*/HQ_DOMAIN=$domain/; /^HQ_CERTIFICATE=/d" hq.env
grep -q '^UPDATES_DIR=' hq.env || echo UPDATES_DIR=/opt/beamlink/updates >> hq.env
[[ $domain =~ ^[0-9.]+$ ]] && echo HQ_CERTIFICATE=shortlived >> hq.env
if ! grep -q '^GATE_HASH=' hq.env; then
    gate=$(openssl rand -hex 10)
    hash=$(printf '%s\n' "$gate" | docker run --rm -i caddy:2-alpine caddy hash-password)
    printf "GATE_PASSWORD=%s\nGATE_HASH='%s'\n" "$gate" "$hash" >> hq.env
fi
umask 022
docker compose -f app/docker-compose.hq.yml --env-file hq.env up -d --build --remove-orphans
docker image prune -f >/dev/null
for _ in $(seq 60); do
    if curl -fsS -m 5 "https://$domain/api/sync/health" 2>/dev/null; then
        echo
        echo "Running at https://$domain. The browser first asks for user beamlink and GATE_PASSWORD, then sign in as admin with ADMIN_PASSWORD. Both are in /opt/beamlink/hq.env."
        exit 0
    fi
    sleep 3
done
docker compose -f app/docker-compose.hq.yml --env-file hq.env ps
docker compose -f app/docker-compose.hq.yml --env-file hq.env logs --tail 20 pos worker https
echo "It is not answering at https://$domain yet." >&2
exit 1
REMOTE

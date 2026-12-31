#!/usr/bin/env bash
# One command for every change: updates the online system, then offers the same
# version to all shop computers.
#
#   tools/release.sh root@beam-link.tech beam-link.tech
set -euo pipefail

server=${1:?Usage: tools/release.sh root@address domain}
domain=${2:?Usage: tools/release.sh root@address domain}
cd "$(dirname "$0")/.."
if [[ -n $(git status --porcelain) ]]; then
    echo "Commit your changes first, so that what runs in the shops is also on record." >&2
    exit 1
fi

folder=$(mktemp -d)
trap 'rm -rf "$folder"' EXIT
echo "Building $(git log -1 --format='%h %s')"
# Only what is committed, plus the built scripts and styles and the PHP
# libraries without the developer tools.
git archive HEAD | tar -x -C "$folder"
rm -f "$folder/.env.example"
rsync -a --exclude='/uploads' public/ "$folder/public/"
docker run --rm -v "$folder:/app" -w /app composer:2 install --no-dev --optimize-autoloader --ignore-platform-reqs --no-interaction --no-progress --quiet

"$folder/tools/deploy-server.sh" "$server" "$domain"
node tools/publish-update.mjs "$server" "$folder"

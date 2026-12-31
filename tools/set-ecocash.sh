#!/usr/bin/env bash
# Put the shop's EcoCash keys on the server, so the till can send payment
# prompts to customers' phones:  /opt/beamlink/set-ecocash.sh
# Asks for them here so they never pass through a chat, a file or GitHub.
set -euo pipefail
cd "${BEAMLINK_DIR:-/opt/beamlink}"
IFS= read -rp "EcoCash API username: " username
IFS= read -rsp "EcoCash API password (nothing shows while you type): " password; echo
IFS= read -rp "Merchant code: " code
IFS= read -rp "Merchant number (for example 771234567): " number
[[ $username =~ ^[A-Za-z0-9._@-]{3,}$ ]] || { echo "That username does not look right. Nothing was changed."; exit 1; }
[[ -n $password && $password != *[\'\"\\]* ]] || { echo "The password is empty or has a quote or backslash in it. Nothing was changed."; exit 1; }
[[ $code =~ ^[0-9]{4,10}$ ]] || { echo "The merchant code is only digits. Nothing was changed."; exit 1; }
[[ $number =~ ^[0-9]{9,12}$ ]] || { echo "The merchant number is only digits. Nothing was changed."; exit 1; }

# Ask about a payment that does not exist: it moves no money, and EcoCash only
# answers 401 or 403 when it refuses the username and password.
# They go in through a file only this script can read, not the process list.
status=$(curl -s -o /dev/null -w '%{http_code}' -m 30 -K <(printf 'user = "%s:%s"\n' "$username" "$password") \
    "https://payonline.ecocash.co.zw/ecocashGateway/payment/v1/263770000000/transactions/amount/CHECK$(date +%s)/") || true
case $status in
    401 | 403) echo "EcoCash refuses this username and password (answer $status). Nothing was changed."; exit 1 ;;
    000 | "") echo "EcoCash did not answer. Nothing was changed. Try again in a few minutes."; exit 1 ;;
esac
echo "EcoCash accepts the username and password."

umask 077
{
    grep -v '^ECOCASH_' hq.env
    printf "ECOCASH_USERNAME='%s'\nECOCASH_PASSWORD='%s'\nECOCASH_MERCHANT_CODE=%s\nECOCASH_MERCHANT_NUMBER=%s\n" "$username" "$password" "$code" "$number"
} > hq.env.new
mv hq.env.new hq.env
docker compose -f app/docker-compose.hq.yml --env-file hq.env up -d --no-deps pos worker
echo
echo "Done. Refresh the till, choose EcoCash, and try a small payment to your own phone."

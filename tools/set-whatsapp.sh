#!/usr/bin/env bash
# Put new WhatsApp keys on the server and switch the chatbot on:  /opt/beamlink/set-whatsapp.sh
# Asks for them here so they never pass through a chat, a file or GitHub.
set -euo pipefail
cd "${BEAMLINK_DIR:-/opt/beamlink}"
IFS= read -rp "Phone number ID (from WhatsApp > API setup): " number
IFS= read -rsp "Access token (nothing shows while you paste): " token; echo
IFS= read -rsp "App secret (App settings > Basic; nothing shows): " secret; echo
[[ $number =~ ^[0-9]{8,20}$ ]] || { echo "The phone number ID is only digits. Nothing was changed."; exit 1; }
[[ $token =~ ^[A-Za-z0-9]{50,}$ ]] || { echo "That is not a whole access token. Nothing was changed."; exit 1; }
[[ $secret =~ ^[a-f0-9]{32}$ ]] || { echo "The app secret has 32 letters and digits. Nothing was changed."; exit 1; }

# The token goes in through a file only this script can read, so it is not in the process list.
answer=$(curl -s -m 20 -K <(printf 'header = "Authorization: Bearer %s"\n' "$token") "https://graph.facebook.com/v21.0/$number?fields=display_phone_number,status") || true
if ! grep -q '"display_phone_number"' <<< "$answer"; then
    echo "WhatsApp does not accept these keys. Nothing was changed. It said:"
    echo "$answer"
    exit 1
fi
echo "WhatsApp knows this number: $answer"

verify=$(sed -n 's/^WHATSAPP_VERIFY_TOKEN=//p' hq.env)
verify=${verify:-$(openssl rand -hex 24)}
umask 077
{
    grep -v '^WHATSAPP_' hq.env
    printf 'WHATSAPP_ACCESS_TOKEN=%s\nWHATSAPP_PHONE_NUMBER_ID=%s\nWHATSAPP_APP_SECRET=%s\nWHATSAPP_VERIFY_TOKEN=%s\n' "$token" "$number" "$secret" "$verify"
} > hq.env.new
mv hq.env.new hq.env
docker compose -f app/docker-compose.hq.yml --env-file hq.env up -d --no-deps pos worker
echo
echo "Done. Now enter these two in the Meta app, under Configure Webhooks:"
echo "  Callback URL:  https://$(sed -n 's/^HQ_DOMAIN=//p' hq.env)/webhook/whatsapp"
echo "  Verify token:  $verify"
echo "Then subscribe to: messages"

#!/usr/bin/env sh
# Creates the app-secrets inputs for an overlay: overlays/<name>/secrets/ (git-ignored).
#   deploy/k8s/scripts/generate-secrets.sh local
# Existing files are kept, so rerunning never rotates credentials of a running cluster.
set -eu
overlay=${1:?usage: generate-secrets.sh <overlay>}
dir="$(cd "$(dirname "$0")/.." && pwd)/overlays/$overlay/secrets"
mkdir -p "$dir"
chmod 700 "$dir"

if [ ! -f "$dir/app.env" ]; then
  umask 077
  cat > "$dir/app.env" <<ENV
APP_KEY=base64:$(openssl rand -base64 32)
DB_PASSWORD=$(openssl rand -hex 24)
REDIS_PASSWORD=$(openssl rand -hex 24)
REVERB_APP_SECRET=$(openssl rand -hex 32)
MAIL_PASSWORD=
# Fill in: exchangerate-api.com key, Stripe secret key and webhook signing secret
EXCHANGE_RATE_API_KEY=
STRIPE_SECRET=
STRIPE_WEBHOOK_SECRET=
ENV
  echo "wrote $dir/app.env"
fi

# Passport signs access tokens with this pair: every API replica must share it, or a token
# issued by one pod is rejected by the next
if [ ! -f "$dir/passport-private.key" ]; then
  umask 077
  openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out "$dir/passport-private.key" 2>/dev/null
  openssl rsa -in "$dir/passport-private.key" -pubout -out "$dir/passport-public.key" 2>/dev/null
  echo "wrote $dir/passport-{private,public}.key"
fi

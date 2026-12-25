#!/bin/sh
# Writes the secrets docker-compose.yml needs into .env. Safe to run again: only
# what is missing is filled in, plus the S3 key that used to ship with localkit
# and is therefore public.
set -eu

env_file="${1:-$(dirname "$0")/../.env}"
public_key=GKe1fd06e4975f7148c6f4359fa9d50163

touch "$env_file"
# A last line without a newline would swallow the first variable added.
[ -z "$(tail -c 1 "$env_file")" ] || echo >> "$env_file"

value() {
    sed -n "s/^$1=//p" "$env_file" | tail -n 1
}

put() {
    tmp="$(mktemp)"
    grep -v "^$1=" "$env_file" > "$tmp" || true
    echo "$1=$2" >> "$tmp"
    # Not mv, which would replace the file's owner and permissions.
    cat "$tmp" > "$env_file"
    rm -f "$tmp"
    echo "Generated $1"
}

rotated=
if [ "$(value LOCALKIT_S3_KEY)" = "$public_key" ]; then
    rotated=1
fi

# Always as a pair: Garage refuses to start with a new secret for a known key.
if [ -n "$rotated" ] || [ -z "$(value LOCALKIT_S3_KEY)" ] || [ -z "$(value LOCALKIT_S3_SECRET)" ]; then
    put LOCALKIT_S3_KEY "GK$(openssl rand -hex 16)"
    put LOCALKIT_S3_SECRET "$(openssl rand -hex 32)"
fi

for name in GARAGE_RPC_SECRET GARAGE_ADMIN_TOKEN GARAGE_METRICS_TOKEN; do
    [ -n "$(value "$name")" ] || put "$name" "$(openssl rand -hex 32)"
done

if [ -n "$rotated" ]; then
    echo "The old S3 key stays valid until you delete it. After 'docker compose up -d' run:"
    echo "  docker exec garage /garage key delete --yes $public_key"
fi

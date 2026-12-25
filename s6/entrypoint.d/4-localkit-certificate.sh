#!/bin/sh
# Every installation gets its own self-signed certificate on first start. It is
# kept in storage/, so browsers have to accept it only once. The base image's
# 5-generate-ssl.sh would make one for "localhost" that expires after a year.
if [ ! -f "$SSL_CERTIFICATE_FILE" ] && [ ! -f "$SSL_PRIVATE_KEY_FILE" ]; then
    echo "Localkit: generating a self-signed certificate"
    mkdir -p "$(dirname "$SSL_CERTIFICATE_FILE")" "$(dirname "$SSL_PRIVATE_KEY_FILE")"
    (umask 077 && openssl req -x509 -nodes -newkey rsa:2048 -days 3650 \
        -subj "/CN=api-eu.petkt.com" \
        -keyout "$SSL_PRIVATE_KEY_FILE" -out "$SSL_CERTIFICATE_FILE" 2>/dev/null)
fi

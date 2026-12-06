#!/bin/sh
set -eu

TLS_DIR="${HOME}/.local/share/oe-health-summary/tls"
CAROOT="$(mkcert -CAROOT)"
CERT="${TLS_DIR}/openemr.test.pem"
KEY="${TLS_DIR}/openemr.test-key.pem"
CA="${CAROOT}/rootCA.pem"

for command in mkcert docker openssl getent; do
    command -v "$command" >/dev/null 2>&1 || { echo "Missing required command: $command" >&2; exit 1; }
done
[ -r "$CERT" ] || { echo "Certificate not readable: $CERT" >&2; exit 1; }
[ -r "$KEY" ] || { echo "Private key not readable: $KEY" >&2; exit 1; }
[ -r "$CA" ] || { echo "mkcert root CA not readable: $CA" >&2; exit 1; }
getent hosts openemr.test | grep -Eq '(^|[[:space:]])127\.0\.0\.1([[:space:]]|$)' || {
    echo "Add 127.0.0.1 openemr.test to your hosts file, then rerun." >&2
    exit 1
}
openssl x509 -in "$CERT" -noout -checkhost openemr.test >/dev/null || {
    echo "Certificate SAN does not cover openemr.test: $CERT" >&2
    exit 1
}
docker network inspect development-easy_default >/dev/null 2>&1 || {
    echo "Required Docker network development-easy_default is unavailable." >&2
    exit 1
}

cat <<INFO
Local TLS prerequisites verified (no packages, host files, or trust stores changed).
Certificate: $CERT
Private key: $KEY (contents not displayed)
mkcert CA: $CA
Export these for Compose in this shell:
  export OE_HEALTHSUMMARY_TLS_DIR='$TLS_DIR'
  export MKCERT_CAROOT='$CAROOT'
INFO

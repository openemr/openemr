#!/bin/sh
# Install the OpenEMR OpenPGP native messaging host for the current Linux user.
set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)"
HOST_SRC="${ROOT}/host/openpgp_native_host.py"
INSTALL_DIR="${HOME}/.local/lib/openemr-openpgp"
mkdir -p "${INSTALL_DIR}"
cp "${HOST_SRC}" "${INSTALL_DIR}/openpgp_native_host.py"
chmod 755 "${INSTALL_DIR}/openpgp_native_host.py"

CHROME_DIR="${HOME}/.config/google-chrome/NativeMessagingHosts"
CHROMIUM_DIR="${HOME}/.config/chromium/NativeMessagingHosts"
FIREFOX_DIR="${HOME}/.mozilla/native-messaging-hosts"
mkdir -p "${CHROME_DIR}" "${CHROMIUM_DIR}" "${FIREFOX_DIR}"

write_manifest() {
    dest="${1}"
    cat > "${dest}" <<EOF
{
  "name": "org.openemr.openpgp",
  "description": "OpenEMR OpenPGP card native messaging host",
  "path": "${INSTALL_DIR}/openpgp_native_host.py",
  "type": "stdio",
  "allowed_origins": [
    "chrome-extension://oeopenpgpsmartcardaaaaaaaaaaaaaaa/"
  ],
  "allowed_extensions": [
    "openpgp-smartcard@openemr.local"
  ]
}
EOF
}

write_manifest "${CHROME_DIR}/org.openemr.openpgp.json"
write_manifest "${CHROMIUM_DIR}/org.openemr.openpgp.json"
write_manifest "${FIREFOX_DIR}/org.openemr.openpgp.json"

echo "Installed native messaging host to ${INSTALL_DIR}"
echo "Load companion/extension/chromium or companion/extension/firefox in the browser."
echo "GnuPG must see the card (gpg --card-status) and pinentry must be configured."

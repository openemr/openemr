# OpenPGP smart card companion

The browser cannot talk to a Nitrokey or OpenPGP card. This companion is a
native-messaging host plus a small browser extension.

The host performs exactly four operations:

1. Sign a challenge or payload with the card
2. Decrypt with the card
3. Report whether a card is present
4. Certify another key

PIN entry goes through the card or pinentry. The PIN never reaches OpenEMR.

## Linux install (one machine)

1. Install GnuPG, pcscd, and pinentry. Confirm `gpg --card-status` sees the card.
2. From this directory run `sh install-linux.sh`.
3. Load the unpacked extension:
   - Chromium: `companion/extension/chromium`
   - Firefox: `companion/extension/firefox`
4. After installing the Chromium extension, put its real extension id into the
   native-messaging manifest `allowed_origins` entry if it differs from the
   placeholder.

macOS and Windows manifests are in `companion/host/`.

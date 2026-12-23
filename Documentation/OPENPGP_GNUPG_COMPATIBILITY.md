# OpenPGP: GnuPG Compatibility and Four-Word Password Fallback

Administrator guide for the optional `oe-module-openpgp` module. It covers how
transfer packages interoperate with GnuPG and other OpenPGP clients, and how the
fixed four-word password fallback works when a recipient has no verified public
key.

Module install, settings table, word-list licensing, and upstream core event PRs
live in
[`interface/modules/custom_modules/oe-module-openpgp/README.md`](../interface/modules/custom_modules/oe-module-openpgp/README.md).
This document focuses on compatibility and the password fallback only.

## Requirements

- GnuPG `gpg` **2.2+** on the OpenEMR server for transfer packages and signature
  verification. PECL `gnupg` alone is not enough for transfer.
- A site signing key registered in the module key registry.
- For password-protected export: `openpgp_transfer_enabled` and
  `openpgp_password_fallback` both on, plus at least one **reviewed** passphrase
  language (see [When the password fallback is available](#when-the-password-fallback-is-available)).

## GnuPG / OpenPGP client compatibility

Packages are standard armored OpenPGP messages (`.pgp`). Recipients can open them
with plain `gpg`, Thunderbird OpenPGP, Sequoia (`sq`), RNP, and other clients that
understand the chosen cipher and S2K mode.

### Recipient public-key packages

When the recipient has a verified public key:

- OpenEMR **signs** with the site key, then **encrypts** to the recipient.
- Encryption uses `--throw-keyids` so the ciphertext does not advertise which
  key IDs were used (inspect with `gpg --list-packets`).
- Output is ASCII-armored for email and USB copy.

Decrypt (recipient has their secret key):

```bash
gpg --decrypt oe-transfer-….pgp > package.zip
unzip -l package.zip
```

In Thunderbird, open the `.pgp` attachment with OpenPGP and decrypt with the
recipient secret key. The archive contains `manifest.json` and files under
`docs/`. Filenames and email subjects never include patient name, DOB, or ID.
Operator-typed email bodies are sent as entered and may contain patient
identifiers.

### Password packages (symmetric)

When using the four-word password fallback:

- OpenEMR **signs** an inner archive with the site key, then wraps it in a
  **symmetric** OpenPGP layer using the generated passphrase.
- The recipient needs only the passphrase to unwrap the outer layer. Verifying
  the inner signature needs the site public key (optional for reading the
  files).

Decrypt:

```bash
gpg --decrypt oe-transfer-….pgp > package.signed.gpg
gpg --decrypt package.signed.gpg > package.zip
unzip -l package.zip
```

The first decrypt unwraps the symmetric layer and writes the signed OpenPGP
message. The second decrypt verifies or extracts that signature and writes the
ZIP archive. Enter the four-word passphrase exactly as shown at export time (see
[Unicode NFC](#unicode-nfc-and-external-gpg)).

### Default crypto profile (maximum interoperability)

By default (`openpgp_symmetric_aead_gnupg24` **off**), password packages use:

| Parameter | Value |
|---|---|
| Cipher | AES-256 |
| S2K mode | 3 (iterated + salted) |
| S2K digest | SHA-512 |
| S2K count | 65011712 (GnuPG maximum) |
| AEAD | off |

This profile is intended to open in ordinary GnuPG 2.2+, Thunderbird, Sequoia,
and RNP. Leave the AEAD setting off unless every intended recipient is known to
use GnuPG **2.4+** with AEAD support.

### Optional AEAD (GnuPG 2.4+)

When `openpgp_symmetric_aead_gnupg24` is **on** and the **server** `gpg` is
GnuPG >= 2.4 with AEAD in `--dump-options`, password packages may be built
with:

- `--force-aead`
- `--aead-algo OCB`
- `--cipher-algo AES256`
- `--s2k-digest-algo SHA512`

The GnuPG CLI cannot request Argon2 S2K. `--aead-algo` is deprecated since
GnuPG 2.3.9 and does not change the S2K mode; listed packets remain
iterated-salted (`s2k 3`). Older clients that cannot decrypt AEAD messages will
fail. Prefer the default interoperable profile for mixed or unknown recipient
tooling.

### What the server needs for each operation

| Operation | Backend |
|---|---|
| Sign | PECL `gnupg` preferred; else `gpg` |
| Verify | `gpg` binary required |
| Transfer export / import | `gpg` binary required |

Each invocation uses an isolated temporary `GNUPGHOME`; site and recipient keys
are not written into a shared host GnuPG home.

## Four-word password fallback

The password fallback is for secure USB or email transfer when the recipient
does **not** have a verified OpenPGP public key in the registry. It is **off by
default** and never substitutes a shorter or longer passphrase.

### When the password fallback is available

All of the following must be true:

1. `openpgp_transfer_enabled` is on.
2. `openpgp_password_fallback` is on.
3. At least one language in `wordlists/` has `status: reviewed` and a shipped
   list with **>= 5793** words.
4. A site signing key is present.

Candidate word lists are never selectable in Administration settings, even if
they already have enough words. Until a language is reviewed, the transfer UI
reports that password-protected export is unavailable.

### Passphrase format

- Always exactly **four** lowercase words joined by hyphens:
  `word1-word2-word3-word4`.
- There is no five-word mode and no shorter emergency format.
- Words are drawn with `random_int()` from the selected reviewed list.
- Minimum list size 5793 words gives about **50.01 bits** of entropy
  (`log2(5793^4)`).
- Passphrase language (`openpgp_passphrase_language`) is independent of the
  OpenEMR UI language.

### Lifecycle (shown once, never stored)

1. Clinician or admin exports a password-protected package from the secure
   transfer UI.
2. OpenEMR generates the four-word passphrase and displays it **once** (large
   monospace, typically one word per line).
3. The user copies the passphrase through an out-of-band channel (phone, separate
   message, in person).
4. The package file is downloaded separately.
5. The passphrase is **not** written to the database, audit tables, or
   application logs. Transfer audit rows for password packages record a null
   counterparty key fingerprint.

If the user leaves the page without copying the passphrase, a new export is
required. There is no server-side recovery of the passphrase.

### Unicode NFC and external gpg

OpenEMR NFC-normalizes typed passphrases before calling `gpg`. Plain `gpg` on a
recipient machine does **not**. If a keyboard or IME emits NFD combining
characters, decryption outside OpenEMR will fail unless the user pastes an NFC
passphrase or composes to NFC.

### Conveying the passphrase safely

- Treat the four-word string like any other secret: send it on a **different**
  channel from the `.pgp` file (for example email the package, phone the words).
- Do not put the passphrase in the same email body or USB folder as the package
  if that channel is untrusted.
- Near-miss passphrases fail decryption; there is no fuzzy match.

## Security caveats

- **~50-bit Diceware** is intentional for human transcription. It is not a
  substitute for a long random password or for recipient public-key encryption
  when a verified key exists. Prefer public-key packages when possible.
- **Fail-open** applies to core workflows (document store, e-sign): a throwing
  OpenPGP listener must not undo those. **Fail-closed** applies only inside
  opted-in module features (for example blocking plaintext email when that
  setting is on).
- Turning on AEAD **breaks** recipients on GnuPG < 2.4 and many non-GnuPG
  clients.
- Word-list review is a human gate: shipping a large candidate file does not
  enable the fallback until `status: reviewed` is set.

## Quick verification checklist

Recipient-key package:

```bash
gpg --list-packets oe-transfer-….pgp
# Expect encryption without advertising real recipient key IDs (--throw-keyids).
gpg --decrypt oe-transfer-….pgp > package.zip
unzip -l package.zip
```

Password package (default S2K profile):

```bash
gpg --list-packets oe-transfer-….pgp
gpg --decrypt oe-transfer-….pgp > package.signed.gpg
# Enter the four NFC words exactly as shown at export.
gpg --decrypt package.signed.gpg > package.zip
unzip -l package.zip
```

Confirm AEAD is off in packets when `openpgp_symmetric_aead_gnupg24` is off, if
you are debugging interoperability with older clients.

## Related paths

| Path | Role |
|---|---|
| `interface/modules/custom_modules/oe-module-openpgp/README.md` | Module overview, settings, word-list status |
| `…/src/Crypto/S2kCapability.php` | S2K / AEAD policy and gpg flags |
| `…/src/Crypto/GpgPackageCryptor.php` | Sign-then-encrypt / sign-then-symmetric packages |
| `…/src/Passphrase/WordList.php` | Four-word / 5793-word entropy rules |
| `…/src/Passphrase/PassphraseGenerator.php` | Passphrase generation |
| `…/wordlists/` | Language lists, status files, build pipeline |
| Feature request | https://github.com/openemr/openemr/issues/15775 |

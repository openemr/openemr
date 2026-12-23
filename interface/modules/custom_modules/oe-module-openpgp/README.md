# oe-module-openpgp

Optional OpenPGP signing, verification, and encrypted transfer for OpenEMR.

Administrator guide for GnuPG client compatibility and the four-word password
fallback:
[`Documentation/OPENPGP_GNUPG_COMPATIBILITY.md`](../../../../Documentation/OPENPGP_GNUPG_COMPATIBILITY.md).

Every feature is controlled by its own global setting and is **off by default**.
With the module installed and every setting off, core document storage, integrity
checks, e-sign, and document email behave exactly as without the module (no
listeners registered). Fail-open applies to existing workflows: a throwing
listener never undoes a stored document or a successful e-sign. Fail-closed
applies only inside opted-in features (for example blocking plaintext email when
that setting is on).

## Requirements

- **GnuPG `gpg` 2.2+** and/or **PECL `gnupg`**. Detection is at runtime
  (`CryptoBackendDetector`): features that need crypto refuse to enable when
  neither backend is available.
- Core event commits / upstream PRs listed under [Upstream core PRs](#upstream-core-prs).
  Without those events, listeners have nothing to subscribe to.

## Settings

| Global | Default | Purpose | Depends on |
|---|---|---|---|
| `openpgp_sign_documents` | off | Sign new documents with the site key after persist | crypto backend; site signing key |
| `openpgp_esign_enabled` | off | Offer an OpenPGP checkbox on the e-sign dialog | crypto backend; `ESignFormRenderEvent` |
| `openpgp_show_verification` | off | Show OpenPGP verification status / control | crypto backend |
| `openpgp_transfer_enabled` | off | Secure USB/email transfer UI at `public/transfer.php` (404 when off) | crypto backend |
| `openpgp_email_encrypt` | off | Encrypt ordinary document email when the recipient has a verified key | crypto backend; verified recipient key |
| `openpgp_block_plain_email` | off | Refuse plaintext document email when there is no verified key | **requires** `openpgp_email_encrypt` on |
| `openpgp_password_fallback` | off | Allow password-protected transfer packages using a fixed **four-word** passphrase (never five words) | `openpgp_transfer_enabled`; a **reviewed** passphrase language |
| `openpgp_unsigned_is_failure` | off | Treat unsigned documents as verification failure | verification UI |
| `openpgp_key_mode` | `server` | Key custody mode (`server` only for now; `browser` / `hybrid` deferred) | — |
| `openpgp_symmetric_aead_gnupg24` | off | Prefer AEAD for password packages when GnuPG >= 2.4 | password fallback |
| `openpgp_passphrase_language` | `en-US` | Diceware language for the four-word password fallback | only **reviewed** lists with >= 5793 words |
| `openpgp_card_login` | off | Extra OpenPGP card step after password/MFA login | per-user flag; companion |
| `openpgp_webauthn` | off | FIDO2 / WebAuthn may satisfy the post-login step | per-user flag |
| `openpgp_card_lock` | off | End the session if the card is removed or heartbeat is missing | `openpgp_card_lock_heartbeat` |
| `openpgp_card_lock_heartbeat` | `30` | Heartbeat timeout in seconds | card lock on |
| `openpgp_sensitive_notes` | off | Encrypted per-patient sensitive notes | escrow key fingerprint |
| `openpgp_escrow_key` | empty | Institutional escrow key fingerprint | key registry |
| `openpgp_audit_chain` | off | Hash-chain module audit entries | site signing key to sign the head |
| `openpgp_wot_enabled` | off | Web of Trust may narrow patient access | never grants beyond RBAC |
| `openpgp_wot_max_hops` | `2` | Maximum certification hops from a trust anchor | WoT on |
| `openpgp_webauthn_rp_id` | empty | WebAuthn RP ID (hostname) | WebAuthn on |

### Password fallback (four-word passphrases)

When `openpgp_transfer_enabled` and `openpgp_password_fallback` are both on, and
at least one passphrase language is **reviewed** with >= 5793 words, the transfer
UI can export a symmetrically encrypted package. The passphrase is always
exactly **four words** from that list (Diceware-style). There is no five-word
mode and no shorter fallback. The setting stays off by default; candidate word
lists are never offered in settings.

## Opening a package without OpenEMR

Packages are standard OpenPGP messages (`gpg --throw-keyids` for recipient-key
packages so key IDs are not leaked).

**Recipient public-key package (Thunderbird / plain gpg):**

```bash
gpg --decrypt oe-transfer-….pgp > package.zip
unzip -l package.zip
```

In Thunderbird, open the `.pgp` attachment with OpenPGP; decrypt with your secret
key. The archive contains `manifest.json` and files under `docs/`. Filenames and
email subjects never include patient name, DOB or ID. Operator-typed email bodies
are sent as entered and may contain patient identifiers.

**Password package** (four-word password fallback):

```bash
gpg --decrypt oe-transfer-….pgp > package.signed.gpg
gpg --decrypt package.signed.gpg > package.zip
unzip -l package.zip
```

The first decrypt unwraps the symmetric layer. The second decrypt unwraps the
inner signature and writes the ZIP archive. Type the **four-word** passphrase
**exactly**, in Unicode NFC (words separated as shown when the package was
created). This module NFC-normalizes typed passphrases before calling gpg; plain
`gpg` does not. If your keyboard or IME emits NFD combining characters, compose
to NFC or paste an NFC passphrase, or decryption will fail.

## Word lists

Passphrase language is independent of the OpenEMR UI language. Settings offer a
language only when `wordlists/<code>.status` is `reviewed` and the list has at
least 5793 words (fixed four-word entropy). Candidate lists are never selectable.

How a language becomes reviewed: a human native (or designated) reviewer marks
`status: reviewed` with reviewer name and date after a full pass. Until then the
status stays `candidate` or `not offered`.

| Language | Source | Licence | Status |
|---|---|---|---|
| en-US | Princeton WordNet 3.1 noun lemmas + FrequencyWords | Princeton WordNet; CC BY-SA 4.0 | candidate |
| nb | Norsk ordbank bokmål 2005 + FrequencyWords | CC BY 4.0; CC BY-SA 4.0 | candidate |
| ru | Zalilex + FrequencyWords | CC BY-SA 4.0 | candidate (frozen; notes in `ru.review-notes.txt`) |
| en-IN, sq, ar, hy, id, zh-Hans, zh-Hant, cs, da, nl, fi, fr-CA, fr-FR, de, el, he, hi, it, ja, mr, fa, pl, pt-BR, pt-PT, ro, es-419, es-ES, sv, ta, tr, uk, vi | pipeline scaffold only | — | **not offered** (no allowlisted lemma corpus wired yet) |

Attribution (CC BY / CC BY-SA): see `wordlists/SOURCES.txt`. WordNet licence:
https://wordnet.princeton.edu/license-and-commercial-use. FrequencyWords:
https://creativecommons.org/licenses/by-sa/4.0/. Norsk ordbank: CC BY 4.0.
Zalilex: CC BY-SA 4.0.

Build: `python3 wordlists/pipeline/build.py --lang <code>` (outputs
`<code>.candidate.txt` only).

## Tables

`openpgp_keys`, `openpgp_signatures`, `openpgp_transfers` — see `sql/install.sql`.

Uninstall does **not** drop these tables (audit records). To purge deliberately,
run `sql/purge-audit-tables.sql` after confirmation.

## Upstream core PRs

| # | Commit / branch | Status |
|---|---|---|
| overview | feature request | https://github.com/openemr/openemr/issues/15775 |
| 1 | `fix(documents): email Document::get_data via addStringAttachment` (`upstream-email-attachment`) | draft https://github.com/openemr/openemr/pull/15776 |
| 2 | `feat(documents): dispatch PatientDocumentCreatedEvent` (+ `FailOpenEventDispatch`) (`upstream-doc-created`) | draft https://github.com/openemr/openemr/pull/15777 |
| 3 | `ESignSignedEvent` | waits for #2 |
| 4 | `DocumentIntegrityCheckEvent` | waits for #2 |
| 5 | `ESignVerifyEvent` | waits for #2 |
| 6 | `PatientDocumentBeforeEmailEvent` | waits for #2 |
| 7 | `PatientDocumentEvent::ACTIONS_RENDER_ANCHOR` | waits for #2 |
| 8 | `ESignFormRenderEvent` | waits for #2 |

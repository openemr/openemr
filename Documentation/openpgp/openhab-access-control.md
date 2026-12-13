# Suggestions: openHAB-based physical access control

Design notes for an optional physical access path (doors, medication cabinets)
driven by OpenEMR ACL and OpenPGP card authentication, with openHAB used only as
an actuator. These are suggestions only; no core code changes are proposed here.

Related: the document and e-sign event work tracked in
[#15775](https://github.com/openemr/openemr/issues/15775). That issue covers
documents and e-sign only. Dispense / unlock gating would need a separate hook
(see below) and would live primarily in `oe-module-openpgp`, not in core.

## 1. Role split

OpenEMR makes every access decision. It evaluates ACL and verifies an OpenPGP
signature (or card authentication challenge) before anything is unlocked.

openHAB is only an actuator for locks and cabinets. It receives an unlock
command after OpenEMR has already decided; it never decides who may open what.

## 2. Hook needed

A prescription-signed / before-dispense event is required so a module can gate
physical unlock on a verified signature and ACL check. That event should be
proposed separately. It is not part of #15775, which covers documents and
e-sign only.

## 3. Failure direction

Events introduced for #15775 stay fail-open: a broken or missing listener must
not block storing a document or completing an e-signature.

The dispensing gate in `oe-module-openpgp` is fail-closed. Any of the following
means no unlock:

- bad or missing OpenPGP signature
- failed ACL check
- unreachable openHAB (or failed unlock command)

## 4. openHAB hardening

Suggestions for a clinical deployment:

- Dedicated openHAB instance for clinical hardware (not shared with home
  automation or other tenants)
- Implicit user role disabled
- One service account and API token used only by OpenEMR
- Isolated VLAN for lock/cabinet controllers
- Reverse proxy in front of openHAB with mutual TLS (mTLS)

## 5. Door / cabinet authentication flow

1. The reader sends a random nonce to the OpenPGP card.
2. The card signs the nonce with its authentication key.
3. The module verifies the signature against the user's public key stored in
   OpenEMR.
4. On success, OpenEMR checks ACL for the requested door or cabinet, then
   (and only then) commands openHAB to unlock.

## 6. Hardware candidates

These are example devices only; site choice depends on local procurement and
compliance:

| Role | Candidates |
| --- | --- |
| OpenPGP cards / tokens | YubiKey 5 NFC, Nitrokey 3 NFC, SmartPGP on dual-interface JCOP cards |
| Readers | ACS ACR1252U; PIN-pad readers where PIN entry at the door is required |
| Actuation | Raspberry Pi (or similar) with relay and a fail-secure lock |

Fail-secure locks remain locked on power or control loss, which matches the
fail-closed policy in section 3.

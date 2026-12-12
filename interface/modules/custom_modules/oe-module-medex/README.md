# MedEx Onboarding Module

Included with OpenEMR so practices can connect to MedEx after MedEx was moved out of OpenEMR core
into its own module.

## What it does

1. **Connect.** Signs in to an existing MedEx account or creates one. A practice that used MedEx
   before upgrading OpenEMR is already connected: the account id and key earlier releases saved in
   `medex_prefs` are reused.
2. **Directory.** Sends provider names/NPIs and facility names/addresses so the practice can choose
   which providers and offices use MedEx. No patient data is sent.
3. **Onboarding.** Shows MedEx's hosted setup: practice details, services and providers, agreements
   and activation.
4. **Install.** When MedEx releases the module to the practice, downloads it, verifies the SHA-256 and
   MedEx's Ed25519 release signature, and installs it in place of this module.

All traffic is outbound HTTPS to MedEx; MedEx never calls into OpenEMR. Administrators only (`admin/super`).

## Requirements

- **Network access to MedEx's servers** (`https://api.hipaabank.net`) is required. Connecting,
  onboarding, entitlement checks, roster sync and the signed download all happen online in real
  time; there is no offline mode. Unreachable servers produce an explicit error, not a silent
  success.
- OpenEMR 8.6 or later (the release that no longer ships MedEx in core).

## What it does not include

MedEx services themselves, or any MedEx credentials or secrets. The installed MedEx module is
licensed by MedEx under its own terms, which the practice accepts during onboarding.

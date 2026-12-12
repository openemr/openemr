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

- **OpenEMR 8.6 or later.** That is the release line where MedEx left core. On older versions the
  module page says so and changes nothing: a current MedEx customer keeps the working MedEx they
  have. This is gate 1 of onboarding.
- **Network access to MedEx's servers** (`https://api.hipaabank.net`) is required. Connecting,
  onboarding, entitlement checks, roster sync and the signed download all happen online in real
  time; there is no offline mode. Unreachable servers produce an explicit error, not a silent
  success.

## Installing when the module is not bundled

A packaged OpenEMR ships this module in `interface/modules/custom_modules/oe-module-medex`. If
yours does not (source checkouts, upgrades), install it by hand:

1. Copy the `oe-module-medex` folder into `interface/modules/custom_modules/`.
2. Log in as an administrator and open **Modules > Manage Modules**. The module is listed on load.
3. **Install** it (creates only the tables MedEx reuses, if missing) and **Enable** it.
4. Open **Modules > MedEx Onboarding** (or the gear icon).

Nothing is changed in OpenEMR or in the MedEx account until you connect and submit the onboarding
forms. Sending the provider/facility directory is a separate button, not an automatic step.

### Try it on a shadow server first

If you are a current MedEx customer, run this on a copy ("shadow server") of your OpenEMR database
before touching the live system. Connecting on a shadow server lets you walk the whole onboarding
flow without changing the MedEx setup your practice uses today; only the real instance should send
its directory or install the full module.

## What it does not include

MedEx services themselves, or any MedEx credentials or secrets. The installed MedEx module is
licensed by MedEx under its own terms, which the practice accepts during onboarding.

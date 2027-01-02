# FHIR API write audit ledger

OpenEMR records successful FHIR creates and updates made with OAuth2 access
tokens in the `api_write_audit` table. Local API calls and unsuccessful writes
are not recorded there. When API request logging is enabled, the ledger row
is linked from its corresponding `api_log` entry.

Patient-app writes are not included in this chart-write ledger. Those
submissions go through the patient review queue and are held for staff review,
not written directly to the chart, so the chart-write ledger does not record
them.

The ledger records the client, user and patient when available, resource type
and UUID, action, authorized scope, access-token identifier, and timestamp.
Administrators can choose the snapshot level under **Globals > Logging**:

- **Minimal Logging** (default) records the audit row without resource
  snapshots.
- **Full Logging** also stores the FHIR resource before an update and after a
  create or update. These snapshots may contain PHI; enable this level only
  when needed and apply the site's audit-data access and retention policies.
  The after snapshot is read back from the saved resource, never copied from
  the request body. If that readback is unavailable, the snapshot is left
  empty and the failure is logged.

Audit-row inserts bypass SQL query logging so token identifiers and resource
snapshots are not copied into query logs. Non-Task resource writes and their
audit rows share an outer transaction. Task writes manage their own
transactions; if recording their audit row fails after the Task is committed,
the failure is logged and the successful write response is preserved.

The current ledger is the storage foundation for API write auditing. A
dedicated administration report and app-aware FHIR Provenance are not included
in this change.

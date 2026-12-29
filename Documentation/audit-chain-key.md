# Audit chain key

OpenEMR links audit log rows into a chain with an HMAC. The key for that
HMAC is kept outside the database, in

    sites/<site>/documents/logs_and_misc/audit-chain.key

Installation and the database upgrade create the key and store a signed
starting anchor in the `log_chain_anchor` table. The Audit Log Tamper
Report uses the key to check the chain and the anchor.

## Back up the key

A database backup does not include the key. Back up `audit-chain.key`
together with the database, and keep the copy somewhere the database
administrators cannot read if the chain is meant to protect against them.
Keep the file readable only by the web server user (mode `0600`).

When several web servers share one database, they must all have the same
key file.

## When the key is missing

If the key is missing or unreadable, for example after restoring a
database without its `sites/` directory, OpenEMR keeps writing audit rows
with a checksum but no chain link. The error log says the audit chain key
is unavailable, and the tamper report says chained rows were not checked.
OpenEMR does not create a replacement key for a log that is already
chained, because a new key cannot verify the existing links.

To recover:

1. Restore `audit-chain.key` from the backup to the path above.
2. Give the file to the web server user and set mode `0600`.
3. Run the Audit Log Tamper Report.

New audit rows are chained again from then on. Rows written while the key
was missing stay unchained, and the report counts them.

If no copy of the key exists, the existing chain cannot be verified and
new rows continue to be stored without a chain link. Keep a copy of the
`log`, `log_comment_encrypt`, `api_log`, `log_chain_link`, and
`log_chain_anchor` tables as
evidence before changing anything.

## When the anchor is missing or invalid

The tamper report shows this when the `log_chain_anchor` row was deleted
or changed, or when the newest chained rows were deleted. While the anchor
is missing or its signature is invalid, OpenEMR stores new rows without a
chain link and does not repair the anchor, so the evidence stays in place.
Investigate who had write access to the database, and compare with a
backup.

Someone who saved a copy of an earlier anchor can put that copy back and
delete the rows after it. Detecting that needs a record of the anchor kept
outside the database.

## Rows written while the chain is busy

An audit write waits up to one second for the chain. If the chain is still
busy, the row is stored with its own keyed seal, and the next chained write
links it into the chain. Until then the report counts these rows.

That link is appended to the `log_chain_link` table. OpenEMR never
updates or deletes a stored row in `log`, `log_comment_encrypt`, `api_log`,
or `log_chain_link`. A database account limited to audit writes needs
`SELECT` and `INSERT` on `log_chain_link`, and no `UPDATE` on any of
those four tables. Only `log_chain_anchor` is updated.

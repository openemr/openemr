# Audit chain key

OpenEMR links audit log rows into a chain with an HMAC. The key for that
HMAC is kept outside the database, in

    sites/<site>/documents/logs_and_misc/audit-chain.key

Installation and the database upgrade create the key and store a signed
starting anchor in the `log_chain_anchor` table. The Audit Log Tamper
Report uses the key to check the chain and the anchor.

## Back up the key

A database backup does not include the key. Back up `audit-chain.key`,
and every `audit-chain.<fingerprint>.key` file beside it, together with
the database, and keep the copy somewhere the database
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

1. Restore `audit-chain.key` from the backup to the path above. Restore
   every `audit-chain.<fingerprint>.key` file from that backup beside it,
   so rows from before a restart or rotation can be checked.
2. Give each restored file to the web server user and set mode `0600`.
3. Run the Audit Log Tamper Report. Its dates start as today, so set them
   to cover the whole time the key was missing.

New audit rows are chained again from then on. A process that is already
running looks for the key again on its next audit write, so it does not
need a restart. Rows written while the key was missing stay unchained, and
the report counts the ones in its date range.

If no copy of the key exists, the existing chain cannot be verified. Keep
a copy of the `log`, `log_comment_encrypt`, `api_log`, `log_chain_link`,
`log_chain_epoch`, and `log_chain_anchor` tables as evidence, then restart
the chain.

## Restart the chain

Run this on the server as the web server user. There is no way to do it
from the web interface, and OpenEMR never does it on its own.

    php bin/console openemr:audit-chain-key restart \
        --site=default --actor="Jane Doe" \
        --reason="Key lost in restore without sites/" --confirm

A restart is refused while the chain verifies. It is allowed when the key
is missing, the anchor is missing or invalid, the newest chained rows are
gone, or the current chain is damaged. Without `--confirm` nothing changes.

The restart:

- leaves every stored audit row as it is and never signs old rows again;
- creates a new key and keeps the old one, if present, as
  `audit-chain.<fingerprint>.key`;
- adds a signed record to `log_chain_epoch` with the named person, the
  operating system account, the time, the reason, the condition found, the
  last chained row, the anchor as found, and a digest of the earlier links;
- writes an `audit-chain-restart` event as the first row of the new chain.

The tamper report checks each part of the chain, called an epoch, on its
own. It shows every restart on every report. A date range that reaches
back to the restart is flagged. Rows whose key is gone are still checked
against their checksums, and a later change to their stored links is
reported. Changes made before the restart to rows whose key is gone cannot
be detected.

If `audit-chain.key` exists but is damaged, the command refuses to run.
Move that file aside first.

## Rotate the key

    php bin/console openemr:audit-chain-key rotate \
        --site=default --actor="Jane Doe" \
        --reason="Annual key rotation" --confirm

A rotation needs the current key and a chain that verifies. The record is
signed with both the old and the new key, and an `audit-chain-rotate`
event is written. The old key stays in `audit-chain.<fingerprint>.key` so
earlier rows remain verifiable. The report notes the rotation and does not
treat it as a break.

Run `rotate` (and `restart`) while the site is idle. If an in-flight busy
write already allocated a lower `log.id` and commits after the rotation closes
the old epoch, that row cannot be linked into the closed epoch and stays
counted as waiting on the tamper report. Keep the retired key file for
that epoch: if it is lost later, the report also shows an `epoch`
failure for the closed epoch even though no row was changed.

Either command reads the whole current chain while it holds the chain
lock, so run it at a quiet time. Audit rows written meanwhile are kept,
and some may stay sealed without a link. A busy write reads the key again
before it seals a row. If that key is gone or no longer belongs to the
current chain, the row is stored with a checksum and no seal.

After either command, back up the key files and copy them to every web
server that shares the database. Running processes pick up the new key on
their next audit write.

## When the anchor is missing or invalid

The tamper report shows this when the `log_chain_anchor` row was deleted
or changed, or when the newest chained rows were deleted. While the anchor
is missing or its signature is invalid, OpenEMR stores new rows without a
chain link and does not repair the anchor, so the evidence stays in place.
Investigate who had write access to the database, and compare with a
backup. Restart the chain afterward to resume chaining.

Someone who saved a copy of an earlier anchor can put that copy back and
delete the rows after it. Detecting that needs a record of the anchor kept
outside the database.

## Rows written while the chain is busy

An audit write waits up to one second for the chain. If the chain is still
busy, the row is stored with its own keyed seal, and the next chained write
links every unlinked sealed row in the current epoch into `log_chain_link`,
including late rows whose `log_id` is lower than the anchor. Each link
records `linked_after_log_id` so the tamper report walks the chain in link
order and detects deletion of any late sealed row. Links that share a
position are read in the order they were signed, by `log_chain_link.id`. The report counts sealed
rows while they have not yet been linked.

That link is appended to the `log_chain_link` table. OpenEMR never
updates or deletes a stored row in `log`, `log_comment_encrypt`, `api_log`,
or `log_chain_link`. A database account limited to audit writes needs
`SELECT` and `INSERT` on `log_chain_link`, and no `UPDATE` on any of
those four tables, `SELECT` on `log_chain_epoch`, and `SELECT`, `INSERT`,
and `DELETE` on `log_chain_pending` (the transient queue of unlinked busy
rows). Only `log_chain_anchor` is updated. The key commands use the application
account, which also needs `INSERT` on `log_chain_epoch`.

## Upgrades, rollbacks, and cloned sites

- **Finish the database upgrade before letting users in.** Traffic that
  reaches OpenEMR before `sql_upgrade.php` creates `log_chain_anchor` and
  `log_comment_encrypt.chain` cannot store audit rows; only the event
  metadata is written to the error log.
- **Rolling back to an earlier release.** The tamper report on earlier
  OpenEMR releases uses an older checksum formula and flags intact version 5
  and version 6 rows as tampered. Returning to this release's tamper report
  clears those flags. Rows written by the older release while rolled back
  have no chain link.
- **Cloning a site.** Run the Audit Log Tamper Report after cloning a site.
  If the database copy and the `sites/` key directory were captured across a
  key rotation, `audit-chain.key` will not match the database's active
  epoch; copy the matching `audit-chain.<fingerprint>.key` file over
  `audit-chain.key` to restore chaining.

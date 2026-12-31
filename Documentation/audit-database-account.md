# Audit database account

A new install creates the account with the root connection. The name is
`oe_audit_` plus the first 12 hexadecimal characters of the SHA-256 of
the database name, at the same host as the application account.

The statement is `CREATE USER`. It is not `CREATE USER IF NOT EXISTS`,
and the install does not run `ALTER USER`. An account that is already
there keeps its password.

The account is granted:

- `INSERT` on `log` and `api_log`;
- `SELECT, INSERT` on `log_comment_encrypt`;
- `SELECT, INSERT, UPDATE` on `log_chain_anchor` (when present);
- `SELECT, INSERT` on `log_chain_link` (when present);
- `SELECT` on `log_chain_epoch` (when present);
- `SELECT` on `gacl_aro`, `gacl_groups_aro_map`, and `gacl_aro_groups`.

It is not granted `DELETE`, `DROP`, `ALTER`, or `TRIGGER`.

The password is written to
`sites/<site>/documents/logs_and_misc/audit-db.php`. The file returns
`user` and `password` and does not print them. It is written through a
temporary file, set to mode `0600`, then renamed. A readable `audit-db.json`
is used when `audit-db.php` is absent. The JSON file is removed only when a
later write stores `audit-db.php`. When that directory cannot be written, or
an existing credential file is unreadable or owned by someone else, the
install does not create the account. The application account continues to
append audit rows.

## Narrowing the application account

During a new install with root database access, setup narrows the
application account automatically after creating the schema and audit
account:

1. `AuditLogGrantPlan::narrowApplicationStatements()` replaces `GRANT ALL`
   with an explicit database-wide list that omits `UPDATE`, `DELETE`,
   `DROP`, `ALTER`, `TRIGGER`, and `INDEX`.
2. `AuditLogGrantPlan::tablePrivilegeStatements()` grants `UPDATE, DELETE,
   DROP, ALTER, TRIGGER, INDEX` back per table for every non-audit table, skipping
   `log`, `log_comment_encrypt`, `api_log`, `log_chain_anchor`,
   `log_chain_link`, and `log_chain_epoch`.

Omitting `DROP` blocks `TRUNCATE` and `RENAME`, omitting `ALTER` blocks
`ALTER TABLE ... ENGINE=BLACKHOLE`, `MODIFY`, and `DROP COLUMN`, and
omitting `TRIGGER` blocks triggers, and omitting `INDEX` blocks `CREATE UNIQUE INDEX` / `DROP INDEX` DoS on the audit tables. `SELECT` and
`INSERT` on the audit tables remain so reports and fallback writes still
work.

## Upgrades and schema migrations

- **Reapplying audit-account grants:** When `sql_upgrade.php` runs with a
  privileged DBA/root connection that can query `mysql.user` and issue `GRANT`,
  it reapplies `AuditLogGrantPlan::grantStatements()` for the existing audit
  account's host(s), granting newly added audit tables (such as
  `log_chain_link` and `log_chain_epoch`). On an unprivileged application
  connection, existing stored credentials are left untouched.
- **Which account runs upgrades:** Because the narrowed application account
  intentionally lacks `ALTER`, `DROP`, and `TRIGGER` on the audit tables,
  any schema upgrade that alters audit tables must be run with a privileged
  DBA/root database account (or after temporarily granting `ALTER` on the
  audit tables for the upgrade window, then re-running narrowing afterward).
  Tables created after narrowing also need the per-table grant run again so
  the application account receives `UPDATE, DELETE, DROP, ALTER, TRIGGER,
  INDEX` on them.

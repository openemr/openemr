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
- `SELECT, INSERT, DELETE` on `log_chain_pending` (when present);
- `SELECT` on `log_chain_epoch` (when present);
- `SELECT` on `gacl_aro`, `gacl_groups_aro_map`, and `gacl_aro_groups`.

It is not granted `DELETE` (except on `log_chain_pending` when present), `DROP`, `ALTER`, or `TRIGGER`.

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

Setup and `sql_upgrade.php` create and maintain the write-only audit account
without narrowing the application account automatically, so schema upgrades
and test suites that run as the application account continue to work.

To narrow the application account after installation (and again after any
upgrade or module install that adds new tables), run the console command as
the OS user that owns `audit-db.php` (typically the web server user) with
privileged DBA/root database credentials:

```sh
# Inspect the SQL plan first (dry run):
php bin/console openemr:audit-account-narrow --site=default --app-host=localhost --root-user=root --root-password-env=MYSQL_ROOT_PASSWORD

# Execute the narrowing statements:
php bin/console openemr:audit-account-narrow --site=default --app-host=localhost --root-user=root --root-password-env=MYSQL_ROOT_PASSWORD --apply
```

The command runs:

1. `AuditLogGrantPlan::narrowApplicationStatements()` to replace `GRANT ALL`
   with an explicit database-wide list that omits `UPDATE`, `DELETE`,
   `DROP`, `ALTER`, `TRIGGER`, and `INDEX`.
2. `AuditLogGrantPlan::tablePrivilegeStatements()` to grant `UPDATE, DELETE,
   DROP, ALTER, TRIGGER, INDEX` back per table for every live non-audit table,
   skipping `log`, `log_comment_encrypt`, `api_log`, `log_chain_anchor`,
   `log_chain_link`, `log_chain_pending`, and `log_chain_epoch`.

It then connects with the site's own database login and checks that `DELETE`
and `UPDATE` are denied on every audit table, and that `SHOW GRANTS` lists no
write or schema privilege on them, including one that comes from a role, a
grant on some columns, or a database name written as a pattern (`my\_db`). If
any is left, or the login cannot connect, the command exits non-zero and says
so. The new grants stay in place.

If any statement fails after `REVOKE ALL`, the command attempts to restore
`GRANT ALL PRIVILEGES` and exits non-zero, reporting whether the restore
succeeded or failed.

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
  `log_chain_link` and `log_chain_epoch`). A command-line upgrade must also
  run as the OS user that owns `audit-db.php`, because the file is refused
  when another user owns it. On an unprivileged application connection,
  existing stored credentials are left untouched.
- **Which account runs upgrades:** Because the narrowed application account
  intentionally lacks `ALTER`, `DROP`, and `TRIGGER` on the audit tables,
  any schema upgrade that alters audit tables must be run with a privileged
  DBA/root database account (or after temporarily granting `ALTER` on the
  audit tables for the upgrade window, then re-running narrowing afterward).
  Tables created after narrowing also need the per-table grant run again so
  the application account receives `UPDATE, DELETE, DROP, ALTER, TRIGGER,
  INDEX` on them.

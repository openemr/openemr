# Audit database account

A new install creates the account with the root connection. The name is
`oe_audit_` plus the first 12 hexadecimal characters of the SHA-256 of
the database name, at the same host as the application account.

The statement is `CREATE USER`. It is not `CREATE USER IF NOT EXISTS`,
and the install does not run `ALTER USER`. An account that is already
there keeps its password.

The account is granted `INSERT` on `log` and `api_log`, `SELECT, INSERT`
on `log_comment_encrypt`, `SELECT, INSERT, UPDATE` on `log_chain_anchor`
(when that table exists), and `SELECT` on `gacl_aro`,
`gacl_groups_aro_map`, and `gacl_aro_groups`. It is not granted
`DELETE` or `DROP`.

The password is written to
`sites/<site>/documents/logs_and_misc/audit-db.php`. The file returns
`user` and `password` and does not print them. It is written through a
temporary file, set to mode `0600`, then renamed. A readable `audit-db.json`
is used when `audit-db.php` is absent. The JSON file is removed only when a
later write stores `audit-db.php`. When that directory cannot be written, or
an existing credential file is unreadable or owned by someone else, the
install does not create the account. The application account continues to
append audit rows.

Neither a new install nor an upgrade automatically revokes `GRANT ALL`
from the application account, because existing integrations and schema
migrations may still rely on database-wide privileges. A database
administrator can narrow the application account after installation using
`AuditLogGrantPlan::narrowApplicationStatements()`, which replaces
`GRANT ALL` with an explicit privilege list and omits `UPDATE`, `DELETE`,
and `DROP` on `log`, `log_comment_encrypt`, `api_log`, and
`log_chain_anchor`. `DROP` is what `TRUNCATE` requires. `SELECT` and
`INSERT` on those tables stay. Tables created after narrowing do not
receive `UPDATE`, `DELETE`, or `DROP` until that per-table grant is run
again.

A database administrator can create the same account:

```sql
CREATE USER 'oe_audit_<12-hex-sha256-of-db>'@'<host>' IDENTIFIED BY '<password>';
GRANT INSERT ON `<database>`.`log` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT, INSERT ON `<database>`.`log_comment_encrypt` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT INSERT ON `<database>`.`api_log` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
-- When log_chain_anchor exists:
GRANT SELECT, INSERT, UPDATE ON `<database>`.`log_chain_anchor` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT ON `<database>`.`gacl_aro` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT ON `<database>`.`gacl_groups_aro_map` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT ON `<database>`.`gacl_aro_groups` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
```

Place the same PHP file beside the other site logs and set its mode
to `0600`.

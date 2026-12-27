# Audit database account

A new install creates the account with the root connection. The name is
`oe_audit_` plus the first 12 hexadecimal characters of the SHA-256 of
the database name, at the same host as the application account.

The statement is `CREATE USER`. It is not `CREATE USER IF NOT EXISTS`,
and the install does not run `ALTER USER`. An account that is already
there keeps its password.

The account is granted `INSERT` on `log`, `log_comment_encrypt`, and
`api_log`, and `SELECT` on `gacl_aro`, `gacl_groups_aro_map`, and
`gacl_aro_groups`. It is not granted `UPDATE` or `DELETE`.

The password is written to
`sites/<site>/documents/logs_and_misc/audit-db.php`. The file returns
`user` and `password` and does not print them. It is written through a
temporary file, set to mode `0600`, then renamed. A readable audit-db.json is used when audit-db.php is absent.
The JSON file is removed only when a later write stores audit-db.php. When that
directory cannot be written, or an existing credential file is
unreadable or owned by someone else, the install does not create the
account. The application account continues to append audit rows.

A new install grants all privileges so the schema can be loaded, then
replaces that grant with an explicit list. `UPDATE`, `DELETE`, and `DROP`
are granted per table, excluding `log`, `log_comment_encrypt`, and
`api_log`. An upgrade does not change grants that already exist. A
database administrator does that narrowing on an existing site. Tables
created after the install do not receive `UPDATE`, `DELETE`, or `DROP`
until that per-table grant is run again.

The application account on a new install does not keep `GRANT ALL`. It keeps an explicit
privilege list, then loses `UPDATE`, `DELETE`, and `DROP` on `log`,
`log_comment_encrypt`, and `api_log`. `DROP` is what `TRUNCATE` requires.
`SELECT` and `INSERT` on those tables stay.

A database administrator can create the same account:

```sql
CREATE USER 'oe_audit_<12-hex-sha256-of-db>'@'<host>' IDENTIFIED BY '<password>';
GRANT INSERT ON `<database>`.`log` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT INSERT ON `<database>`.`log_comment_encrypt` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT INSERT ON `<database>`.`api_log` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT ON `<database>`.`gacl_aro` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT ON `<database>`.`gacl_groups_aro_map` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
GRANT SELECT ON `<database>`.`gacl_aro_groups` TO 'oe_audit_<12-hex-sha256-of-db>'@'<host>';
```

Place the same PHP file beside the other site logs and set its mode
to `0600`.

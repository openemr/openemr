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
`sites/<site>/documents/logs_and_misc/audit-db.json` as a JSON object
with `user` and `password`, mode `0600`. When that directory cannot be
written, or an existing credential file is unreadable or owned by
someone else, the install does not create the account. The application
account continues to append audit rows.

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

Place the same JSON file beside the other site logs and set its mode
to `0600`.

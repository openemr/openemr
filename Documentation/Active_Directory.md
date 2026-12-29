# Signing in to OpenEMR with Active Directory

OpenEMR can check a user's password against Active Directory over LDAP. The user still needs an active OpenEMR account. Assign permissions in **Admin → Users**. Signing in does not import Active Directory groups or create accounts.

## Example settings

Suppose the user's [user principal name](https://learn.microsoft.com/en-us/openspecs/windows_protocols/ms-adts/6a5891b8-928e-4b75-a4a5-0e3b77eaca52) is `jsmith@clinic.example`. Create or verify the OpenEMR account `jsmith` before enabling LDAP.

This example uses [LDAPS](https://learn.microsoft.com/en-us/windows-server/identity/ad-ds/configure-ldap-signing-certificates). Check that PHP has the LDAP extension and that its LDAP client trusts the domain controller's certificate. Use the server name on the certificate. If the site's `documents/certificates/ldap-ca` file is present, OpenEMR requests StartTLS. Don't combine that setup with the LDAPS URI below.

In **Admin → Config → Security**, replace the examples with your own values.

| Setting | Example |
| --- | --- |
| LDAP - Server Name or URI | `ldaps://dc01.clinic.example:636` |
| LDAP - Distinguished Name of User | `{login}@clinic.example` |
| LDAP - Login Exclusions | `localadmin` |
| Use LDAP for Authentication | Checked |

Keep `{login}` exactly as written. OpenEMR replaces it with the login name before sending it to the directory. Use the suffix from your users' principal names, which may differ from the server's domain.

## Verify both logins

Before saving, make sure the exclusions list includes a working local administrator account. Separate multiple login names with commas. Everyone outside that list will need a working directory login, even if they have a local password.

Keep your current session open. After saving, use a private browser window to sign in as `localadmin` with its OpenEMR password. Sign out, then sign in as `jsmith` with the Active Directory password. Enter only `jsmith` on the login screen. OpenEMR supplies the suffix.

# Web Server Security Headers

OpenEMR sends default security headers on PHP pages and API responses (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, and `Permissions-Policy`), configurable via the `OPENEMR__HEADER_*` environment variables in `.env.example`.

Those PHP headers do not reach static files served directly by the web server (CSS, JavaScript, images, fonts, PDFs). If you run Apache or nginx outside the bundled Docker images, use the examples below to cover static files and HTTPS transport security without duplicating or conflicting with OpenEMR's headers.

## Important notes

- **`X-Frame-Options`**: If your web server or reverse proxy also sends `X-Frame-Options`, it **must** send `SAMEORIGIN`, and you should disable one side (for example with `OPENEMR__HEADER_X_FRAME_OPTIONS=off`) so the header is not sent twice. Conflicting values such as `DENY` block OpenEMR's own frames.
- **`Strict-Transport-Security` (HSTS)**: Enable HSTS only once HTTPS works permanently, and only on HTTPS listeners. Start with `max-age=31536000` for the OpenEMR host only; do not add `includeSubDomains` or `preload` unless every subdomain of the site's domain serves HTTPS permanently.
- **`X-XSS-Protection`**: Do not send `X-XSS-Protection`. Modern browsers have removed the legacy XSS auditor, and OWASP recommends omitting the header.

## Apache

```apache
# Enable only inside your HTTPS <VirtualHost *:443> once HTTPS is permanent
Header always set Strict-Transport-Security "max-age=31536000"

# Static files only, so PHP responses do not receive X-Content-Type-Options twice
<FilesMatch "(?i)\.(?!php$)[^.]+$">
    Header setifempty X-Content-Type-Options "nosniff"
</FilesMatch>

# Optional: if Apache or a proxy also sends X-Frame-Options, it must be SAMEORIGIN.
# Use setifempty (without "always") so PHP responses are not duplicated, or set
# OPENEMR__HEADER_X_FRAME_OPTIONS=off in OpenEMR's environment.
# Header setifempty X-Frame-Options "SAMEORIGIN"
```

## nginx

Using a `map` on `$upstream_http_x_content_type_options` sets `X-Content-Type-Options: nosniff` on static files and error responses without duplicating the header OpenEMR's PHP responses already send, and without adding a regex `location` block that could bypass dotfile `deny` rules or intercept dotted API routes:

```nginx
# In the http {} block:
map $upstream_http_x_content_type_options $openemr_nosniff {
    ""      "nosniff";
    default "";
}

# Inside your HTTPS server {} block (once HTTPS is permanent):
add_header Strict-Transport-Security "max-age=31536000" always;
add_header X-Content-Type-Options $openemr_nosniff always;

# Optional: if nginx or a proxy also sends X-Frame-Options, it must be SAMEORIGIN.
# Set OPENEMR__HEADER_X_FRAME_OPTIONS=off (or add fastcgi_hide_header X-Frame-Options;)
# so the header is not sent twice.
# add_header X-Frame-Options "SAMEORIGIN" always;
```

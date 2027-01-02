# Web Server Security Headers

OpenEMR sends default security headers on PHP pages and API responses (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, and `Permissions-Policy`), configurable via the `OPENEMR__HEADER_*` environment variables in `.env.example`.

Those PHP headers do not reach static files served directly by the web server (CSS, JavaScript, images, fonts, PDFs). If you run Apache or nginx outside the bundled Docker images, use the examples below to cover static files and HTTPS transport security without duplicating or conflicting with OpenEMR's headers.

## Important notes

- **`X-Frame-Options`**: OpenEMR already sends `X-Frame-Options: SAMEORIGIN` on PHP responses, and its login pages send `DENY`. Leave those PHP responses alone: do not hide or replace the upstream header, and only add `SAMEORIGIN` where no frame header is present (the examples below do that). Conflicting values such as `DENY` on every response block OpenEMR's own frames.
- **`Strict-Transport-Security` (HSTS)**: Enable HSTS only once HTTPS works permanently, and only on HTTPS listeners. Start with `max-age=31536000` for the OpenEMR host only; do not add `includeSubDomains` or `preload` unless every subdomain of the site's domain serves HTTPS permanently. Send it from one place: when the web server sends HSTS, leave `OPENEMR__HEADER_STRICT_TRANSPORT_SECURITY` empty so PHP responses do not carry a second copy.
- **`X-XSS-Protection`**: Do not send `X-XSS-Protection`. Modern browsers have removed the legacy XSS auditor, and OWASP recommends omitting the header.

## Apache

The `Header` directives come from `mod_headers`. Enable it first (for example `a2enmod headers` on Debian and Ubuntu, or load `modules/mod_headers.so` in `httpd.conf`) and reload Apache. Without it, Apache refuses to start with these lines in its configuration.

```apache
# Enable only inside your HTTPS <VirtualHost *:443> once HTTPS is permanent
Header always set Strict-Transport-Security "max-age=31536000"

# Static files only, so PHP responses do not receive X-Content-Type-Options twice
<FilesMatch "^(?!.*\.(?i:php)$)">
    Header setifempty X-Content-Type-Options "nosniff"
</FilesMatch>

# Optional: frame protection for static files only.
# With PHP-FPM, Apache keeps PHP's response headers in the "always" table, which
# a plain setifempty does not check, so a server-wide rule would send a second
# X-Frame-Options on PHP pages (and a SAMEORIGIN next to the login page's DENY).
# <FilesMatch "^(?!.*\.(?i:php)$)">
#     Header setifempty X-Frame-Options "SAMEORIGIN"
# </FilesMatch>
```

## nginx

Using a `map` on `$upstream_http_x_content_type_options` sets `X-Content-Type-Options: nosniff` on static files and error responses without duplicating the header OpenEMR's PHP responses already send, and without adding a regex `location` block that could bypass dotfile `deny` rules or intercept dotted API routes:

```nginx
# In the http {} block:
map $upstream_http_x_content_type_options $openemr_nosniff {
    ""      "nosniff";
    default "";
}
# Optional: adds SAMEORIGIN only when OpenEMR did not send a frame header,
# so the login pages keep their DENY.
map $upstream_http_x_frame_options $openemr_frame_options {
    ""      "SAMEORIGIN";
    default "";
}

# Inside your HTTPS server {} block (once HTTPS is permanent):
add_header Strict-Transport-Security "max-age=31536000" always;
add_header X-Content-Type-Options $openemr_nosniff always;
# add_header X-Frame-Options $openemr_frame_options always;
```

nginx skips an `add_header` whose value is empty, so these lines never duplicate OpenEMR's own headers.

A `location` block that has any `add_header` of its own (for example a `Cache-Control` rule for static assets) does not inherit the `server`-level `add_header` lines above. Repeat the security headers inside every such `location`, or keep the shared lines in one file that you `include` in the `server` block and in each of those locations.

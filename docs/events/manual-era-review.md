# Extending manual ERA review

After a successful manual upload and parse, `ManualEraArchivedEvent` supplies
the filename stem, SHA-256 of the parsed ERA bytes (the extracted entry for ZIP uploads), and claim count. A private copy of the uploaded file is checked against that digest before dispatch. Manual uploads retain native replacement semantics, including the EDI History copy. A parse error displays the warning, clears the check selection and skips storage and event dispatch. An identical upload can dispatch the event again.
Listeners can read the native matches, append with `addInvoiceMatches()`, or replace with `setInvoiceMatches()`. A listener may pass back a filtered list of native pairs unchanged, including payer-formatted IDs. New pairs require positive integers or positive decimal digit strings.

On an explicit submit of the native check selector, the form dispatches
the bubbling, cancelable `openemr:billing:era:checks-selected` event. The detail contains `eraname` and `archiveDigest`. The event target
is the form; read the checked controls with `FormData`. Cancel only when taking over
the submission. Without a listener, native check selection, submission and posting
continue normally.

If the upload copy is unavailable, core skips event dispatch and keeps the Process button for a stored file. Payer selection then uses the stored file.

A separate review endpoint must independently authorize the billing user, verify CSRF,
resolve the archived original server-side, validate the selected checks against that
original, and retain duplicate-posting protections and explicit posting authorization.
Forward the archive digest through selection and any resumed action and compare it
with the module's server-side archive notice. Hash a private copy of the resolved original, compare its digest to that notice, and process that same copy. Native manual processing takes a
request-private copy and verifies the announced digest before report or posting writes.
An intervening replacement requires reopening the original.
The browser event alone grants no authority. The background ERA worklist is separate.

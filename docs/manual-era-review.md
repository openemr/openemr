# Extending manual ERA review

Manual ERA upload uses the native 835 parser. After the posting original is preserved and any missing configured history
copy is archived, `ManualEraArchivedEvent` supplies the validated filename stem, digest
and number of claims. The same bytes may produce this event again on a retry. Treat it
as notice of an available original. A listener can supply an alternative list of matched
local invoices for display via `setInvoiceMatches()`. This list never authorizes posting. The archive directories
must support creating a hard link within each directory. When ERA Posting has replaced
the posting original, uploading those same bytes resumes its review and preserves the
separate historical copy. A manual upload with different bytes cannot replace the
posting original. The native authorized replacement workflow still owns that decision.
The manual uploader publishes the posting original first. Retrying the same upload
can complete a missing history copy. If only a different historical 835 exists,
X12 Receive records a retryable failure and leaves that remote file available.
Reconcile the historical file before retrying. A conflict with an existing posting
original continues to use the normal duplicate or rejection rules.

A module can extend the `manual_era_controls` Twig block to customize the entry to
check selection. On an explicit submit of the native check selector, the form dispatches
the bubbling, cancelable `openemr:manual-era-checks-selected` event. The event target
is the form; read the checked controls with `FormData`. Cancel only when taking over
the submission. Without a listener, native check selection, submission and posting
continue normally.

A separate review endpoint must independently authorize the billing user, verify CSRF,
resolve the archived original server-side, validate the selected checks against that
original, and retain duplicate-posting protections and explicit posting authorization.
Forward the archive digest through selection and any resumed action and compare it
with the module's server-side archive notice. Native manual processing takes a
request-private copy and verifies the announced digest before report or posting writes.
An intervening replacement requires reopening the original.
The browser event alone grants no authority. The background ERA worklist is separate.

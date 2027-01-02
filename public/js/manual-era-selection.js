/**
 * Notify installed extensions before the native manual ERA check selector locks its controls.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
{
    const {event: selectionEvent, era: eraname, digest: archiveDigest} = document.currentScript.dataset;
    document.currentScript.closest('form').addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.dataset.submitted) {
            return;
        }
        if (!form.dispatchEvent(new CustomEvent(selectionEvent, { bubbles: true, cancelable: true, detail: { eraname, archiveDigest } }))) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
}

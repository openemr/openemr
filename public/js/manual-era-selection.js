/**
 * Notify installed extensions before the native manual ERA check selector locks its controls.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
document.currentScript.closest('form').addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.dataset.submitted) {
        return;
    }
    if (!form.dispatchEvent(new CustomEvent('openemr:manual-era-checks-selected', { bubbles: true, cancelable: true }))) {
        event.preventDefault();
        event.stopImmediatePropagation();
    }
}, true);

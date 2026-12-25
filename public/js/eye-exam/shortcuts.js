/**
 * Keyboard shortcuts for the eye exam form.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Bind each letter to its action, with either Ctrl or Command held.
 *
 * @param {Function} hotkeys The page's hotkeys-js instance.
 * @param {Object<string, Function>} actions Actions keyed by letter.
 */
export function bindShortcuts(hotkeys, actions) {
    // hotkeys-js ignores keys typed in form fields by default, but this form is almost all fields.
    hotkeys.filter = () => true;

    for (const [letter, action] of Object.entries(actions)) {
        hotkeys(`ctrl+${letter},command+${letter}`, (event) => {
            // Stop the browser's own shortcut, such as Print, even if the action throws.
            event.preventDefault();
            event.stopPropagation();
            action();
        });
    }
}

/**
 * Keeps the facility form's color picker and its text box in step
 *
 * The text box holds the submitted color. It can stay blank until the user
 * chooses a color, which a color input can't.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// A color input shows black for a short color such as #abc, so write it out as #aabbcc
function expandShortColor(color) {
    return color.replace(/^#([0-9a-f])([0-9a-f])([0-9a-f])$/i, '#$1$1$2$2$3$3');
}

export function syncFacilityColor(doc) {
    const text = doc.getElementById('ncolor');
    const picker = doc.getElementById('ncolor_picker');
    const copyPickedColor = () => {
        text.value = picker.value;
    };
    picker.addEventListener('input', copyPickedColor);
    // Accepting the color already shown changes nothing, so it can fire change without input
    picker.addEventListener('change', copyPickedColor);
    text.addEventListener('change', () => {
        picker.value = expandShortColor(text.value);
    });
    if (text.value !== '') {
        picker.value = expandShortColor(text.value);
    }
}

if (document.getElementById('ncolor_picker') !== null) {
    syncFacilityColor(document);
}

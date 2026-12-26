/**
 * Connects the eye exam form (interface/forms/eye_mag/view.php) to its shortcuts and side panel.
 *
 * Loaded as a module, so it runs after eye_base.php has defined the show_* functions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { bindShortcuts } from './shortcuts.js';
import { wireSidePanel } from './side-panel.js';

// First, so that the panel still closes if the shortcuts fail to bind.
wireSidePanel(
    document.getElementById('right-panel'),
    document.getElementById('right-panel-link'),
    document.getElementById('close-panel-bt'),
);

// The form's Edit menu shows these letters, so keep the two in step.
bindShortcuts(window.hotkeys, {
    t: () => window.show_TEXT(),
    d: () => window.show_DRAW(),
    b: () => window.show_QP(),
    k: () => window.show_KB(),
    // Absent on a first visit, when there are no prior visits to show.
    p: () => document.getElementById('PRIORS_ALL_minus_one')?.click(),
});

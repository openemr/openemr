/**
 * Starts keeping tab scroll positions in the tabbed UI (interface/main/tabs/main.php).
 *
 * Loaded as a module, so it runs after main.php's own scripts have built
 * app_view_model.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { keepTabScroll } from './tab-scroll.js';

const tabsList = window.app_view_model?.application_data?.tabs?.tabsList;
if (tabsList) {
    keepTabScroll(tabsList, (name) => document.querySelector(`iframe[name="${CSS.escape(name)}"]`));
}

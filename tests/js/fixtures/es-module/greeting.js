/**
 * Fixture for tests/js/es-modules.test.mjs: a module that imports a sibling with a cache-busting query string, statically and dynamically, the way pages load modules.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { formatName } from './format-name.js?v=1';

const assetVersion = '1';
const { formatName: formatNameLater } = await import('./format-name.js?v=' + assetVersion);

export function greet(name) {
    return 'Hello, ' + formatName(name) + '!';
}

export function greetLater(name) {
    return 'Hello again, ' + formatNameLater(name) + '!';
}

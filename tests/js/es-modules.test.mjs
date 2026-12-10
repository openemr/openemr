/**
 * Jest loads ES modules from directories whose package.json sets "type": "module",
 * as public/js/ does, including imports that carry a cache-busting query string.
 *
 * Run with: npm run test:js -- tests/js/es-modules.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { greet, greetLater } from './fixtures/es-module/greeting.js';

describe('ES modules', () => {
    test('a static import with a query string resolves', () => {
        expect(greet('  Ada ')).toBe('Hello, Ada!');
    });

    test('a dynamic import with a query string resolves', () => {
        expect(greetLater(' Grace ')).toBe('Hello again, Grace!');
    });
});

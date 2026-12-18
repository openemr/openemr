/**
 * The printable HTML view must remain available when printing is deferred.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

test('HTML preview requests printing without closing the tab', () => {
    const template = fs.readFileSync(path.resolve(__dirname,
        '../../interface/modules/zend_modules/module/PrescriptionTemplates/view/prescription-templates/default.phtml'), 'utf8');
    const window = { print: jest.fn(), close: jest.fn() };

    for (const [, script] of template.matchAll(/<script>([\s\S]*?)<\/script>/g)) {
        vm.runInNewContext(script, { window });
    }

    expect(window.print).toHaveBeenCalledTimes(1);
    expect(window.close).not.toHaveBeenCalled();
});

/**
 * Jest configuration for the JavaScript unit tests (npm run test:js).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** @type {import('jest').Config} */
const config = {
    // Jest's defaults plus .mjs, so a test can import ES modules statically.
    testMatch: [
        '**/__tests__/**/*.?(m)[jt]s?(x)',
        '**/?(*.)+(spec|test).?(m)[jt]s?(x)'
    ],
    modulePathIgnorePatterns: [
        'public/assets',
        'vendor'
    ],
    coverageDirectory: 'coverage/js-unit',
    collectCoverageFrom: ['**/*.js'],
    coveragePathIgnorePatterns: [
        'jest.config.js',
        'node_modules',
        'coverage',
        'interface/forms/eye_mag/js/jquery-1-10-2',
        'interface/forms/eye_mag/js/jquery-panelslider',
        'interface/forms/eye_mag/js/jquery-ui-1-11-4',
        'interface/forms/eye_mag/js/jquery-1-10-2',
        'interface/modules/zend_modules/public/js/lib',
        'interface/super/rules/www/js/cdr-multiselect',
        'public/assets',
        'swagger',
        'tests',
        'vendor'
    ]
};

module.exports = config;

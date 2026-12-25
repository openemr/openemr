/**
 * The live patient search's page scripts load the shared public/js/patient-lookup/patient-lookup.js
 * with their own ?v=, so after an upgrade a browser asks for the new one instead of running a
 * cached copy. Jest leaves the ?v= out of import.meta.url, so Node itself loads the scripts here.
 *
 * Run with: npm run test:js -- tests/js/patient-lookup-version.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { execFileSync } from 'node:child_process';
import process from 'node:process';

const FOLDER = new URL('../../public/js/patient-lookup/', import.meta.url).href;

/** Loads a page script in Node, on a page without its box, and returns the URLs loaded with it. */
function urlsLoadedBy(url) {
    const program = `
        import { registerHooks } from 'node:module';
        const urls = [];
        registerHooks({
            load(url, context, nextLoad) {
                urls.push(url);
                return nextLoad(url, context);
            },
        });
        globalThis.document = { querySelector: () => null };
        await import(${JSON.stringify(url)});
        console.log(JSON.stringify(urls));`;
    return JSON.parse(execFileSync(process.execPath, ['--input-type=module', '--eval', program], { encoding: 'utf8' }));
}

test.each(['find-patient.js', 'appointment-patient.js'])('%s loads patient-lookup.js with its own version', (script) => {
    expect(urlsLoadedBy(`${FOLDER}${script}?v=109`)).toEqual([
        `${FOLDER}${script}?v=109`,
        `${FOLDER}patient-lookup.js?v=109`,
    ]);
});

/**
 * Whether two open patients could be mistaken for each other: the same or a
 * sound-alike last name, the same birth date, or the same first and last
 * initials and birth year (twins, spouses, Smith and Smyth).
 *
 * patient-tabs.js marks each such patient tab with a small icon; nothing pops
 * up. See docs/multi-patient-tabs.md.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * A name part folded for comparison: trimmed, lower case, accents removed.
 *
 * @param {?string} name
 * @returns {string}
 */
export function foldName(name) {
    return (name || '').trim().toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
}

const SOUNDEX_CODES = {b: 1, f: 1, p: 1, v: 1, c: 2, g: 2, j: 2, k: 2, q: 2, s: 2, x: 2, z: 2, d: 3, t: 3, l: 4, m: 5, n: 5, r: 6};

/**
 * American Soundex of a folded name ('' when it has no letters a-z), so names
 * that sound alike (Smith, Smyth) compare equal.
 *
 * @param {string} name
 * @returns {string}
 */
export function soundex(name) {
    const letters = name.replace(/[^a-z]/g, '');
    if (letters === '') {
        return '';
    }
    let result = letters[0].toUpperCase();
    let last = SOUNDEX_CODES[letters[0]] || 0;
    for (const letter of letters.slice(1)) {
        if (letter === 'h' || letter === 'w') {
            // Letters with the same code either side of h or w count once.
            continue;
        }
        const code = SOUNDEX_CODES[letter] || 0;
        if (code !== 0 && code !== last) {
            result += code;
            if (result.length === 4) {
                break;
            }
        }
        last = code;
    }
    return result.padEnd(4, '0');
}

/**
 * A usable YYYY-MM-DD birth date, or ''.
 *
 * @param {?string} dob
 * @returns {string}
 */
export function birthDate(dob) {
    return /^\d{4}-\d{2}-\d{2}$/.test(dob || '') && !dob.startsWith('0000') ? dob : '';
}

/**
 * @param {{fname: ?string, lname: ?string, dob: ?string}} a
 * @param {{fname: ?string, lname: ?string, dob: ?string}} b
 * @returns {boolean}
 */
export function patientsLookAlike(a, b) {
    const lastA = foldName(a.lname);
    const lastB = foldName(b.lname);
    if (lastA !== '' && lastA === lastB) {
        return true;
    }
    const soundA = soundex(lastA);
    if (soundA !== '' && soundA === soundex(lastB)) {
        return true;
    }
    const dobA = birthDate(a.dob);
    const dobB = birthDate(b.dob);
    if (dobA !== '' && dobA === dobB) {
        return true;
    }
    const firstA = foldName(a.fname);
    const firstB = foldName(b.fname);
    return dobA !== '' && dobB !== '' && dobA.slice(0, 4) === dobB.slice(0, 4)
        && firstA !== '' && firstA[0] === firstB[0]
        && lastA !== '' && lastA[0] === lastB[0];
}

/**
 * For each patient, whether it looks like any other in the list.
 *
 * @param {Array<{fname: ?string, lname: ?string, dob: ?string}>} patients
 * @returns {boolean[]}
 */
export function markLookAlikes(patients) {
    return patients.map((patient) => patients.some((other) => other !== patient && patientsLookAlike(patient, other)));
}

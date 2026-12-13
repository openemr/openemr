/**
 * Look-alike check for open patients (public/js/patient-tabs/look-alike.js).
 *
 * Run with: npm run test:js -- tests/js/patient-tabs-look-alike.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { birthDate, foldName, markLookAlikes, patientsLookAlike, soundex } from '../../public/js/patient-tabs/look-alike.js';

const patient = (fname, lname, dob) => ({ fname, lname, dob });

describe('soundex', () => {
    test.each([
        ['robert', 'R163'],
        ['rupert', 'R163'],
        ['rubin', 'R150'],
        ['ashcraft', 'A261'],
        ['tymczak', 'T522'],
        ['pfister', 'P236'],
        ['honeyman', 'H555'],
        ['smith', 'S530'],
        ['smyth', 'S530'],
        ['lee', 'L000'],
    ])('%s is %s', (name, code) => {
        expect(soundex(name)).toBe(code);
    });

    test('a name with no letters a-z has none', () => {
        expect(soundex('')).toBe('');
        expect(soundex('123')).toBe('');
    });
});

describe('foldName and birthDate', () => {
    test('names fold to trimmed lower case without accents', () => {
        expect(foldName('  Pérez ')).toBe('perez');
        expect(foldName(null)).toBe('');
    });

    test('only a real YYYY-MM-DD date counts', () => {
        expect(birthDate('1980-01-01')).toBe('1980-01-01');
        expect(birthDate('0000-00-00')).toBe('');
        expect(birthDate('01/01/1980')).toBe('');
        expect(birthDate(null)).toBe('');
    });
});

describe('patientsLookAlike', () => {
    test.each([
        ['sound-alike last names', patient('Ann', 'Smith', '1980-01-01'), patient('Bob', 'Smyth', '1990-02-02'), true],
        ['the same last name, any case and spacing', patient('Ann', 'Lee', '1980-01-01'), patient('Bob', 'lee ', '1990-02-02'), true],
        ['the same birth date', patient('Ann', 'Jones', '1980-01-01'), patient('Bob', 'Brown', '1980-01-01'), true],
        ['the same initials and birth year', patient('Ann', 'Jones', '1980-01-01'), patient('Amy', 'Jackson', '1980-06-07'), true],
        ['the same initials, another birth year', patient('Ann', 'Jones', '1980-01-01'), patient('Amy', 'Jackson', '1981-06-07'), false],
        ['unrelated patients', patient('Phil', 'Belford', '1972-02-09'), patient('Wanda', 'Moore', '1950-03-01'), false],
        ['empty birth dates are not the same date', patient('Ann', 'Jones', '0000-00-00'), patient('Bob', 'Brown', '0000-00-00'), false],
        ['accents do not hide a match', patient('Jose', 'Pérez', '1980-01-01'), patient('Juan', 'Perez', '1990-01-01'), true],
        ['empty last names do not match', patient('Ann', '', '1980-01-01'), patient('Bob', '', '1990-01-01'), false],
    ])('%s', (_case, a, b, expected) => {
        expect(patientsLookAlike(a, b)).toBe(expected);
        expect(patientsLookAlike(b, a)).toBe(expected);
    });
});

describe('markLookAlikes', () => {
    test('marks every patient that looks like another, and no one else', () => {
        const marks = markLookAlikes([
            patient('Phil', 'Belford', '1972-02-09'),
            patient('Wanda', 'Moore', '2007-02-18'),
            patient('Paula', 'Belfort', '1985-05-05'),
        ]);
        expect(marks).toEqual([true, false, true]);
    });

    test('one patient looks like no one', () => {
        expect(markLookAlikes([patient('Phil', 'Belford', '1972-02-09')])).toEqual([false]);
    });
});

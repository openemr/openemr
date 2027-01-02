/**
 * @jest-environment jsdom
 */
/* global process */

/**
 * NPI lookup rows are chosen by index, not by a script embedded in the row.
 *
 * Run with: npm run test:js -- tests/js/addrbook-npi-lookup.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(process.cwd(), 'interface/usergroup/addrbook_edit.php'),
    'utf8'
);

function jsText(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/'/g, '&#039;')
        .replace(/"/g, '&quot;');
}

async function render(results, total) {
    document.body.innerHTML = '<div id="npi-lookup-results"></div>';
    const jquery = require('jquery');
    const start = source.indexOf('    function displayNextBatch()');
    const end = source.indexOf('    function fillNPIData');
    const readyStart = source.indexOf("    $(function () {");
    if (start < 0 || readyStart < start || end < readyStart) {
        throw new Error('NPI result renderer was not found');
    }
    const chosen = [];
    const run = new Function(
        'results',
        'total',
        'jsText',
        'jsXlt',
        '$',
        'fillNPIData',
        `let allResults = results;
        let displayOffset = 0;
        let totalResultCount = total;
        ${source.slice(start, readyStart)}
        displayNextBatch();
        displayNextBatch();
        ${source.slice(readyStart, end)}
`
    );
    run(results, total, jsText, (value) => String(value), jquery, (row) => {
        chosen.push(row);
    });
    await new Promise((resolve) => jquery(resolve));
    jquery('#npi-lookup-results .npi-result-item').eq(0).trigger('click');
    jquery('#npi-lookup-results .npi-result-item').eq(51).trigger('click');

    return {
        html: jquery('#npi-lookup-results').html(),
        chosen,
    };
}

function person(lastName, extra) {
    return {
        enumeration_type: 'NPI-1',
        number: '1234567890',
        basic: { first_name: 'Mary', last_name: lastName },
        ...extra,
    };
}

test('a name with an apostrophe stays one row and is not a script', async () => {
    const payload = '<img src=x onerror="alert(1)">';
    const results = [
        person("O'Brien"),
        {
            enumeration_type: 'NPI-2',
            number: '1987654321',
            basic: { organization_name: "St. Mary's" },
        },
        person(payload, { taxonomies: undefined, addresses: undefined }),
    ];
    const { html, chosen } = await render(results, results.length);
    expect(source).not.toMatch(/onclick\s*=\s*['"]fillNPIData/);
    expect(source).not.toContain('function displayNPIResults');
    expect(html).toContain("O'Brien");
    expect(html).toContain("St. Mary's");
    expect(html).toContain('&lt;img');
    expect(html).not.toContain('<img');
    expect(html).toContain('data-result-index="0"');
    expect(chosen[0].basic.last_name).toBe("O'Brien");
    expect(chosen).toHaveLength(1);
});

test('a later batch is appended and the clicked index is that result', async () => {
    const results = [];
    for (let i = 0; i < 60; i += 1) {
        results.push(person('Person' + String(i), {
            taxonomies: i === 55 ? undefined : [{ desc: 'Family' }],
            addresses: i === 55 ? undefined : [{ address_purpose: 'LOCATION', address_1: '1 Main' }],
        }));
    }
    const { html, chosen } = await render(results, 80);
    expect(html.split('npi-result-item').length - 1).toBe(60);
    expect(html).toContain('npi-load-more');
    expect(chosen).toHaveLength(2);
    expect(chosen[1].basic.last_name).toBe('Person51');
});

test('an organization without an official clears the previous director', () => {
    const fields = ['fname', 'lname', 'mname', 'title'].map((name) => 'form_director_' + name);
    document.body.innerHTML = fields.map((id) => '<input id="' + id + '">').join('');
    const jquery = require('jquery');
    const start = source.indexOf('    function fillNPIData');
    const end = source.indexOf('    // Close results when clicking outside');
    if (start < 0 || end < start) {
        throw new Error('NPI fill function was not found');
    }
    const fill = new Function(
        '$',
        'alert',
        source.slice(start, end).replace(/<\?php.*?\?>/g, "''") + 'return fillNPIData;'
    )(jquery, () => {});
    const values = () => fields.map((id) => jquery('#' + id).val());

    fill({
        enumeration_type: 'NPI-2',
        number: '1987654321',
        basic: {
            organization_name: 'First Clinic',
            authorized_official_first_name: 'Ada',
            authorized_official_last_name: 'Lovelace',
            authorized_official_middle_name: 'B',
            authorized_official_title_or_position: 'Director',
        },
    });
    expect(values()).toEqual(['Ada', 'Lovelace', 'B', 'Director']);

    fill({ enumeration_type: 'NPI-2', number: '1987654322', basic: { organization_name: 'Second Clinic' } });
    expect(values()).toEqual(['', '', '', '']);
});

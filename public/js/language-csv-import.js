/**
 * Preview and commit translations from the language CSV importer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2014 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2021 Rod Roark <rod@sunsetsystems.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

export function initLanguageCsvImport(element, ko) {
    const { rows, languageId, csrfToken, previewStatus, commitStatus, requestError } = element.dataset;
    const [columns, ...entries] = JSON.parse(rows);
    const header = columns.map((text, idx) => ({ text, idx }));
    const constant = ko.observable(header[1]);
    const definition = ko.observable(header[3]);
    const mode = ko.observable('verify');
    const result = ko.observable();
    const error = ko.observable();
    const processingStatus = ko.observable();
    let translations;

    async function submit(preview) {
        error(null);
        processingStatus(preview ? previewStatus : commitStatus);
        mode('processing');

        try {
            const response = await fetch('csv/commit_csv.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams({
                    lang_id: languageId,
                    csrf_token_form: csrfToken,
                    translations,
                    preview: String(preview),
                }),
            });
            if (!response.ok) {
                throw new Error(`CSV import failed: HTTP ${response.status} ${response.statusText}`.trim());
            }
            const data = await response.json();
            if (!Array.isArray(data?.created) || !Array.isArray(data.updated)) {
                throw new Error('Invalid CSV import response');
            }
            result(data);
            mode(preview ? 'preview' : 'committed');
        } catch (err) {
            console.error(err);
            // A failed response does not tell us whether a commit reached the server.
            error(requestError);
            mode('verify');
        }
    }

    ko.applyBindings({
        header,
        constant_choice: constant,
        definition_choice: definition,
        mode,
        result,
        error,
        processingStatus,
        previewChanges() {
            // Keep the exact same column values for the subsequent commit.
            translations = JSON.stringify(entries.map(row => [row[constant().idx], row[definition().idx]]));
            return submit(true);
        },
        commitChanges() {
            return submit(false);
        },
    }, element);
}

const display = document.getElementById('file-display');
if (display) {
    initLanguageCsvImport(display, window.ko);
}

/**
 * @jest-environment jsdom
 */

/**
 * Types into a real CKEditor built from the shared Nation Notes preset, so an
 * editor upgrade that starts rewriting clinical text as it is typed fails here.
 *
 * Run with: npm run test:js -- tests/js/nncustom-config.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '../..');
const editorSrc = fs.readFileSync(
    path.join(root, 'node_modules/ckeditor5/dist/browser/ckeditor5.umd.js'),
    'utf8'
);
const presetSrc = fs.readFileSync(path.join(root, 'library/js/nncustom_config.js'), 'utf8');

/** Type one character at a time, as the text transformations expect. */
function type(editor, text) {
    editor.setData('');
    editor.model.change((writer) => {
        writer.setSelection(editor.model.document.getRoot(), 'end');
    });
    Array.from(text).forEach((character) => {
        editor.execute('insertText', { text: character });
    });
    return new DOMParser().parseFromString(editor.getData(), 'text/html').body.textContent;
}

describe('Nation Notes editor preset', () => {
    let editor;

    beforeAll(async () => {
        // jsdom has no layout, so it lacks the observers the editor's UI creates.
        window.ResizeObserver = class {
            observe() {}
            unobserve() {}
            disconnect() {}
        };
        // Run both as page scripts, so the UMD bundle sets window.CKEDITOR
        // instead of finding Jest's module object.
        window.eval(editorSrc);
        window.eval(presetSrc);

        const textarea = document.createElement('textarea');
        document.body.appendChild(textarea);
        editor = await window.CKEDITOR.ClassicEditor.create(
            textarea,
            window.oeCKEditorConfigs.defaultConfig
        );
    });

    afterAll(async () => {
        await editor.destroy();
    });

    test.each([
        'WBC <3 today',
        'cap refill <3 sec',
        '(see note 8) next',
        'D: today',
        'pain :/ worse',
    ])('keeps "%s" as typed', (text) => {
        expect(type(editor, text)).toBe(text);
    });

    test('still applies the other text transformations', () => {
        expect(type(editor, '1/2 tablet')).toBe('½ tablet');
    });
});

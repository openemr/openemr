/**
 * Unit tests for the webpack plugin that marks the compiled themes as UTF-8.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 * @jest-environment node
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const webpack = require('webpack');
const Utf8CssPlugin = require('../../webpack/plugins/utf8-css-plugin.js');

const BOM = [0xef, 0xbb, 0xbf];
const ICON = '.fa-pencil-alt{--fa:"\uf303"}';

let dir;

// Runs webpack with the given files emitted as assets, and returns the bytes written.
const build = (files) => new Promise((resolve, reject) => {
    fs.writeFileSync(path.join(dir, 'entry.js'), '');
    const emitFiles = {
        apply(compiler) {
            compiler.hooks.thisCompilation.tap('EmitFiles', (compilation) => {
                compilation.hooks.processAssets.tap('EmitFiles', () => {
                    for (const [name, text] of Object.entries(files)) {
                        compilation.emitAsset(name, new webpack.sources.RawSource(text));
                    }
                });
            });
        }
    };
    webpack({
        mode: 'development',
        devtool: false,
        context: dir,
        entry: './entry.js',
        output: { path: path.join(dir, 'out') },
        plugins: [new Utf8CssPlugin(), emitFiles]
    }, (err, stats) => {
        if (err || stats.hasErrors()) {
            reject(err || new Error(stats.toString()));
            return;
        }
        resolve(Object.fromEntries(Object.keys(files).map(
            (name) => [name, fs.readFileSync(path.join(dir, 'out', name))]
        )));
    });
});

beforeEach(() => {
    dir = fs.mkdtempSync(path.join(os.tmpdir(), 'utf8-css-'));
});

afterEach(() => {
    fs.rmSync(dir, { recursive: true, force: true });
});

test('CSS with icon characters starts with one BOM and is otherwise unchanged', async () => {
    const out = await build({ 'theme.css': ICON });
    expect([...out['theme.css'].subarray(0, 3)]).toEqual(BOM);
    expect(out['theme.css'].subarray(3).toString('utf8')).toBe(ICON);
});

test('CSS that already has a BOM does not get a second one', async () => {
    const out = await build({ 'theme.css': '\uFEFF' + ICON });
    expect(out['theme.css'].subarray(3).toString('utf8')).toBe(ICON);
});

test('plain ASCII CSS and other files are left alone', async () => {
    const out = await build({ 'plain.css': 'a{color:red}', 'notes.txt': ICON });
    expect(out['plain.css'].toString('utf8')).toBe('a{color:red}');
    expect(out['notes.txt'].toString('utf8')).toBe(ICON);
});

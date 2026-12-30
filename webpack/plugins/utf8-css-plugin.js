/**
 * Webpack plugin that marks the compiled themes as UTF-8.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

"use strict";

const BOM = "\uFEFF";

/**
 * Starts every emitted CSS file that has non-ASCII characters with a UTF-8 BOM.
 *
 * The compiled themes hold the Font Awesome icons as raw characters. Without a
 * BOM or @charset, a browser may read the file in another encoding, and the
 * icons show as text such as "ïŒƒ". strip-bom-loader removes the BOM Sass writes
 * because PostCSS runs after it, so this puts one back after the last CSS step.
 */
class Utf8CssPlugin {
  apply(compiler) {
    const { Compilation, sources } = compiler.webpack;

    compiler.hooks.compilation.tap("Utf8CssPlugin", (compilation) => {
      compilation.hooks.processAssets.tap(
        {
          name: "Utf8CssPlugin",
          // After the minimizer (PROCESS_ASSETS_STAGE_OPTIMIZE_SIZE).
          stage: Compilation.PROCESS_ASSETS_STAGE_SUMMARIZE,
        },
        (assets) => {
          for (const [name, source] of Object.entries(assets)) {
            if (!name.endsWith(".css")) continue;
            const css = source.source().toString();
            if (css.startsWith(BOM) || !/[\u0080-\uFFFF]/.test(css)) continue;
            compilation.updateAsset(
              name,
              new sources.ConcatSource(BOM, source)
            );
          }
        }
      );
    });
  }
}

module.exports = Utf8CssPlugin;

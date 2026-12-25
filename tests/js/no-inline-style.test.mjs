/**
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
/* eslint openemr/no-inline-style: off */

import { RuleTester } from "eslint";
import rule from "../../scripts/eslint/no-inline-style.mjs";

const tester = new RuleTester({ languageOptions: { ecmaVersion: "latest" } });
tester.run("no-inline-style", rule, {
    valid: [
        "'<div data-style=\"x\">'",
        "'[style=\"display:none\"]'",
        "'<div title=\" style=x\">'",
        "$(node).attr('style')",
    ],
    invalid: [
        { code: "'<div style=\"color:red\">'", errors: [{ messageId: "inlineStyle" }] },
        { code: "`<div style\\u003d\"color:red\">`", errors: [{ messageId: "inlineStyle" }] },
        { code: "`<div class=\"${name}\" style=\"color:red\">`", errors: [{ messageId: "inlineStyle" }] },
        { code: "`<tr${hidden ? ' style=\"display:none\"' : ''}>`", errors: [{ messageId: "inlineStyle" }] },
        { code: "html`<div style=\"color:red\">`", errors: [{ messageId: "inlineStyle" }] },
        { code: "'<div class=\"' + name + '\" style=\"color:red\">'", errors: [{ messageId: "inlineStyle" }] },
        { code: "$(node).attr('style', value)", errors: [{ messageId: "inlineStyle" }] },
    ],
});

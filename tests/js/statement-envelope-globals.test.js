/**
 * @jest-environment jsdom
 */

/**
 * Custom envelope measurements on the Billing globals screen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require("fs");
const path = require("path");

const source = fs.readFileSync(
    path.resolve(__dirname, "../../public/js/statement_envelope_globals.js"),
    "utf8"
);

const fields = [
    ["statement_env_height", "1"],
    ["statement_env_return_height", "1 in"],
    ["statement_env_return_width", "0.9525cm"],
    ["statement_env_return_left", "3cminch"],
    ["statement_env_return_bottom", "1cm\""],
    ["statement_env_to_height", "0x10"],
    ["statement_env_to_width", "2"],
    ["statement_env_to_left", "1 1/2"],
    ["statement_env_to_bottom", "4"]
];

function fieldRow(key) {
    return `<div class="row form-group" id="row-${key}">
        <input type="text" data-global="${key}" />
    </div>`;
}

function buildPage() {
    document.body.innerHTML = `
        <div class="row form-group" id="envelope-row">
            <select data-global="statement_envelope">
                <option value="none">None</option>
                <option value="custom" selected>Custom</option>
            </select>
        </div>
        <div class="row form-group" id="units-row">
            <select data-global="statement_env_units">
                <option value="in" selected>in</option>
                <option value="cm">cm</option>
            </select>
        </div>
        ${fields.map(([key]) => fieldRow(key)).join("")}
        <div class="row form-group" id="help-row">
            <div class="col-12">
                <div id="stmt-env-custom" class="mb-2 d-none">
                    <label for="statement_env_height">Envelope height</label>
                    <div id="stmt-env-slot-height"></div>
                    <div class="stmt-env-box"><label>Height</label><div id="stmt-env-slot-rh"></div></div>
                    <div class="stmt-env-box"><label>Width</label><div id="stmt-env-slot-rw"></div></div>
                    <div class="stmt-env-box"><label>From left</label><div id="stmt-env-slot-rl"></div></div>
                    <div class="stmt-env-box"><label>From bottom</label><div id="stmt-env-slot-rb"></div></div>
                    <div class="stmt-env-box"><label>Height</label><div id="stmt-env-slot-th"></div></div>
                    <div class="stmt-env-box"><label>Width</label><div id="stmt-env-slot-tw"></div></div>
                    <div class="stmt-env-box"><label>From left</label><div id="stmt-env-slot-tl"></div></div>
                    <div class="stmt-env-box"><label>From bottom</label><div id="stmt-env-slot-tb"></div></div>
                    <input type="radio" name="stmt_env_units_ui" value="in">
                    <input type="radio" name="stmt_env_units_ui" value="cm">
                </div>
            </div>
        </div>`;
}

function valueOf(key) {
    return document.querySelector(`[data-global="${key}"]`).value;
}

function init() {
    buildPage();
    fields.forEach(([key, value]) => {
        document.querySelector(`[data-global="${key}"]`).value = value;
    });
    window.eval(source);
    document.dispatchEvent(new Event("DOMContentLoaded"));
}

describe("statement envelope globals", () => {
    test("custom profile shows the panel and hides the separate field rows", () => {
        init();
        const panel = document.getElementById("stmt-env-custom");
        const envelope = document.querySelector("[data-global=\"statement_envelope\"]").closest(".row.form-group");
        expect(panel.classList.contains("d-none")).toBe(false);
        expect(envelope.nextElementSibling).toBe(panel);
        expect(document.getElementById("help-row").style.display).toBe("none");
        expect(document.getElementById("row-statement_env_height").style.display).toBe("none");
        expect(document.getElementById("stmt-env-slot-height").querySelector("input").value).toBe("1");
        expect(document.querySelector("input[name=\"stmt_env_units_ui\"][value=\"in\"]").checked).toBe(true);
    });

    test("switching to centimeters converts inches and leaves attached or malformed text", () => {
        init();
        document.querySelector("input[name=\"stmt_env_units_ui\"][value=\"cm\"]").dispatchEvent(new Event("change"));
        expect(valueOf("statement_env_units")).toBe("cm");
        expect(valueOf("statement_env_height")).toBe("2.54");
        expect(valueOf("statement_env_return_height")).toBe("2.54");
        expect(valueOf("statement_env_return_width")).toBe("0.9525cm");
        expect(valueOf("statement_env_return_left")).toBe("3cminch");
        expect(valueOf("statement_env_return_bottom")).toBe("1cm\"");
        expect(valueOf("statement_env_to_height")).toBe("0x10");
        expect(valueOf("statement_env_to_width")).toBe("5.08");
        expect(valueOf("statement_env_to_left")).toBe("3.81");
        expect(valueOf("statement_env_to_bottom")).toBe("10.16");
    });

    test("none hides the custom panel", () => {
        init();
        const select = document.querySelector("[data-global=\"statement_envelope\"]");
        select.value = "none";
        select.dispatchEvent(new Event("change"));
        expect(document.getElementById("stmt-env-custom").classList.contains("d-none")).toBe(true);
    });
});

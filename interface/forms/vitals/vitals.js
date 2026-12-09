/*
 * vitals_functions.js
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Parse a Vitals number written with a period as the decimal separator.
 * Reject partial numbers such as "39,2" or "12abc", which parseFloat would
 * read as 39 and 12.
 *
 * @param {string} value
 * @returns {number} the number, or NaN when the value is not entirely a number
 */
function parseVitalsNumber(value) {
    const trimmedValue = String(value).trim();
    return /^-?(?:\d+(?:\.\d*)?|\.\d+)$/.test(trimmedValue) ? Number(trimmedValue) : NaN;
}

/**
 * Parse a USA weight value, including the supported pounds#ounces format.
 * Reject partial numbers so validation, conversion and BMI calculation use the same value.
 *
 * @param {string} value
 * @returns {number} decimal pounds, or NaN when the value is malformed
 */
function parseUsWeightValue(value) {
    const trimmedValue = String(value).trim();
    const unsignedNumberPattern = /^(?:\d+(?:\.\d*)?|\.\d+)$/;

    if (trimmedValue.indexOf("#") < 0) {
        return parseVitalsNumber(trimmedValue);
    }

    const parts = trimmedValue.split("#").map((part) => part.trim());
    if (
        parts.length !== 2 ||
        !unsignedNumberPattern.test(parts[0]) ||
        !unsignedNumberPattern.test(parts[1])
    ) {
        return NaN;
    }

    const ounces = Number(parts[1]);
    if (ounces >= 16) {
        return NaN;
    }

    return Number(parts[0]) + ounces / 16;
}

(function(window, oeUI) {

    let translations = {};
    let webroot = null;

    /**
     * Validate a Vitals input against its configured numeric and warning ranges.
     *
     * @param {HTMLInputElement} element
     * @returns {{valid: boolean, warning: boolean}}
     */
    function validateVitalField(element) {
        let value = element.value.trim();
        let warningSpan = document.getElementById(element.id + '_warning');

        element.classList.remove('error', 'warning');
        if (warningSpan) {
            warningSpan.textContent = '';
        }

        if (value === '') {
            return { valid: true, warning: false };
        }

        let numValue = element.id === 'weight_input_usa'
            ? parseUsWeightValue(value)
            : parseVitalsNumber(value);

        if (isNaN(numValue)) {
            element.classList.add('error');
            return { valid: false, warning: false };
        }

        let min = parseFloat(element.dataset.min);
        let max = parseFloat(element.dataset.max);

        // A field whose range starts below zero, such as Celsius, leaves negatives to the range check.
        if (numValue < 0 && (isNaN(min) || min >= 0)) {
            element.classList.add('error');
            if (warningSpan) {
                warningSpan.textContent = vitalsTranslations['invalidNegative'] || '';
            }
            return { valid: false, warning: false };
        }

        let outOfRange = !isNaN(min) && !isNaN(max) && (numValue < min || numValue > max);
        if (outOfRange || !savedValueInUsaRange(element)) {
            element.classList.add('error');
            if (warningSpan) {
                warningSpan.textContent = vitalsTranslations['invalidRange'] || '';
            }
            return { valid: false, warning: false };
        }

        let warningMin = parseFloat(element.dataset.warningMin);
        let warningMax = parseFloat(element.dataset.warningMax);
        if (!isNaN(warningMin) && !isNaN(warningMax) && (numValue < warningMin || numValue > warningMax)) {
            element.classList.add('warning');
            if (warningSpan) {
                warningSpan.textContent = vitalsTranslations['outsideRange'] || '';
            }
            return { valid: true, warning: true };
        }

        return { valid: true, warning: false };
    }

    /**
     * Check the unrounded USA value a metric input saves against the USA range,
     * which the server enforces. A metric value at the edge of its range can
     * convert to one just outside, such as -17.78 °C to -0.004 °F, which the
     * USA box displays as a valid -0.00.
     *
     * @param {HTMLInputElement} element
     * @returns {boolean} true for USA inputs and for metric inputs with nothing saved
     */
    function savedValueInUsaRange(element) {
        if (element.dataset.system !== 'metric') {
            return true;
        }
        let usaInput = document.getElementById(element.dataset.targetInputConv || '');
        let saveInput = document.getElementById(element.dataset.targetInput || '');
        if (!usaInput || !saveInput || saveInput.value.trim() === '') {
            return true;
        }
        let saved = parseVitalsNumber(saveInput.value);
        let min = parseFloat(usaInput.dataset.min);
        let max = parseFloat(usaInput.dataset.max);
        if (isNaN(min) || isNaN(max)) {
            return true;
        }
        return saved >= min && saved <= max;
    }

    /**
     * Validate the visible feet/inches helper fields without accepting partial numbers.
     * Blank feet remains valid so inches-only entry such as 72 inches is supported.
     *
     * @param {HTMLInputElement} feetInput
     * @param {HTMLInputElement} inchesInput
     * @returns {boolean}
     */
    function validateHeightHelperInputs(feetInput, inchesInput) {
        let feetValue = feetInput.value.trim();
        let inchesValue = inchesInput.value.trim();
        let feetValid = feetValue === '' || /^\d+$/.test(feetValue);
        let inchesValid = inchesValue === '' || /^(?:\d+(?:\.\d*)?|\.\d+)$/.test(inchesValue);

        feetInput.classList.toggle('error', !feetValid);
        inchesInput.classList.toggle('error', !inchesValid);
        return feetValid && inchesValid;
    }

    /**
     * Validate the Vitals form, including the visible feet/inches helpers, before submit.
     *
     * @returns {boolean}
     */
    function vitalsFormSubmitted() {
        let vitalsForm = document.getElementById('vitalsForm');
        if (!vitalsForm) {
            return false;
        }

        // Rebuild the canonical total-inch height only after the helper UI has
        // initialized, so a missing dependency cannot clear an existing height.
        const helperWrapper = document.getElementById('height_input_usa_feet_inches');
        if (helperWrapper && !helperWrapper.hidden) {
            syncHeightTotalFromHelper();
        }

        let inputs = vitalsForm.querySelectorAll('input[data-min]');
        let hasErrors = false;

        inputs.forEach(function(input) {
            let result = validateVitalField(input);
            if (!result.valid) {
                hasErrors = true;
            }
        });

        let feetInput = document.getElementById('height_input_usa_feet');
        let inchesInput = document.getElementById('height_input_usa_inches');
        let totalInput = document.getElementById('height_input_usa');
        if (feetInput && inchesInput) {
            if (!validateHeightHelperInputs(feetInput, inchesInput)) {
                hasErrors = true;
            } else if (totalInput && totalInput.value.trim() !== '') {
                let heightValidation = validateVitalField(totalInput);
                if (!heightValidation.valid) {
                    feetInput.classList.add('error');
                    inchesInput.classList.add('error');
                    hasErrors = true;
                }
            }
        }

        if (hasErrors) {
            alert(vitalsTranslations['validateFailed']);
            return false;
        }

        return top.restoreSession();
    }

    /**
     * Convert a changed USA/metric Vitals input and update its stored counterpart.
     *
     * @param {Event} evt
     */
    function convInputElement(evt) {
        let node = evt.currentTarget;
        if (!node) {
            console.error("Missing node from event");
            return;
        }
        let system = node.dataset.system || "usa";
        let unit = node.dataset.unit || "";
        let targetSaveUnit = node.dataset.targetInput || "";
        let targetInputConv = node.dataset.targetInputConv || "";
        let precision = vitalsGetPrecision(node, 2);

        // we need to convert the value and store the original value in the hidden input field that we end up saving

        // we then need to show a two digit representation of the value
        let value = node.value;
        let inputSave = document.getElementById(targetSaveUnit);
        if (!inputSave) {
            console.error("Failed to find node with data-target-input of ", targetSaveUnit);
            return;
        }
        let inputConv = document.getElementById(targetInputConv);
        if (!inputConv) {
            console.error("Failed to find node with data-target-input-conv of ", targetInputConv);
            return;
        }

        let convValue = value.trim() === "" ? NaN : convUnit(system, unit, value);
        if (isNaN(convValue)) {
            // Blank or malformed: clear both so no stale or partial value is shown or posted.
            // validateVitalField() marks malformed input and blocks the submit.
            inputSave.value = "";
            inputConv.value = "";
        } else {
            inputConv.value = convValue.toFixed(precision);
            // The form saves every value in USA units. Save the parsed number rather
            // than the typed text, so pounds#ounces reaches the server as decimal pounds.
            let savedValue = convValue;
            if (system === "usa") {
                savedValue = unit === "lbs" ? parseUsWeightValue(value) : parseVitalsNumber(value);
            }
            inputSave.value = String(savedValue);
        }

        if (targetSaveUnit == "weight_input" || targetSaveUnit == "height_input") {
            calculateBMI();
        }
    }

    /**
     * Populate the feet/inches helpers from OpenEMR's authoritative total-inch field.
     */
    function syncHeightHelperFromTotal() {
        let totalInput = document.getElementById('height_input_usa');
        let feetInput = document.getElementById('height_input_usa_feet');
        let inchesInput = document.getElementById('height_input_usa_inches');
        if (!totalInput || !feetInput || !inchesInput) {
            return;
        }

        let total = parseFloat(totalInput.value);
        if (isNaN(total) || total < 0) {
            feetInput.value = '';
            inchesInput.value = '';
            return;
        }

        total = Math.round(total * 100) / 100;
        let feet = Math.floor(total / 12);
        let inches = Math.round((total - (feet * 12)) * 100) / 100;
        if (inches >= 12) {
            feet += 1;
            inches = 0;
        }

        feetInput.value = feet > 0 ? String(feet) : '';
        inchesInput.value = String(inches);
        validateHeightHelperInputs(feetInput, inchesInput);
    }

    /**
     * Convert the visible feet/inches helpers back to the authoritative total-inch field.
     */
    function syncHeightTotalFromHelper() {
        let totalInput = document.getElementById('height_input_usa');
        let feetInput = document.getElementById('height_input_usa_feet');
        let inchesInput = document.getElementById('height_input_usa_inches');
        if (!totalInput || !feetInput || !inchesInput) {
            return;
        }

        let feetValue = feetInput.value.trim();
        let inchesValue = inchesInput.value.trim();
        if (feetValue === '' && inchesValue === '') {
            validateHeightHelperInputs(feetInput, inchesInput);
            const hadHeight = totalInput.value.trim() !== '';
            totalInput.value = '';
            if (hadHeight) {
                totalInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
            return;
        }

        if (!validateHeightHelperInputs(feetInput, inchesInput)) {
            // Do not leave a previously valid canonical height active after malformed helper input.
            totalInput.value = '';
            totalInput.dispatchEvent(new Event('change', { bubbles: true }));
            return;
        }

        let feet = feetValue === '' ? 0 : Number(feetValue);
        let inches = inchesValue === '' ? 0 : Number(inchesValue);
        let total = Math.round(((feet * 12) + inches) * 100) / 100;
        let current = parseFloat(totalInput.value);
        if (!isNaN(current) && Math.round(current * 100) / 100 === total) {
            // Unchanged: keep the stored height as it is (it may hold more than two decimals).
            return;
        }
        totalInput.value = String(total);
        let validation = validateVitalField(totalInput);
        feetInput.classList.toggle('error', !validation.valid);
        inchesInput.classList.toggle('error', !validation.valid);
        totalInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /**
     * Initialize the optional feet/inches UI while retaining total inches as the stored value.
     */
    function initHeightFeetInches() {
        let wrapper = document.getElementById('height_input_usa_feet_inches');
        let totalInput = document.getElementById('height_input_usa');
        let feetInput = document.getElementById('height_input_usa_feet');
        let inchesInput = document.getElementById('height_input_usa_inches');
        if (!wrapper || !totalInput || !feetInput || !inchesInput) {
            return;
        }

        syncHeightHelperFromTotal();
        wrapper.hidden = false;
        totalInput.classList.add('vitals-height-total-inches-hidden');

        feetInput.addEventListener('input', syncHeightTotalFromHelper);
        inchesInput.addEventListener('input', syncHeightTotalFromHelper);

        let metricInput = document.getElementById('height_input_metric');
        if (metricInput) {
            metricInput.addEventListener('change', syncHeightHelperFromTotal);
        }
    }

    /**
     * Attach Vitals form validation, conversion, helper, and live BMI event handlers.
     */
    function initDOMEvents() {
        let vitalsForm = document.getElementById('vitalsForm');
        if (!vitalsForm) {
            console.error("Failed to find vitalsForm DOM Node");
            return;
        }
        document.getElementById('vitalsForm').addEventListener('submit', function(event) {
            if (!vitalsFormSubmitted()) {
                event.preventDefault(); // stop the form from submitting
                let firstErrorElement = document.querySelector('.error');
                if (firstErrorElement) {
                    firstErrorElement.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                return false;
            }
        });

        // we want to setup our reason code widgets
        if (oeUI.reasonCodeWidget) {
            oeUI.reasonCodeWidget.init(webroot);
        } else {
            console.error("Missing required dependency reason-code-widget");
            return;
        }

        let vitalsConvInputs = vitalsForm.querySelectorAll(".vitals-conv-unit");
        vitalsConvInputs.forEach(function(node) {
            node.addEventListener('change', convInputElement);
            node.addEventListener('change', function(evt) {
                validateVitalField(evt.currentTarget);
                // Also validate the counterpart conversion field
                let targetConvId = evt.currentTarget.dataset.targetInputConv;
                if (targetConvId) {
                    let counterpart = document.getElementById(targetConvId);
                    if (counterpart && counterpart.dataset.min) {
                        validateVitalField(counterpart);
                    }
                }
            });
        });

        initHeightFeetInches();

        let weightInput = document.getElementById('weight_input_usa');
        if (weightInput) {
            weightInput.addEventListener('input', calculateBMI);
        }

        // Real-time validation for non-conversion inputs
        let vitalsValidatedInputs = vitalsForm.querySelectorAll('input[data-min]:not(.vitals-conv-unit)');
        vitalsValidatedInputs.forEach(function(node) {
            node.addEventListener('change', function(evt) {
                validateVitalField(evt.currentTarget);
            });
        });
    }

    /**
     * Initialize the Vitals JavaScript module.
     *
     * @param {string} webRootParam
     * @param {Object} vitalsTranslations
     */
    function init(webRootParam, vitalsTranslations) {
        webroot = webRootParam;
        translations = vitalsTranslations;
        window.document.addEventListener("DOMContentLoaded", initDOMEvents);
    }

    let vitalsForm = {
        "init": init
    };
    window.vitalsForm = vitalsForm;
})(window, window.oeUI || {});

function vitalsGetPrecision(node, defaultValue) {
    defaultValue = defaultValue || 2;
    let precision = parseInt(node.dataset.precision || defaultValue);
    precision = !isNaN(precision) ? precision : defaultValue;
    return precision;
}

// TODO: we need to move all of these functions into the anonymous function and connect the events via event listeners
function convUnit(system, unit, value)
{
    if (unit == 'kg' || unit == 'lbs')
    {
        if (system == 'metric')
        {
            return convKgtoLb(value);
        }
        else
        {
            return convLbtoKg(value);
        }
    }

    if (unit == 'in' || unit == 'cm')
    {
        if (system == 'metric')
        {
            return convCmtoIn(value);
        }
        else
        {
            return convIntoCm(value);
        }
    }

    if (unit == 'C' || unit=='F')
    {
        if (system == 'metric')
        {
            return convCtoF(value);
        }
        else
        {
            return convFtoC(value);
        }
    }
}

/*
 * Each conversion returns NaN for blank or malformed input, so the caller
 * never shows or saves a number the user did not type.
 */
function convLbtoKg(value) {
    return parseUsWeightValue(value) * 0.45359237;
}

function convKgtoLb(value) {
    return parseVitalsNumber(value) / 0.45359237;
}

function convIntoCm(value) {
    return parseVitalsNumber(value) * 2.54;
}

function convCmtoIn(value) {
    return parseVitalsNumber(value) / 2.54;
}

function convFtoC(value) {
    return (parseVitalsNumber(value) - 32) * 5 / 9;
}

function convCtoF(value) {
    return parseVitalsNumber(value) * 9 / 5 + 32;
}

function calculateBMI() {
    var bmi = 0;
    let bmiNode = document.getElementById("BMI_input");
    if (!bmiNode) {
        console.error("Failed to find node with id BMI_input");
        return;
    }

    let precision = vitalsGetPrecision(bmiNode, 2);

    let heightNode = document.getElementById("height_input_usa");
    if (!heightNode) {
        console.error("Failed to find node with id height_input_usa");
        return;
    }
    let weightNode = document.getElementById("weight_input_usa");
    if (!weightNode) {
        console.error("Failed to find node with id weight_input_usa");
        return;
    }
    var height = parseFloat(heightNode.value);
    var weight = parseUsWeightValue(weightNode.value);
    if (isNaN(height) || height <= 0 || isNaN(weight) || weight <= 0) {
        bmiNode.value = "";
    }
    else if((height == parseFloat(height)) && (weight == parseFloat(weight))) {
        bmi = weight/height/height*703;
        bmi = bmi.toFixed(precision);
        bmiNode.value = bmi;
    }
    else {
        bmiNode.value = "";
    }
}

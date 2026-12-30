/**
 * @jest-environment jsdom
 */

/**
 * Vitals USA/metric unit conversion tests.
 *
 * Covers pounds#ounces weights converting to kilograms and saving as decimal
 * pounds, and malformed numbers such as decimal commas ("39,2") being refused
 * instead of converted to a wrong value or leaving a stale saved value behind.
 *
 * Run with: npm run test:js -- tests/js/vitals-unit-conversion.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../interface/forms/vitals/vitals.js'),
    'utf8'
);

function convInputs(name, unit, saved, savedMetric, ranges) {
    const usa = `data-min="${ranges.min}" data-max="${ranges.max}"`;
    const metric = `data-min="${ranges.metricMin}" data-max="${ranges.metricMax}"`;
    return `
        <input type="hidden" id="${name}_input" name="${name}" value="${saved}" />
        <input type="text" class="vitals-conv-unit" id="${name}_input_usa" value="${saved}"
            data-system="usa" data-unit="${unit}" data-target-input="${name}_input"
            data-target-input-conv="${name}_input_metric" ${usa} />
        <input type="text" class="vitals-conv-unit" id="${name}_input_metric" value="${savedMetric}"
            data-system="metric" data-unit="${unit}" data-target-input="${name}_input"
            data-target-input-conv="${name}_input_usa" ${metric} />`;
}

function buildForm({ weight = '', weightKg = '', temperature = '', temperatureC = '' } = {}) {
    document.body.innerHTML = `
        <form id="vitalsForm">
            ${convInputs('weight', 'lbs', weight, weightKg, { min: 0, max: 2000, metricMin: 0, metricMax: 910 })}
            ${convInputs('temperature', 'F', temperature, temperatureC, { min: 0, max: 120, metricMin: -17.8, metricMax: 48.9 })}
            <input type="hidden" id="height_input_usa" value="" />
            <input type="text" id="BMI_input" name="BMI" value="" data-precision="2" />
        </form>`;
}

function initVitals() {
    window.oeUI = { reasonCodeWidget: { init: jest.fn() } };
    window.vitalsTranslations = {};
    window.restoreSession = () => true;
    window.alert = jest.fn();
    window.Element.prototype.scrollIntoView = jest.fn();
    window.eval(source);
    window.vitalsForm.init('', {});
    document.dispatchEvent(new Event('DOMContentLoaded'));
}

function change(id, value) {
    const el = document.getElementById(id);
    el.value = value;
    el.dispatchEvent(new Event('change', { bubbles: true }));
}

function submitForm() {
    const event = new Event('submit', { bubbles: true, cancelable: true });
    document.getElementById('vitalsForm').dispatchEvent(event);
    return event;
}

const val = (id) => document.getElementById(id).value;

describe('vitals unit conversion', () => {
    beforeEach(() => {
        jest.spyOn(console, 'error').mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    describe('number parsing', () => {
        beforeAll(() => {
            buildForm();
            initVitals();
        });

        test.each([
            ['39.2', 39.2],
            [' 7 ', 7],
            ['.5', 0.5],
            ['-3', -3],
        ])('parseVitalsNumber(%p) is %p', (input, expected) => {
            expect(window.parseVitalsNumber(input)).toBe(expected);
        });

        test.each(['39,2', '12abc', '1.2.3', '', '#'])('parseVitalsNumber(%p) is NaN', (input) => {
            expect(window.parseVitalsNumber(input)).toBeNaN();
        });

        test.each([
            ['9#15', 9.9375],
            ['5.5#4', 5.75],
            ['5 # 0', 5],
            ['150', 150],
        ])('parseUsWeightValue(%p) is %p pounds', (input, expected) => {
            expect(window.parseUsWeightValue(input)).toBe(expected);
        });

        test.each(['5#16', '5#32', '5#-7', '150,5', '5#4#1'])('parseUsWeightValue(%p) is NaN', (input) => {
            expect(window.parseUsWeightValue(input)).toBeNaN();
        });
    });

    describe('conversion functions', () => {
        beforeAll(() => {
            buildForm();
            initVitals();
        });

        test('pounds#ounces converts to kilograms, not pounds', () => {
            expect(window.convLbtoKg('9#15')).toBeCloseTo(4.5076, 4);
        });

        test.each([
            ['convLbtoKg', '150', 68.0389],
            ['convKgtoLb', '3.65', 8.0469],
            ['convIntoCm', '70', 177.8],
            ['convCmtoIn', '177.8', 70],
            ['convFtoC', '98.6', 37],
            ['convCtoF', '39.2', 102.56],
            ['convFtoC', '0', -17.7778],
            ['convCtoF', '0', 32],
        ])('%s(%p) is %p', (fn, input, expected) => {
            expect(window[fn](input)).toBeCloseTo(expected, 4);
        });

        test.each([
            ['convLbtoKg', '150,5'],
            ['convKgtoLb', '3,65'],
            ['convIntoCm', '70,5'],
            ['convCmtoIn', '177,8'],
            ['convFtoC', '98,6'],
            ['convCtoF', '39,2'],
        ])('%s(%p) is NaN', (fn, input) => {
            expect(window[fn](input)).toBeNaN();
        });
    });

    describe('form inputs', () => {
        test('pounds#ounces shows kilograms and saves decimal pounds', () => {
            buildForm();
            initVitals();
            change('weight_input_usa', '9#15');
            expect(val('weight_input_metric')).toBe('4.51');
            expect(val('weight_input')).toBe('9.9375');
            expect(submitForm().defaultPrevented).toBe(false);
        });

        test('a metric temperature saves the converted Fahrenheit value', () => {
            buildForm({ temperature: '98.6' });
            initVitals();
            change('temperature_input_metric', '39.2');
            expect(val('temperature_input_usa')).toBe('102.56');
            expect(Number(val('temperature_input'))).toBeCloseTo(102.56, 4);
        });

        test('a decimal comma in Celsius clears the old temperature and blocks the submit', () => {
            buildForm({ temperature: '98.6' });
            initVitals();
            change('temperature_input_metric', '39,2');
            expect(val('temperature_input')).toBe('');
            expect(val('temperature_input_usa')).toBe('');
            const event = submitForm();
            expect(event.defaultPrevented).toBe(true);
            expect(window.alert).toHaveBeenCalled();
            expect(document.getElementById('temperature_input_metric').classList).toContain('error');
        });

        test('a decimal comma in kilograms saves no weight and blocks the submit', () => {
            buildForm({ weight: '150' });
            initVitals();
            change('weight_input_metric', '3,65');
            expect(val('weight_input')).toBe('');
            expect(val('weight_input_usa')).toBe('');
            expect(submitForm().defaultPrevented).toBe(true);
        });

        test('more than 15 ounces blocks the submit', () => {
            buildForm();
            initVitals();
            change('weight_input_usa', '5#16');
            expect(val('weight_input')).toBe('');
            expect(submitForm().defaultPrevented).toBe(true);
        });

        test('0 °F converts to a negative Celsius value and still submits', () => {
            buildForm();
            initVitals();
            change('temperature_input_usa', '0');
            expect(val('temperature_input_metric')).toBe('-17.78');
            expect(submitForm().defaultPrevented).toBe(false);
        });

        test('an edit form with a saved temperature of 0 submits without changes', () => {
            // The edit form renders a stored 0 °F as -17.78 in the Celsius box.
            buildForm({ temperature: '0.00', temperatureC: '-17.78' });
            initVitals();
            expect(submitForm().defaultPrevented).toBe(false);
        });

        test('a Celsius value below the range blocks the submit', () => {
            buildForm();
            initVitals();
            change('temperature_input_metric', '-20');
            expect(submitForm().defaultPrevented).toBe(true);
            expect(document.getElementById('temperature_input_metric').classList).toContain('error');
        });

        test('a Celsius value that saves just below 0 °F blocks the submit', () => {
            // -17.78 °C converts to -0.004 °F, which the USA box shows as -0.00.
            buildForm();
            initVitals();
            change('temperature_input_metric', '-17.78');
            expect(Number(val('temperature_input'))).toBeLessThan(0);
            expect(submitForm().defaultPrevented).toBe(true);
            expect(document.getElementById('temperature_input_metric').classList).toContain('error');
        });

        test('a Celsius value that saves at or above 0 °F submits', () => {
            buildForm();
            initVitals();
            change('temperature_input_metric', '-17.77');
            expect(submitForm().defaultPrevented).toBe(false);
        });

        test('a negative weight is still refused', () => {
            buildForm();
            initVitals();
            change('weight_input_metric', '-1');
            expect(submitForm().defaultPrevented).toBe(true);
            expect(document.getElementById('weight_input_metric').classList).toContain('error');
        });

        test('clearing a value clears its saved and converted fields', () => {
            buildForm({ weight: '150' });
            initVitals();
            change('weight_input_usa', '');
            expect(val('weight_input')).toBe('');
            expect(val('weight_input_metric')).toBe('');
            expect(submitForm().defaultPrevented).toBe(false);
        });
    });
});

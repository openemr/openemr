/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const ko = require('knockout');

const tabs = path.resolve(__dirname, '../../interface/main/tabs/js');

test.each(['patient', 'therapy_group'])('publishes a complete encounter list for %s', type => {
    const current = { encounterArray: ko.observableArray([]), selectedEncounterID: ko.observable('7') };
    const other = { encounterArray: ko.observableArray([]) };
    const otherChanged = jest.fn();
    other.encounterArray.subscribe(otherChanged);
    const data = {
        patient: () => type === 'patient' ? current : other,
        therapy_group: () => type === 'therapy_group' ? current : other
    };
    const context = vm.createContext({ ko, app_view_model: { application_data: data } });
    for (const file of [type + '_data_view_model.js', 'frame_proxies.js']) {
        vm.runInContext(fs.readFileSync(path.join(tabs, file), 'utf8'), context);
    }
    context.attendant_type = type;
    const replace = context.left_nav.setPatientEncounter;
    const notifications = [];
    current.encounterArray.subscribe(items => notifications.push(items.length));

    replace(['7'], ['2026-01-01'], ['Visit']);
    const ids = Array.from({ length: 201 }, (_, i) => String(201 - i));
    const dates = ids.map((_, i) => i % 2 ? '2026-01-02' : '2026-01-03');
    const categories = ids.map((_, i) => i % 2 ? 'Visit' : 'Follow-up');
    replace(ids, dates, categories);
    expect(notifications).toEqual([1, 201]);
    expect(current.encounterArray().map(item => [item.id(), item.date(), item.category()]))
        .toEqual(ids.map((id, i) => [id, dates[i], categories[i]]));
    expect(current.selectedEncounterID()).toBe('7');

    replace([], [], []);
    replace([], [], []);
    expect(notifications).toEqual([1, 201, 0]);
    expect(otherChanged).not.toHaveBeenCalled();
});

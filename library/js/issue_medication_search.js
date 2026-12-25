/**
 * Medication terminology search on the issue form (interface/patient_file/summary/add_edit_issue.php).
 *
 * The form asks find_code_dynamic_ajax.php for the rows that contain the search term; this reads those rows,
 * drops duplicates and puts the best matches first: exact, then starts with, then a word or bracketed start,
 * then anywhere. The ranking and the code-selection rules need no DOM so that they can be tested
 * (tests/js/issue-medication-search.test.js); init() wires the widget that the Twig partial
 * templates/patient/issues/medication_search.html.twig renders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

var issueMedicationSearch = (function () {
    const WRAP_ID = 'issue_medication_search_wrap';

    /**
     * One row of the DataTables reply of find_code_dynamic_ajax.php to {code, codeType, description}, or null.
     */
    const parseResult = function (row) {
        if (!row || typeof row.DT_RowId !== 'string' || row.DT_RowId.indexOf('CID|') !== 0) {
            return null;
        }

        let payload = null;
        try {
            payload = JSON.parse(row.DT_RowId.substring(4));
        } catch (error) {
            console.error('Unable to parse OpenEMR code-search result', error);
            return null;
        }

        if (payload === null || typeof payload !== 'object' || Array.isArray(payload)) {
            return null;
        }

        const code = payload.code !== undefined ? String(payload.code).split('|')[0] : '';
        const description = payload.description !== undefined && payload.description !== null ? String(payload.description) : '';
        const codeType = payload.codetype ? String(payload.codetype) : '';

        if (!code || !description || !codeType) {
            return null;
        }

        return {
            code: code,
            codeType: codeType,
            description: description
        };
    };

    /**
     * How well a result matches the term: higher is better, 0 = no match.
     */
    const scoreResult = function (item, term) {
        const description = item.description.toLowerCase();
        const query = term.trim().toLowerCase();

        if (!query) {
            return 0;
        }
        if (description === query) {
            return 1000;
        }
        if (description.startsWith(query)) {
            return 950;
        }
        if (description.includes('[' + query) || description.includes('(' + query)) {
            return 925;
        }

        const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const boundary = new RegExp('(^|[^a-z0-9])' + escaped, 'i');
        if (boundary.test(description)) {
            return 900;
        }
        if (description.includes(query)) {
            return 500;
        }
        return 0;
    };

    /**
     * Parse, drop duplicate code type + code pairs, order by score then description, and keep the best `limit`.
     */
    const rankResults = function (rows, term, limit) {
        const seen = new Set();
        const items = rows
            .map(parseResult)
            .filter((item) => item !== null)
            .filter(function (item) {
                const key = item.codeType + ':' + item.code;
                if (seen.has(key)) {
                    return false;
                }
                seen.add(key);
                return true;
            });

        items.sort(function (a, b) {
            const scoreDifference = scoreResult(b, term) - scoreResult(a, term);
            if (scoreDifference !== 0) {
                return scoreDifference;
            }
            return a.description.localeCompare(b.description);
        });

        return items.slice(0, limit);
    };

    /**
     * The code type of a selected-codes value such as "RXCUI:202488", or '' when there is none.
     */
    const codeTypeOf = function (value) {
        const text = String(value);
        const colon = text.indexOf(':');
        return colon === -1 ? '' : text.substring(0, colon);
    };

    const isMedicationCodeType = function (codeType, allMedicationCodeTypes) {
        return allMedicationCodeTypes.includes(codeType);
    };

    /**
     * What picking a code in the selector popup does. Only a drug or clinical-term code, picked while the
     * medication search is shown, replaces the earlier medication coding and sets the title; any other code
     * (a diagnosis, for example) is appended and the title is filled only when it is still empty.
     */
    const planCodeSelection = function (state) {
        const medication = state.medicationMode === true
            && isMedicationCodeType(state.codeType, state.allMedicationCodeTypes);
        return {
            replaceMedicationCodes: medication,
            setTitle: medication || state.titleIsEmpty === true,
            syncSearchBox: medication
        };
    };

    /**
     * The query string find_code_dynamic_ajax.php expects for a DataTables code search.
     */
    const buildSearchQuery = function (codeType, term, csrfToken) {
        return new URLSearchParams({
            what: 'codes',
            codetype: codeType,
            sSearch: term,
            iDisplayStart: '0',
            iDisplayLength: '500',
            sEcho: '1',
            iSortingCols: '1',
            iSortCol_0: '1',
            sSortDir_0: 'asc',
            bSortable_1: 'true',
            csrf_token_form: csrfToken
        }).toString();
    };

    /**
     * The code systems the selector popup offers: the chosen database first, then the other selectable ones.
     */
    const selectorCodeTypes = function (codeType, allSelectableCodeTypes) {
        return [codeType].concat(allSelectableCodeTypes.filter((item) => item !== codeType));
    };

    /**
     * Show the medication search for a medication issue and the stock list of titles for every other type.
     * The index of the medication issue type is in the data-medication-issue-type-index attribute of the widget.
     */
    const showFor = function (issueTypeIndex) {
        const standardTitles = document.getElementById('standard_issue_titles');
        const wrap = document.getElementById(WRAP_ID);
        const isMedicationIssue = wrap !== null
            && wrap.dataset.medicationIssueTypeIndex !== undefined
            && String(issueTypeIndex) === wrap.dataset.medicationIssueTypeIndex;
        if (standardTitles) {
            standardTitles.style.display = isMedicationIssue ? 'none' : '';
        }
        if (wrap) {
            wrap.style.display = isMedicationIssue ? '' : 'none';
        }
        if (isMedicationIssue) {
            document.getElementById('row_titles').style.display = '';
        }
    };

    const readList = function (text) {
        try {
            const value = JSON.parse(text || '[]');
            return Array.isArray(value) ? value.map(String) : [];
        } catch (error) {
            return [];
        }
    };

    /**
     * Wire the widget. Returns {onCodeSelected, openCodeSelector}, which the page calls from its globals.
     *
     * @param {{form: HTMLFormElement, addSelectedCode: Function, updateDiagnosisFromSelectedCodes: Function,
     *          onAddCode: Function, dlgopen: Function}} page the form and the page functions this widget uses
     */
    const init = function (page) {
        const wrap = document.getElementById(WRAP_ID);
        const input = document.getElementById('issue_medication_search_input');
        const database = document.getElementById('issue_medication_database');
        const results = document.getElementById('issue_medication_search_results');
        const form = page.form;

        const config = wrap ? wrap.dataset : {};
        const medicationCodeTypes = readList(config.medicationCodeTypes);
        const allMedicationCodeTypes = readList(config.allMedicationCodeTypes);
        const allSelectableCodeTypes = readList(config.allSelectableCodeTypes);
        const messages = (function () {
            try {
                return JSON.parse(config.messages || '{}');
            } catch (error) {
                return {};
            }
        })();

        let timer = null;
        let request = null;
        let items = [];
        let activeIndex = -1;

        const medicationMode = () => wrap !== null && wrap.style.display !== 'none';
        const databaseValue = () => (database ? database.value : '');

        const hideResults = function () {
            if (results) {
                results.innerHTML = '';
                results.style.display = 'none';
            }
            items = [];
            activeIndex = -1;
        };

        const cancelSearch = function () {
            clearTimeout(timer);
            timer = null;
            if (request) {
                request.abort();
                request = null;
            }
        };

        const removeExistingMedicationCodes = function () {
            const options = form.elements.form_selected_codes.options;
            for (let i = options.length - 1; i >= 0; --i) {
                if (isMedicationCodeType(codeTypeOf(options[i].value), allMedicationCodeTypes)) {
                    form.elements.form_selected_codes.remove(i);
                }
            }
            page.updateDiagnosisFromSelectedCodes();
        };

        const renderResults = function (found) {
            results.innerHTML = '';
            items = found;
            activeIndex = -1;

            if (!found.length) {
                const empty = document.createElement('div');
                empty.className = 'px-3 py-2 text-muted';
                empty.textContent = messages.noResults || '';
                results.appendChild(empty);
                results.style.display = 'block';
                return;
            }

            found.forEach(function (item, index) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'dropdown-item issue-medication-result';
                button.dataset.index = String(index);

                const description = document.createElement('div');
                description.textContent = item.description;
                button.appendChild(description);

                const code = document.createElement('small');
                code.className = 'text-muted';
                code.textContent = item.codeType + ' ' + item.code;
                button.appendChild(code);

                // Keep the focus in the search box on a mouse press; the choice is made on click, so that
                // Enter and Space on a focused result work too.
                button.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                });
                button.addEventListener('click', function () {
                    chooseResult(index);
                });

                results.appendChild(button);
            });

            results.style.display = 'block';
        };

        const setActiveResult = function (index) {
            const buttons = Array.from(results.querySelectorAll('.issue-medication-result'));
            if (!buttons.length) {
                activeIndex = -1;
                return;
            }
            if (index < 0) {
                index = buttons.length - 1;
            } else if (index >= buttons.length) {
                index = 0;
            }
            buttons.forEach((button) => button.classList.remove('active'));
            buttons[index].classList.add('active');
            buttons[index].scrollIntoView({block: 'nearest'});
            activeIndex = index;
        };

        function chooseResult(index) {
            const item = items[index];
            if (!item) {
                return;
            }

            // One medication coding is primary for this issue: drop the earlier medication and clinical-term
            // codes (also those of a code system deactivated since) and keep unrelated codes.
            removeExistingMedicationCodes();

            form.elements.form_title.value = item.description;
            form.elements.form_title_id.value = '';
            page.addSelectedCode(
                item.codeType + ':' + item.code,
                item.codeType + ':' + item.code + ' (' + item.description + ')'
            );

            input.value = item.description;
            hideResults();
        }

        const runSearch = function () {
            const codeType = databaseValue();
            if (!input || !codeType) {
                hideResults();
                return;
            }

            const term = input.value.trim();
            if (term.length < 2) {
                hideResults();
                return;
            }

            const controller = new AbortController();
            request = controller;
            const url = config.ajaxUrl + '?' + buildSearchQuery(codeType, term, config.csrfToken || '');

            fetch(url, {signal: controller.signal, credentials: 'same-origin', headers: {Accept: 'application/json'}})
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }
                    return response.json();
                })
                .then(function (data) {
                    if (input.value.trim() !== term || databaseValue() !== codeType) {
                        return;
                    }
                    const rows = data && Array.isArray(data.aaData) ? data.aaData : [];
                    renderResults(rankResults(rows, term, 25));
                })
                .catch(function (error) {
                    if (error && error.name !== 'AbortError') {
                        console.error('Medication search failed', error);
                        hideResults();
                    }
                })
                .finally(function () {
                    if (request === controller) {
                        request = null;
                    }
                });
        };

        const scheduleSearch = function () {
            cancelSearch();
            hideResults();
            timer = setTimeout(runSearch, 250);
        };

        const onCodeSelected = function (codeType, code, description) {
            const plan = planCodeSelection({
                medicationMode: medicationMode(),
                codeType: codeType,
                allMedicationCodeTypes: allMedicationCodeTypes,
                titleIsEmpty: form.elements.form_title.value === ''
            });

            if (plan.replaceMedicationCodes) {
                removeExistingMedicationCodes();
            }

            const codeKey = codeType + ':' + code;
            page.addSelectedCode(codeKey, codeKey + ' (' + description + ')');

            if (plan.syncSearchBox) {
                // A search that finished while the popup was open must not offer its results over this choice.
                cancelSearch();
                hideResults();
                if (database && Array.from(database.options).some((option) => option.value === codeType)) {
                    database.value = codeType;
                }
                if (input) {
                    input.value = description;
                }
                form.elements.form_title_id.value = '';
            }
            if (plan.setTitle) {
                form.elements.form_title.value = description;
            }
        };

        const openCodeSelector = function () {
            if (!medicationMode()) {
                page.onAddCode();
                return;
            }

            const codeType = databaseValue();
            if (!codeType) {
                // No active drug or clinical-term code system: the diagnosis codes are still selectable.
                page.onAddCode();
                return;
            }

            // select_codes.php shows a dropdown whenever codetype lists more than one code system: the selected
            // database goes first so that the popup opens there.
            page.dlgopen(
                config.selectCodesUrl + encodeURIComponent(selectorCodeTypes(codeType, allSelectableCodeTypes).join(',')),
                '_blank',
                985,
                800,
                '',
                messages.selectCodes || ''
            );
        };

        if (wrap && input && database && input.dataset.issueMedicationInitialized !== '1') {
            input.dataset.issueMedicationInitialized = '1';

            // When editing, preserve an existing medication terminology selection.
            const existing = Array.from(form.elements.form_selected_codes.options)
                .map((option) => codeTypeOf(option.value))
                .find((codeType) => medicationCodeTypes.includes(codeType));
            if (existing) {
                database.value = existing;
            }

            input.addEventListener('input', scheduleSearch);
            input.addEventListener('keydown', function (event) {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    setActiveResult(activeIndex + 1);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    setActiveResult(activeIndex - 1);
                } else if (event.key === 'Enter' && activeIndex >= 0) {
                    event.preventDefault();
                    chooseResult(activeIndex);
                } else if (event.key === 'Escape') {
                    // A search still on its way must not bring the dropdown back after the user closed it.
                    cancelSearch();
                    hideResults();
                }
            });

            database.addEventListener('change', function () {
                cancelSearch();
                hideResults();
                if (input.value.trim().length >= 2) {
                    timer = setTimeout(runSearch, 250);
                }
            });

            document.addEventListener('mousedown', function (event) {
                if (!wrap.contains(event.target)) {
                    cancelSearch();
                    hideResults();
                }
            });
        }

        return {onCodeSelected: onCodeSelected, openCodeSelector: openCodeSelector};
    };

    return {
        parseResult: parseResult,
        scoreResult: scoreResult,
        rankResults: rankResults,
        codeTypeOf: codeTypeOf,
        isMedicationCodeType: isMedicationCodeType,
        planCodeSelection: planCodeSelection,
        buildSearchQuery: buildSearchQuery,
        selectorCodeTypes: selectorCodeTypes,
        showFor: showFor,
        init: init
    };
})();

if (typeof module !== 'undefined' && module.exports) {
    module.exports = issueMedicationSearch;
}

/**
 * Uploads the C-CDA files that the user picks or drops on the Care Coordination import page.
 *
 * The file input carries the page's settings in data- attributes; see upload.phtml.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const FLASH_INTERVAL_MS = 500;

/** Only the last extension counts, so sample.ccd.xml is an XML file. */
function isSupported(fileName) {
    return ['', 'xml', 'zip'].includes(fileName.split('.').pop());
}

function formatSize(bytes) {
    const kilobytes = bytes / 1024;
    return kilobytes >= 1025 ? `${(kilobytes / 1024).toFixed(2)} MB` : `${kilobytes.toFixed(2)} KB`;
}

function addStatusBar(doc, file) {
    const add = (parent, className, text = '') => {
        const element = doc.createElement('div');
        element.className = className;
        element.textContent = text;
        return parent.appendChild(element);
    };
    const bar = add(doc.getElementById('status1'), 'statusbar');
    add(bar, 'filename', file.name);
    add(bar, 'filesize', formatSize(file.size));
    const progress = add(add(bar, 'progressBar'), '');
    return (percent) => {
        progress.style.width = `${percent}%`;
        progress.textContent = `${percent}%`;
    };
}

function showUploading(doc, win, message) {
    const text = doc.getElementById('uploadFlashText');
    if (!text) {
        return;
    }
    doc.getElementById('uploadFlash').style.display = '';
    text.textContent = message;
    win.setInterval(() => {
        text.style.display = text.style.display === 'none' ? '' : 'none';
    }, FLASH_INTERVAL_MS);
}

/** Sends one file. Resolves to whether the server stored it. */
async function send(file, settings, win) {
    const body = new win.FormData();
    body.append('file', file);
    body.append('csrf_token_form', settings.csrfToken);
    body.append('document_category', settings.documentCategory);
    body.append('file_location', settings.fileLocation);
    body.append('patient_id', settings.patientId);
    body.append('upload', '1');
    try {
        const response = await win.fetch(settings.uploadUrl, { method: 'POST', body });
        return response.ok;
    } catch (error) {
        console.error('Upload request failed', error);
        return false;
    }
}

/**
 * Uploads the files one at a time, names those that failed, then reloads the import list.
 *
 * @param {Iterable<File>} files
 * @param {DOMStringMap} settings the file input's data- attributes
 * @param {Document} doc
 * @param {Window} win
 */
export async function uploadFiles(files, settings, doc, win) {
    const unsupportedNames = [];
    const failedNames = [];
    showUploading(doc, win, settings.uploadingMessage);

    for (const file of files) {
        const setProgress = addStatusBar(doc, file);
        setProgress(25);
        if (!isSupported(file.name)) {
            unsupportedNames.push(file.name);
        } else if (await send(file, settings, win)) {
            setProgress(100);
            doc.getElementById('status1').style.display = '';
            win.scrollTo({ top: doc.documentElement.scrollHeight, behavior: 'smooth' });
        } else {
            failedNames.push(file.name);
        }
    }

    if (unsupportedNames.length > 0) {
        win.alert(`${settings.unsupportedMessage} ${unsupportedNames.join(' | ')}`);
    }
    if (failedNames.length > 0) {
        win.alert(`${settings.failedMessage}: ${failedNames.join(', ')}`);
    }
    doc.getElementById('form_ccda_import').submit();
}

/**
 * @param {Document} [doc]
 * @param {Window} [win]
 */
export function initCcdaUpload(doc = document, win = window) {
    const input = doc.getElementById('file_uploader');
    const dropArea = doc.getElementById('dragandrophandler');
    if (!input || !dropArea) {
        return;
    }
    input.addEventListener('change', () => uploadFiles(input.files, input.dataset, doc, win));
    dropArea.addEventListener('dragenter', (event) => {
        event.preventDefault();
        dropArea.style.background = `url("${input.dataset.dropImage}") center no-repeat`;
    });
    dropArea.addEventListener('dragover', (event) => event.preventDefault());
    dropArea.addEventListener('drop', (event) => {
        event.preventDefault();
        dropArea.style.background = '';
        uploadFiles(event.dataTransfer.files, input.dataset, doc, win);
    });
}

if (typeof document !== 'undefined') {
    // A module script runs after the page is parsed.
    initCcdaUpload();
}

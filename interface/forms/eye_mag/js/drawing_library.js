/**
 * @package OpenEMR
 * @link https://www.openemr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** Provider-owned, zone-specific reusable drawing images. */
(function ($, window, document) {
    'use strict';
    var strings = window.eyeMagDrawingStrings || {};
    /** Read a PHP-translated drawing label, retaining English when no dictionary is loaded. */
    function drawT(key, fallback) {
        return typeof strings[key] === 'string' && strings[key] !== '' ? strings[key] : fallback;
    }
    /** Use a readable, translated clinical section name in the drawing library. */
    function zoneName(zone) {
        var names = {
            HPI: drawT('zoneHpi', 'HPI'), PMH: drawT('zonePmh', 'PMH'),
            EXT: drawT('zoneExternal', 'External'), ANTSEG: drawT('zoneAnterior', 'Anterior Segment'),
            RETINA: drawT('zoneRetina', 'Retina'), SDRETINA: drawT('zoneLargeRetina', 'Large Retina'),
            NEURO: drawT('zoneNeuro', 'Neuro'), IMPPLAN: drawT('zoneImpressionPlan', 'Impression/Plan')
        };
        return names[zone] || zone;
    }
    var activeDialog = null;
    var operation = Object.create(null);
    /** Find the zone configuration emitted by PHP; reject unavailable drawing zones. */
    function config(zone) {
        var node = document.querySelector('.eye-drawing-library-config[data-zone="' + zone + '"]');
        if (!node) throw new Error(drawT('drawingUnavailable', 'This drawing is unavailable.'));
        return node;
    }
    /** Read this zone's current stock images and provider-owned overlays. */
    function options(zone) { return JSON.parse(config(zone).getAttribute('data-options') || '[]'); }
    /** Return the editable Konva layer API for the requested zone, when available. */
    function overlay(zone) { return (window.eyeDrawingOverlays || {})[zone]; }
    /** Refresh cached library metadata and optionally the provider's remembered default. */
    function update(zone, result, remember) {
        config(zone).setAttribute('data-options', JSON.stringify(result.options));
        if (remember) config(zone).setAttribute('data-default', result.key);
    }
    /** Send a CSRF-protected library operation and reject unsuccessful JSON responses. */
    function request(zone, action, fields) {
        var node = config(zone);
        var body = new FormData();
        body.append('action', action);
        body.append('zone', zone);
        body.append('csrf_token_form', node.getAttribute('data-csrf'));
        Object.keys(fields || {}).forEach(function (key) { body.append(key, fields[key]); });
        if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') top.restoreSession();
        return fetch(node.getAttribute('data-url'), {method: 'POST', credentials: 'same-origin', body: body}).then(function (response) {
            return response.text().then(function (text) {
                var result = null;
                try { result = JSON.parse(text); } catch (e) { result = null; }
                if (!response.ok || !result || !result.success) throw new Error((result && result.error) || drawT('imageSaveFailed', 'The image could not be saved.'));
                return result;
            });
        });
    }
    /** Open one accessible image dialog and restore its invoking control on close. */
    function dialog(className, title) {
        if (activeDialog) activeDialog.close();
        var nativeDialog = document.createElement('dialog');
        var fullscreen = document.querySelector('.eye-drawing-fullscreen');
        // An iPad can expand the containing iframe beyond the visible screen.
        // Keep fullscreen dialogs inside the explicitly sized drawing panel.
        var supported = !fullscreen && typeof nativeDialog.showModal === 'function' && typeof nativeDialog.close === 'function';
        var host = fullscreen || document.body;
        var element = supported ? nativeDialog : document.createElement('div');
        var backdrop = null;
        element.className = 'eye-image-modal ' + className;
        if (!supported) {
            element.classList.add('eye-image-modal-fallback');
            element.setAttribute('role', 'dialog');
            element.setAttribute('aria-modal', 'true');
            element.tabIndex = -1;
            backdrop = document.createElement('div');
            backdrop.className = 'eye-image-modal-backdrop';
            backdrop.setAttribute('aria-hidden', 'true');
            host.appendChild(backdrop);
            element.close = function () {
                if (!element.hasAttribute('open')) return;
                element.removeAttribute('open');
                element.dispatchEvent(new Event('close'));
            };
        }
        var heading = document.createElement('div');
        heading.className = 'eye-image-modal-heading';
        var label = document.createElement('h3');
        label.textContent = title;
        label.id = 'eye-image-dialog-title';
        element.setAttribute('aria-labelledby', label.id);
        var close = document.createElement('button');
        close.type = 'button';
        close.setAttribute('data-modal-close', '');
        close.setAttribute('aria-label', drawT('close', 'Close'));
        close.textContent = '×';
        heading.append(label, close);
        element.appendChild(heading);
        var body = document.createElement('div');
        body.className = 'eye-image-modal-body';
        element.appendChild(body);
        var status = document.createElement('p');
        status.className = 'eye-image-modal-status';
        status.setAttribute('role', 'status');
        element.appendChild(status);
        host.appendChild(element);
        activeDialog = element;
        var previousFocus = document.activeElement;
        /** Keep keyboard focus within the fallback dialog and support Escape. */
        function fallbackKeydown(event) {
            if (event.key === 'Escape' && !event.defaultPrevented) {
                event.preventDefault();
                element.close();
                return;
            }
            if (event.key !== 'Tab') return;
            var controls = Array.prototype.filter.call(element.querySelectorAll('button, input, select, textarea, a[href], [tabindex]'), function (node) {
                return !node.disabled && node.tabIndex >= 0 && node.getClientRects().length > 0;
            });
            if (!controls.length) { event.preventDefault(); element.focus(); return; }
            var index = controls.indexOf(document.activeElement);
            if (event.shiftKey && index <= 0) { event.preventDefault(); controls[controls.length - 1].focus(); }
            else if (!event.shiftKey && (index < 0 || index === controls.length - 1)) { event.preventDefault(); controls[0].focus(); }
        }
        /** Return focus to the fallback dialog if it leaves through a script or tap. */
        function fallbackFocus(event) {
            if (!element.contains(event.target)) element.focus();
        }
        close.onclick = function () { element.close(); };
        element.addEventListener('close', function () {
            if (activeDialog === element) activeDialog = null;
            if (backdrop) {
                document.removeEventListener('keydown', fallbackKeydown);
                document.removeEventListener('focusin', fallbackFocus, true);
                backdrop.remove();
            }
            element.remove();
            if (previousFocus && document.contains(previousFocus)) previousFocus.focus();
        });
        if (supported) {
            element.showModal();
        } else {
            element.setAttribute('open', '');
            document.addEventListener('keydown', fallbackKeydown);
            document.addEventListener('focusin', fallbackFocus, true);
            element.focus();
        }
        return {element: element, body: body, status: status};
    }
    /** Create a non-submitting action button using text rather than HTML. */
    function button(text, action) {
        var node = document.createElement('button');
        node.type = 'button';
        node.textContent = text;
        if (action) node.setAttribute('data-library-action', action);
        return node;
    }
    /** Disable dialog editing during a request while keeping its close control available. */
    function busy(modal, value) {
        modal.element.setAttribute('aria-busy', value ? 'true' : 'false');
        modal.element.querySelectorAll('button,input').forEach(function (node) {
            if (!node.hasAttribute('data-modal-close')) node.disabled = value;
        });
    }
    /** Load a replacement before confirmation, then reset only this zone's drawing. */
    function replaceBackground(zone, item) {
        if (operation[zone]) return Promise.reject(new Error(drawT('drawingLoading', 'Please wait for this drawing to finish loading.')));
        operation[zone] = true;
        return window.eyeDrawingPrepareBackground(item).then(function (image) {
            if (!window.eyeDrawingBackgroundIsFresh(zone) && !window.confirm(drawT('replaceDrawingConfirm', 'Replace the current drawing and annotations with this background?'))) return false;
            if (!window.eyeDrawingUseChosenBackground(zone, item.key)) throw new Error(drawT('imageUnavailable', 'This image is no longer available.'));
            var layer = overlay(zone);
            if (layer && layer.clear) layer.clear();
            var canvas = document.getElementById('myCanvas_' + zone);
            $(canvas).one('eye:image-loaded', function () {
                if (typeof window.submit_canvas === 'function') window.submit_canvas(zone, true);
            });
            window.cReload(zone, image);
            return true;
        }).finally(function () { operation[zone] = false; });
    }
    /** Start this zone with the provider's saved default after confirming existing edits. */
    function startNew(zone) {
        var item = options(zone).find(function (item) { return item.key === config(zone).getAttribute('data-default'); });
        if (!item) return;
        var control = document.getElementById('Clear_Canvas_' + zone);
        if (control) control.disabled = true;
        return replaceBackground(zone, item).catch(function (error) { window.alert(error.message); })
            .finally(function () { if (control) control.disabled = false; });
    }
    /** Open the zone-specific library for insertion, background choice, rename and deletion. */
    function openLibrary(zone) {
        var modal = dialog('eye-drawing-library-modal', drawT('libraryTitle', 'Draw Library: {zone}').replace('{zone}', zoneName(zone)));
        var selection = null;
        var tab = 'saved';
        var tabs = document.createElement('div');
        tabs.className = 'eye-library-tabs';
        var savedTab = button(drawT('savedOverlays', 'Saved overlays'));
        var backgroundTab = button(drawT('backgrounds', 'Backgrounds'));
        savedTab.setAttribute('data-library-tab', 'saved');
        backgroundTab.setAttribute('data-library-tab', 'backgrounds');
        tabs.append(savedTab, backgroundTab);
        var toolbar = document.createElement('div');
        toolbar.className = 'eye-library-toolbar';
        var search = document.createElement('input');
        search.type = 'search';
        search.className = 'eye-library-search';
        search.setAttribute('aria-label', drawT('searchLibrary', 'Search images'));
        search.placeholder = drawT('searchLibrary', 'Search images');
        toolbar.append(tabs, search);
        var grid = document.createElement('div');
        grid.className = 'eye-library-grid';
        var actions = document.createElement('div');
        actions.className = 'eye-library-actions';
        var insert = button(drawT('insertOverlay', 'Insert overlay'), 'insert');
        var background = button(drawT('useBackground', 'Use as background'), 'background');
        var makeDefault = button(drawT('setDefault', 'Set my default'), 'default');
        var share = button(drawT('shareCopy', 'Share a copy'), 'share');
        actions.append(insert, background, makeDefault, share);
        var renameKey = null;
        var renameForm = document.createElement('form');
        renameForm.className = 'eye-library-rename';
        renameForm.hidden = true;
        var renameLabel = document.createElement('label');
        renameLabel.textContent = drawT('renameOverlay', 'Rename saved overlay');
        var renameInput = document.createElement('input');
        renameInput.type = 'text';
        renameInput.name = 'rename_overlay';
        renameInput.maxLength = 80;
        renameInput.required = true;
        renameLabel.appendChild(renameInput);
        var renameButtons = document.createElement('div');
        renameButtons.className = 'eye-library-actions';
        var renameSave = button(drawT('saveName', 'Save name'));
        renameSave.type = 'submit';
        renameSave.setAttribute('data-library-rename-save', '');
        var renameCancel = button(drawT('cancel', 'Cancel'));
        renameCancel.setAttribute('data-library-rename-cancel', '');
        renameButtons.append(renameSave, renameCancel);
        renameForm.append(renameLabel, renameButtons);
        var sharePanel = document.createElement('div');
        sharePanel.className = 'eye-library-share';
        sharePanel.hidden = true;
        var shareHeading = document.createElement('strong');
        var shareUsers = document.createElement('div');
        shareUsers.className = 'eye-library-share-users';
        var shareActions = document.createElement('div');
        shareActions.className = 'eye-library-actions';
        var shareSubmit = button(drawT('shareSelected', 'Share with selected users'));
        shareSubmit.setAttribute('data-library-share-submit', '');
        var shareCancel = button(drawT('cancel', 'Cancel'));
        shareCancel.setAttribute('data-library-share-cancel', '');
        shareActions.append(shareSubmit, shareCancel);
        sharePanel.append(shareHeading, shareUsers, shareActions);
        /** Dismiss the nested rename editor and discard its pending image key. */
        function closeRename() { renameKey = null; renameForm.hidden = true; }
        /** Hide recipient controls when a different image or tab is selected. */
        function closeShare() { sharePanel.hidden = true; }
        /** Enable actions only when the current selection supports them. */
        function refreshActions() {
            insert.disabled = !selection || selection.saved !== true;
            background.disabled = !selection;
            makeDefault.disabled = !selection;
            share.disabled = !selection || !(selection.saved === true || /^(?:x-)?custom-/.test(selection.key));
        }
        shareCancel.onclick = function () { closeShare(); share.focus(); };
        /** Let the sender select active colleagues without changing anyone's default. */
        share.onclick = function () {
            if (!selection || share.disabled) return;
            closeRename();
            sharePanel.hidden = false;
            shareHeading.textContent = drawT('shareImageWith', 'Share a copy of “{name}” with:').replace('{name}', function () { return selection.label; });
            while (shareUsers.firstChild) shareUsers.removeChild(shareUsers.firstChild);
            modal.status.textContent = drawT('loading', 'Loading…');
            busy(modal, true);
            request(zone, 'users').then(function (result) {
                var users = Array.isArray(result.users) ? result.users : [];
                if (!users.length) {
                    shareUsers.textContent = drawT('noShareUsers', 'No other active users are available.');
                }
                users.forEach(function (user) {
                    var label = document.createElement('label');
                    var checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.value = String(user.id);
                    checkbox.setAttribute('data-share-user', '');
                    label.append(checkbox, document.createTextNode(' ' + String(user.label || '')));
                    shareUsers.appendChild(label);
                });
                modal.status.textContent = '';
            }).catch(function (error) { modal.status.textContent = error.message; })
                .finally(function () { busy(modal, false); refreshActions(); });
        };
        /** Send independent copies one recipient at a time and report any failures. */
        shareSubmit.onclick = function () {
            if (!selection) return;
            var recipients = Array.prototype.slice.call(shareUsers.querySelectorAll('[data-share-user]:checked'));
            if (!recipients.length) { modal.status.textContent = drawT('chooseShareUser', 'Select at least one user.'); return; }
            var key = selection.key;
            var sent = 0;
            var failed = [];
            busy(modal, true);
            recipients.reduce(function (pending, checkbox) {
                return pending.then(function () {
                    return request(zone, 'share', {key: key, recipient: checkbox.value}).then(function () {
                        sent++;
                    }).catch(function () {
                        failed.push(checkbox.parentNode.textContent.trim());
                    });
                });
            }, Promise.resolve()).then(function () {
                closeShare();
                modal.status.textContent = drawT('copiesShared', 'Copies shared: {count}.').replace('{count}', String(sent))
                    + (failed.length ? ' ' + drawT('shareFailed', 'Could not share with: {users}.').replace('{users}', failed.join(', ')) : '');
            }).finally(function () { busy(modal, false); refreshActions(); });
        };
        renameCancel.onclick = function () {
            var key = renameKey;
            closeRename();
            var origin = grid.querySelector('[data-library-rename="' + key + '"]');
            if (origin) origin.focus();
        };
        /** Rename the chosen library image and refresh its metadata without replacing the patient drawing. */
        renameForm.onsubmit = function (event) {
            event.preventDefault();
            if (!renameKey) return;
            if (!renameInput.value.trim()) { modal.status.textContent = drawT('enterOverlayName', 'Enter a name for this overlay.'); renameInput.focus(); return; }
            var key = renameKey;
            busy(modal, true);
            request(zone, 'rename', {key: key, name: renameInput.value.trim()}).then(function (result) {
                update(zone, result, true);
                render(key);
                modal.status.textContent = drawT('overlayRenamed', 'Overlay renamed.');
            }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); refreshActions(); });
        };
        /** Confirm library removal while preserving images already used in patient drawings. */
        function deleteItem(item) {
            if (!window.confirm(drawT('deleteOverlayConfirm', 'Delete “{name}” from Saved overlays?').replace('{name}', function () { return item.label; }))) return;
            var selectedKey = selection && selection.key;
            busy(modal, true);
            request(zone, 'delete', {key: item.key}).then(function (result) {
                update(zone, result, true);
                render(selectedKey);
                modal.status.textContent = drawT('overlayDeleted', 'Overlay deleted.');
            }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); refreshActions(); });
        }
        var upload = document.createElement('details');
        upload.className = 'eye-library-upload';
        var summary = document.createElement('summary');
        summary.textContent = drawT('addImage', 'Add an image');
        var file = document.createElement('input');
        file.type = 'file';
        file.name = 'library_upload';
        file.accept = 'image/png,image/jpeg';
        file.setAttribute('aria-label', drawT('imageFileHint', 'JPEG or PNG image, up to 2 MB'));
        var uploadName = document.createElement('input');
        uploadName.name = 'upload_name';
        uploadName.maxLength = 80;
        uploadName.placeholder = drawT('imageName', 'Image name');
        uploadName.setAttribute('aria-label', drawT('imageName', 'Image name'));
        var uploadButton = button(drawT('saveImage', 'Save image'));
        uploadButton.setAttribute('data-library-upload', '');
        upload.append(summary, file, uploadName, uploadButton);
        modal.body.append(toolbar, upload, grid, renameForm, actions, sharePanel);
        /** Rebuild the selected library tab and retain selection by stable image key. */
        function render(selectedKey) {
            closeRename();
            closeShare();
            while (grid.firstChild) grid.removeChild(grid.firstChild);
            selection = null;
            savedTab.setAttribute('aria-pressed', String(tab === 'saved'));
            backgroundTab.setAttribute('aria-pressed', String(tab !== 'saved'));
            var query = search.value.trim().toLocaleLowerCase();
            var entries = options(zone).filter(function (item) {
                return (tab === 'saved' ? item.saved === true : item.saved !== true)
                    && (!query || String(item.label || '').toLocaleLowerCase().indexOf(query) !== -1);
            });
            entries.forEach(function (item) {
                var tile = document.createElement('div');
                tile.className = 'eye-library-tile';
                var card = button('');
                card.className = 'eye-library-card';
                card.setAttribute('data-library-key', item.key);
                card.setAttribute('aria-pressed', 'false');
                var thumbnail = document.createElement('img');
                thumbnail.src = item.url;
                thumbnail.alt = '';
                var name = document.createElement('span');
                name.textContent = item.label;
                card.append(thumbnail, name);
                if (item.key === config(zone).getAttribute('data-default')) {
                    var badge = document.createElement('small');
                    badge.textContent = drawT('myDefault', 'My default');
                    card.appendChild(badge);
                }
                card.onclick = function () {
                    closeRename();
                    closeShare();
                    selection = item;
                    grid.querySelectorAll('[data-library-key]').forEach(function (node) { node.setAttribute('aria-pressed', String(node === card)); });
                    insert.disabled = item.saved !== true;
                    background.disabled = false;
                    makeDefault.disabled = false;
                    refreshActions();
                };
                tile.appendChild(card);
                if (item.saved === true) {
                    var remove = button('×');
                    remove.className = 'eye-library-delete';
                    remove.setAttribute('data-library-delete', item.key);
                    remove.setAttribute('aria-label', drawT('deleteNamedOverlay', 'Delete {name}').replace('{name}', function () { return item.label; }));
                    remove.title = drawT('deleteOverlay', 'Delete saved overlay');
                    remove.onclick = function () { deleteItem(item); };
                    var rename = button(drawT('rename', 'Rename'));
                    rename.className = 'eye-library-rename-button';
                    rename.setAttribute('data-library-rename', item.key);
                    rename.setAttribute('aria-label', drawT('renameNamedOverlay', 'Rename {name}').replace('{name}', function () { return item.label; }));
                    rename.onclick = function () {
                        card.click();
                        renameKey = item.key;
                        renameInput.value = item.label;
                        renameForm.hidden = false;
                        modal.status.textContent = '';
                        renameInput.focus();
                        renameInput.select();
                    };
                    var tileActions = document.createElement('div');
                    tileActions.className = 'eye-library-tile-actions';
                    tileActions.append(rename, remove);
                    tile.appendChild(tileActions);
                }
                grid.appendChild(tile);
                if (item.key === selectedKey) card.click();
            });
            if (!entries.length) {
                var empty = document.createElement('p');
                empty.className = 'eye-library-empty';
                empty.textContent = query ? drawT('noLibraryMatches', 'No images match your search.')
                    : drawT('emptyOverlays', 'Use Save As below the canvas to save an overlay here.');
                grid.appendChild(empty);
            }
            refreshActions();
        }
        savedTab.onclick = function () { tab = 'saved'; render(); };
        backgroundTab.onclick = function () { tab = 'backgrounds'; render(); };
        search.oninput = function () { render(); };
        /** Insert a selected saved image as an editable annotation while retaining the current background. */
        insert.onclick = function () {
            if (!selection) return;
            var layer = overlay(zone);
            if (!layer || !layer.insertImage) { modal.status.textContent = drawT('annotationsUnavailable', 'Image annotations are unavailable.'); return; }
            busy(modal, true);
            layer.insertImage({url: selection.url, key: selection.key, name: selection.label}).then(function () {
                modal.element.close();
            }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); });
        };
        /** Replace this drawing's background after the existing-change confirmation succeeds. */
        background.onclick = function () {
            if (!selection) return;
            busy(modal, true);
            replaceBackground(zone, selection).then(function (changed) { if (changed) modal.element.close(); })
                .catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); });
        };
        /** Remember the provider's selected default for future drawings in this exam zone. */
        makeDefault.onclick = function () {
            if (!selection) return;
            var selectedKey = selection.key;
            busy(modal, true);
            request(zone, 'select', {key: selectedKey}).then(function (result) {
                update(zone, result, true);
                modal.status.textContent = drawT('defaultSaved', 'Your default is saved for future drawings in this zone.');
                render(selectedKey);
            }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); render(selectedKey); });
        };
        /** Save a named upload to this zone's library without changing its default background. */
        uploadButton.onclick = function () {
            if (!file.files[0] || !uploadName.value.trim()) { modal.status.textContent = drawT('chooseImageAndName', 'Choose an image and enter its name.'); return; }
            busy(modal, true);
            request(zone, 'save', {name: uploadName.value.trim(), image_file: file.files[0]}).then(function (result) {
                update(zone, result, false);
                tab = 'saved';
                search.value = '';
                file.value = ''; uploadName.value = ''; upload.open = false;
                render(result.key);
                modal.status.textContent = drawT('imageSaved', 'Image saved.');
            }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); render(selection && selection.key); });
        };
        render();
        busy(modal, true);
        modal.status.textContent = drawT('loading', 'Loading…');
        request(zone, 'list').then(function (result) {
            update(zone, result, true);
            modal.status.textContent = '';
        }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () { busy(modal, false); render(); });
    }
    /** Encode a prepared canvas as PNG without losing transparent pixels. */
    function toBlob(canvas) {
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (blob) { if (blob) resolve(blob); else reject(new Error(drawT('imagePrepareFailed', 'The image could not be prepared.'))); }, 'image/png');
        });
    }
    /** Wait for pending ink history, then preview and save a reusable image for this zone. */
    function openSaveAs(zone, ready) {
        if (!ready && typeof window.eyeDrawingInkReady === 'function') {
            return window.eyeDrawingInkReady(zone).then(function () { openSaveAs(zone, true); })
                .catch(function (error) { window.alert(error.message); });
        }
        var modal = dialog('eye-drawing-save-modal', drawT('saveAsTitle', 'Save As · {zone}').replace('{zone}', zone));
        var base = document.getElementById('myCanvas_' + zone);
        var layer = overlay(zone);
        var preview = document.createElement('img');
        preview.className = 'eye-save-preview';
        preview.alt = drawT('imageToSave', 'Image to save');
        var cropStage = document.createElement('div');
        cropStage.className = 'eye-save-crop-stage';
        cropStage.setAttribute('aria-label', drawT('cropKeyboardHint', 'Crop preview. Arrow keys move the selection; Shift and arrow keys resize it; Enter applies; Escape cancels.'));
        var cropSelection = document.createElement('div');
        cropSelection.className = 'eye-save-crop-selection';
        cropSelection.hidden = true;
        cropStage.append(preview, cropSelection);
        var cropTools = document.createElement('div');
        cropTools.className = 'eye-library-actions';
        var cropButton = button(drawT('crop', 'Crop'));
        cropButton.setAttribute('data-library-crop', '');
        cropButton.setAttribute('aria-pressed', 'false');
        var cropReset = button(drawT('resetCrop', 'Reset crop'));
        cropReset.setAttribute('data-library-crop-reset', '');
        cropReset.disabled = true;
        cropTools.append(cropButton, cropReset);
        var cropHint = document.createElement('small');
        cropHint.className = 'eye-save-crop-hint';
        cropHint.hidden = true;
        cropHint.textContent = drawT('cropHint', 'Drag to select an area, then Apply crop.');
        var nameLabel = document.createElement('label');
        nameLabel.textContent = drawT('name', 'Name');
        var name = document.createElement('input');
        name.type = 'text'; name.name = 'library_name'; name.maxLength = 80; name.required = true;
        nameLabel.appendChild(name);
        var includeLabel = document.createElement('label');
        var include = document.createElement('input');
        include.type = 'checkbox'; include.name = 'include_background';
        includeLabel.append(include, document.createTextNode(' ' + drawT('includeBackground', 'Include background')));
        var selectedLabel = document.createElement('label');
        var selected = document.createElement('input');
        selected.type = 'checkbox'; selected.name = 'selected_only';
        selected.checked = !!(layer && layer.hasSelected && layer.hasSelected());
        selectedLabel.append(selected, document.createTextNode(' ' + drawT('selectedAnnotationOnly', 'Selected annotation only')));
        selectedLabel.hidden = !selected.checked;
        var note = document.createElement('small');
        note.className = 'eye-save-note';
        var save = button(drawT('saveAs', 'Save As'));
        save.setAttribute('data-library-save', '');
        modal.body.append(cropStage, cropTools, cropHint, nameLabel, selectedLabel, includeLabel, note, save);
        var prepared = null;
        var originalPreview = null;
        var cropRect = null;
        var cropActive = false;
        var dragStart = null;
        /** Display the prepared pixels with their original aspect ratio. */
        function showPreview(canvas) {
            cropStage.style.width = '100%';
            cropStage.style.maxWidth = Math.max(1, 300 * canvas.width / canvas.height) + 'px';
            preview.src = canvas.toDataURL('image/png');
        }
        /** Project image-pixel crop coordinates onto the scaled preview. */
        function showCropSelection() {
            if (!cropRect || !prepared) return;
            cropSelection.style.left = (100 * cropRect.x / prepared.width) + '%';
            cropSelection.style.top = (100 * cropRect.y / prepared.height) + '%';
            cropSelection.style.width = (100 * cropRect.width / prepared.width) + '%';
            cropSelection.style.height = (100 * cropRect.height / prepared.height) + '%';
            cropSelection.hidden = false;
        }
        /** Exit crop editing without changing the prepared image pixels. */
        function endCrop() {
            cropActive = false;
            dragStart = null;
            cropSelection.hidden = true;
            cropStage.classList.remove('eye-crop-active');
            cropStage.removeAttribute('tabindex');
            cropHint.hidden = true;
            cropButton.textContent = drawT('crop', 'Crop');
            cropButton.setAttribute('aria-pressed', 'false');
            cropReset.disabled = !prepared || prepared === originalPreview;
        }
        /** Clamp the crop to image bounds and replace the prepared export with those pixels. */
        function applyCrop() {
            if (!prepared || !cropRect) return;
            var x = Math.max(0, Math.min(prepared.width - 1, Math.floor(cropRect.x)));
            var y = Math.max(0, Math.min(prepared.height - 1, Math.floor(cropRect.y)));
            var width = Math.max(1, Math.min(prepared.width - x, Math.ceil(cropRect.width)));
            var height = Math.max(1, Math.min(prepared.height - y, Math.ceil(cropRect.height)));
            var cropped = document.createElement('canvas');
            cropped.width = width; cropped.height = height;
            cropped.getContext('2d').drawImage(prepared, x, y, width, height, 0, 0, width, height);
            prepared = cropped;
            showPreview(cropped);
            cropReset.disabled = false;
            endCrop();
        }
        /** Enter crop selection or apply the selected source-pixel rectangle to the export preview. */
        cropButton.onclick = function () {
            if (!prepared) return;
            if (cropActive) { applyCrop(); return; }
            cropActive = true;
            cropRect = {x: 0, y: 0, width: prepared.width, height: prepared.height};
            cropStage.classList.add('eye-crop-active');
            cropStage.tabIndex = 0;
            cropHint.hidden = false;
            cropButton.textContent = drawT('applyCrop', 'Apply crop');
            cropButton.setAttribute('aria-pressed', 'true');
            cropReset.disabled = false;
            showCropSelection();
            cropStage.focus();
        };
        /** Restore the uncropped preview while leaving the original patient drawing untouched. */
        cropReset.onclick = function () {
            if (!originalPreview) return;
            prepared = originalPreview;
            showPreview(prepared);
            cropRect = null;
            endCrop();
            cropReset.disabled = true;
        };
        /** Convert a preview pointer position to bounded source-image pixel coordinates. */
        function cropPoint(event) {
            var bounds = preview.getBoundingClientRect();
            return {
                x: Math.max(0, Math.min(prepared.width, (event.clientX - bounds.left) * prepared.width / bounds.width)),
                y: Math.max(0, Math.min(prepared.height, (event.clientY - bounds.top) * prepared.height / bounds.height))
            };
        }
        cropStage.addEventListener('pointerdown', function (event) {
            if (!cropActive || !prepared || event.button !== 0) return;
            event.preventDefault();
            dragStart = cropPoint(event);
            cropStage.setPointerCapture(event.pointerId);
        });
        cropStage.addEventListener('pointermove', function (event) {
            if (!dragStart || !cropActive) return;
            var point = cropPoint(event);
            cropRect = {x: Math.min(dragStart.x, point.x), y: Math.min(dragStart.y, point.y),
                width: Math.max(1, Math.abs(point.x - dragStart.x)), height: Math.max(1, Math.abs(point.y - dragStart.y))};
            showCropSelection();
        });
        cropStage.addEventListener('pointerup', function (event) {
            if (!dragStart) return;
            dragStart = null;
            if (cropStage.hasPointerCapture(event.pointerId)) cropStage.releasePointerCapture(event.pointerId);
        });
        cropStage.addEventListener('pointercancel', function () { dragStart = null; });
        // iOS 12 has touch events but no PointerEvent API. Keep crop selection
        // usable there without changing the native-pointer path on newer devices.
        if (typeof window.PointerEvent !== 'function') {
            cropStage.addEventListener('touchstart', function (event) {
                if (!cropActive || !prepared || event.touches.length !== 1) return;
                event.preventDefault();
                dragStart = cropPoint(event.touches[0]);
            }, {passive: false});
            cropStage.addEventListener('touchmove', function (event) {
                if (!dragStart || !cropActive || event.touches.length !== 1) return;
                event.preventDefault();
                var point = cropPoint(event.touches[0]);
                cropRect = {x: Math.min(dragStart.x, point.x), y: Math.min(dragStart.y, point.y),
                    width: Math.max(1, Math.abs(point.x - dragStart.x)), height: Math.max(1, Math.abs(point.y - dragStart.y))};
                showCropSelection();
            }, {passive: false});
            cropStage.addEventListener('touchend', function () { dragStart = null; });
            cropStage.addEventListener('touchcancel', function () { dragStart = null; });
        }
        cropStage.addEventListener('keydown', function (event) {
            if (!cropActive || !cropRect) return;
            if (event.key === 'Enter') { event.preventDefault(); applyCrop(); cropButton.focus(); return; }
            if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); endCrop(); cropButton.focus(); return; }
            if (!/^Arrow(Left|Right|Up|Down)$/.test(event.key)) return;
            event.preventDefault();
            var delta = event.key === 'ArrowLeft' || event.key === 'ArrowUp' ? -1 : 1;
            var horizontal = event.key === 'ArrowLeft' || event.key === 'ArrowRight';
            if (event.shiftKey) {
                if (horizontal) cropRect.width = Math.max(1, Math.min(prepared.width - cropRect.x, cropRect.width + delta));
                else cropRect.height = Math.max(1, Math.min(prepared.height - cropRect.y, cropRect.height + delta));
            } else {
                if (horizontal) cropRect.x = Math.max(0, Math.min(prepared.width - cropRect.width, cropRect.x + delta));
                else cropRect.y = Math.max(0, Math.min(prepared.height - cropRect.height, cropRect.y + delta));
            }
            showCropSelection();
        });
        var revision = 0;
        var flattened = typeof window.eyeDrawingHasFlattenedBase === 'function' && window.eyeDrawingHasFlattenedBase(zone);
        /** Rebuild an export preview and discard results superseded by newer preview choices. */
        function renderPreview() {
            var current = ++revision;
            prepared = null;
            originalPreview = null;
            cropRect = null;
            endCrop();
            cropButton.disabled = true;
            cropReset.disabled = true;
            save.disabled = true;
            var selectedOnly = selected.checked;
            include.disabled = selectedOnly || flattened;
            if (selectedOnly) include.checked = false;
            else if (flattened) include.checked = true;
            note.textContent = flattened && !selectedOnly ? drawT('flattenedBackground', 'This saved canvas includes its background. Select an annotation to save it separately.') : '';
            var result;
            if (selectedOnly && layer) result = layer.exportReusable({selectedOnly: true});
            else if (include.checked && layer) result = layer.exportCompositeCanvas(base);
            else {
                var canvas = document.createElement('canvas');
                canvas.width = base.width; canvas.height = base.height;
                var context = canvas.getContext('2d');
                if (include.checked) context.drawImage(base, 0, 0);
                else if (typeof window.eyeDrawingInkCanvas === 'function' && window.eyeDrawingInkCanvas(zone)) context.drawImage(window.eyeDrawingInkCanvas(zone), 0, 0);
                result = layer ? layer.exportReusable({selectedOnly: false}).then(function (annotations) { context.drawImage(annotations, 0, 0); return canvas; }) : Promise.resolve(canvas);
            }
            Promise.resolve(result).then(function (canvas) {
                if (current !== revision || !modal.element.isConnected) return;
                prepared = canvas;
                originalPreview = canvas;
                showPreview(canvas);
                cropButton.disabled = false;
                save.disabled = false;
            }).catch(function (error) { if (current === revision) modal.status.textContent = error.message || drawT('previewPrepareFailed', 'The preview could not be prepared.'); });
        }
        include.onchange = renderPreview;
        selected.onchange = renderPreview;
        /** Save the cropped preview as a reusable PNG, preserving transparent pixels when present. */
        save.onclick = function () {
            if (!prepared) return;
            if (!name.value.trim()) { modal.status.textContent = drawT('enterImageName', 'Enter a name for this image.'); name.focus(); return; }
            if (cropActive) applyCrop();
            busy(modal, true);
            var canvas = prepared;
            toBlob(canvas).then(function (blob) { return request(zone, 'save', {name: name.value.trim(), image_file: new File([blob], 'drawing.png', {type: 'image/png'})}); })
                .then(function (result) {
                    update(zone, result, false);
                    modal.element.close();
                }).catch(function (error) { modal.status.textContent = error.message; }).finally(function () {
                    busy(modal, false);
                    include.disabled = selected.checked || flattened;
                    cropButton.disabled = !prepared;
                    cropReset.disabled = !prepared || prepared === originalPreview;
                });
        };
        renderPreview();
        name.focus();
    }
    window.eyeDrawingLibrary = {open: openLibrary, saveAs: openSaveAs, startNew: startNew};
    $(function () {
        $(document).on('click', '[data-konva-action="library"]', function (event) {
            event.preventDefault();
            openLibrary(this.getAttribute('data-zone') || $(this).closest('[data-zone]').attr('data-zone'));
        });
        $(document).on('click', '[data-drawing-save-as]', function (event) { event.preventDefault(); openSaveAs(this.getAttribute('data-drawing-save-as')); });
    });
})(jQuery, window, document);

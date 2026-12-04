// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 */

import Ajax from 'core/ajax';
import {prefetchStrings} from 'core/prefetch';
import {getString} from 'core/str';
import {add as addToast} from 'core/toast';
import Config from 'core/config';
import {markFormAsDirty} from 'core_form/changechecker';
import Notification from 'core/notification';

// Viewers whose annotations were replaced by loadannotations(), which pdf.js does not count as a change.
const replacedviewers = new Set();

var controller = {
    saveannotations: (pdfitemid, fileid) => {
        var pdfjsinstance = window.viewerLib[pdfitemid][fileid];

        pdfjsinstance.PDFViewerApplication.pdfViewer._layerProperties.annotationEditorUIManager?.endCurrentEditing();

        return pdfjsinstance.PDFViewerApplication.pdfDocument.saveDocument()
            .then(pdfdata => {
                const blob = new Blob([pdfdata], {type: "application/pdf"});
                const data = new FormData();
                data.append("annotations", blob, "annotated.pdf");
                data.append('draftitemid', pdfitemid);
                data.append('annotatedfileid', fileid);
                data.append('sesskey', Config.sesskey);

                return fetch(Config.wwwroot + "/local/pdfjs/handlers/uploadannotatedsubmissionajax.php", {
                    method: "POST",
                    body: data,
                })
                    .then(response => response.json())
                    .then(parsedresponse => {
                        if (!parsedresponse.fileid) {
                            throw new Error('Annotations could not be saved');
                        }
                        pdfjsinstance.PDFViewerApplication.pdfDocument.annotationStorage.resetModified();
                        replacedviewers.delete(pdfitemid + '_' + fileid);
                        return true;
                    });
            })
            .catch(() => {
                addToast(getString('annotationssavefailed', 'local_pdfjs'), {type: 'error'});
                return false;
            });
    },

    loadpdf: async function (pdfitemid, fileid, fileurl) {
        var pdfjsinstance = window.viewerLib[pdfitemid][fileid];
        if (pdfjsinstance.PDFViewerApplication.pdfDocument) {
            pdfjsinstance.PDFViewerApplication.pdfDocument.annotationStorage.resetModified();
        }

        return pdfjsinstance.PDFViewerApplication.open({url: fileurl});
    },

    clearannotations: (pdfitemid, fileid, fileurl) => {
        return Ajax.call([{
            methodname: 'local_pdfjs_clearannotations',
            args: {
                draftitemid: pdfitemid,
                fileid: fileid
            },
        }])[0]
            .then((result) => {
                if (!result.success) {
                    addToast(result.message, {type: 'error'});
                    return false;
                }
                controller.loadpdf(pdfitemid, fileid, fileurl);
                addToast(getString('annotationscleared', 'local_pdfjs'), {type: 'success'});
                return true;
            })
            .catch((error) => {
                addToast(error, {type: 'error'});
                return false;
            });
    },

    togglefullscreen: (pdfitemid, fileid) => {
        const iframe = document.getElementById("pdfjsiframe_" + pdfitemid + "_" + fileid);

        if (document.fullscreenElement === iframe) {
            return document.exitFullscreen();
        }

        return iframe.requestFullscreen();
    },
};


/**
 * Whether a viewer's annotations have changed since they were loaded or last saved.
 *
 * @param {String} pdfitemid The viewers' key.
 * @param {String} fileid The file shown in the viewer.
 * @returns {Boolean}
 */
const viewerchanged = (pdfitemid, fileid) =>
    window.viewerLib[pdfitemid][fileid].PDFViewerApplication._hasChanges()
    || replacedviewers.has(pdfitemid + '_' + fileid);

/**
 * The files whose viewers have unsaved annotations.
 *
 * @param {String} pdfitemid The viewers' key.
 * @returns {String[]}
 */
const changedfiles = (pdfitemid) =>
    Object.keys(window.viewerLib?.[pdfitemid] ?? {}).filter(fileid => viewerchanged(pdfitemid, fileid));

/**
 * Whether any of the viewers have unsaved annotations.
 *
 * @param {String} pdfitemid The viewers' key.
 * @returns {Boolean}
 */
export const haschanges = (pdfitemid) => changedfiles(pdfitemid).length > 0;

/**
 * Save the annotations in every viewer that has changes to the current user's draft area.
 *
 * For pages that save their form without submitting it, e.g. by AJAX, which must wait for this first.
 *
 * @param {String} pdfitemid The viewers' key.
 * @returns {Promise<Boolean>} Whether all of them were saved.
 */
export const saveall = (pdfitemid) =>
    Promise.all(changedfiles(pdfitemid).map(fileid => controller.saveannotations(pdfitemid, fileid)))
        .then(results => results.every(Boolean));

/**
 * Replace the annotations in a viewer with those in another copy of the file, to be saved with the form.
 *
 * @param {String} pdfitemid The viewers' key.
 * @param {String} fileid The file shown in the viewer.
 * @param {String} url URL of the annotated copy to load.
 * @returns {Promise}
 */
export const loadannotations = (pdfitemid, fileid, url) => {
    const iframe = document.getElementById("pdfjsiframe_" + pdfitemid + "_" + fileid);

    // Viewers load lazily, so load this one now if it hasn't been opened yet.
    const loaded = new Promise(resolve => {
        if (window.viewerLib?.[pdfitemid]?.[fileid]) {
            resolve();
        } else {
            iframe.addEventListener('load', resolve, {once: true});
            iframe.loading = 'eager';
        }
    });

    return loaded
        .then(() => window.viewerLib[pdfitemid][fileid].PDFViewerApplication.initializedPromise)
        .then(() => {
            replacedviewers.add(pdfitemid + '_' + fileid);
            return window.viewerLib[pdfitemid][fileid].PDFViewerApplication.open({url: url});
        });
};

export const init = async (formwrapperid, pdfitemid) => {
    prefetchStrings('local_pdfjs', [
        'annotationssaved',
        'annotationscleared',
        'annotationssavefailed',
        'saveannotations',
        'clearannotations',
        'fullscreen',
    ]);

    const formwrapper = document.querySelector("#" + (formwrapperid || 'noid') + " form");

    const bc = new BroadcastChannel("pdfjs");

    bc.onmessage = (message) => {
        if (message.data.pdfitemid !== pdfitemid) {
            return;
        }

        // The toolbar's buttons only change the draft, so mark the form, if there is one, as changed to warn before leaving it.
        // The viewer isn't inside the form, so it has to be the one found from formwrapperid.
        if (message.data.message == 'clearannotations') {
            const iframe = document.getElementById("pdfjsiframe_" + message.data.pdfitemid + "_" + message.data.fileid);
            controller.clearannotations(message.data.pdfitemid, message.data.fileid, iframe.dataset.fileurl)
                .then(cleared => cleared && formwrapper && markFormAsDirty(formwrapper))
                .catch(Notification.exception);
        }

        if (message.data.message == 'saveannotations') {
            controller.saveannotations(message.data.pdfitemid, message.data.fileid)
                .then(saved => {
                    if (saved) {
                        addToast(getString('annotationssaved', 'local_pdfjs'), {type: 'success'});
                        if (formwrapper) {
                            markFormAsDirty(formwrapper);
                        }
                    }
                    return saved;
                })
                .catch(Notification.exception);
        }

        if (message.data.message == 'togglefullscreen') {
            controller.togglefullscreen(message.data.pdfitemid, message.data.fileid);
        }
    };

    if (formwrapper) {
        formwrapper.addEventListener("submit", (event => {
            // Cancel throws away any changes, so leave the annotations unsaved.
            if (event.submitter?.name === 'cancel' || event.submitter?.dataset.cancel) {
                return;
            }

            event.preventDefault();

            saveall(pdfitemid).then(saved => {
                // Leave the marker on the form, with the error showing, rather than lose their annotations.
                if (!saved) {
                    return false;
                }

                if (event.submitter.type === 'submit') {
                    const input = window.document.createElement('input');
                    input.setAttribute('type', 'hidden');
                    input.setAttribute('name', event.submitter.name);
                    input.setAttribute('value', event.submitter.value);
                    event.target.appendChild(input);
                }

                for (const fileid in window.viewerLib[pdfitemid]) {
                    window.viewerLib[pdfitemid][fileid].PDFViewerApplication._hasChanges = function () {
                        return false;
                    };
                }

                event.target.submit();
                return true;
            });
        }));
    }
};

<?php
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
 * @package    local_pdfjs
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 */

namespace local_pdfjs\local;

use core\context;
use core\context\user as context_user;
use Exception;
use moodle_exception;
use stdClass;
use stored_file;

class lib {
    public static function register_file_for_annotating(int $fileid): void {
        global $SESSION;

        if (!isset($SESSION)) {
            throw new Exception('session not set');
        }

        if (!isset($SESSION->local_pdfjs_annotatingfiles)) {
            $SESSION->local_pdfjs_annotatingfiles = [];
        }

        if (!in_array($fileid, $SESSION->local_pdfjs_annotatingfiles)) {
            $SESSION->local_pdfjs_annotatingfiles[] = $fileid;
        }
    }

    public static function file_registered_for_annotating(int $fileid): bool {
        global $SESSION;

        return
            isset($SESSION->local_pdfjs_annotatingfiles)
            &&
            in_array($fileid, $SESSION->local_pdfjs_annotatingfiles);
    }

    public static function require_file_registered_for_annotating(int $fileid): void {
        if (!self::file_registered_for_annotating($fileid)) {
            throw new moodle_exception('filenotregisteredforannotating', 'local_pdfjs');
        }
    }

    public static function register_file_for_viewing(int $fileid): void {
        global $SESSION;

        if (!isset($SESSION)) {
            throw new Exception('session not set');
        }

        if (!isset($SESSION->local_pdfjs_viewingfiles)) {
            $SESSION->local_pdfjs_viewingfiles = [];
        }

        if (!in_array($fileid, $SESSION->local_pdfjs_viewingfiles)) {
            $SESSION->local_pdfjs_viewingfiles[] = $fileid;
        }
    }

    public static function file_registered_for_viewing(int $fileid): bool {
        global $SESSION;

        return
            isset($SESSION->local_pdfjs_viewingfiles)
            && in_array($fileid, $SESSION->local_pdfjs_viewingfiles);
    }

    /**
     * Delete the annotations saved against an item.
     *
     * @param context $context The context the annotations are stored in.
     * @param int $pdfitemid The item the annotations belong to.
     */
    public static function remove_annotations(context $context, int $pdfitemid): void {
        get_file_storage()->delete_area_files($context->id, 'local_pdfjs', 'pdfannotations', $pdfitemid);
    }

    /**
     * Copy the stored annotations for an item into a draft area that only the current user can see and change.
     *
     * Annotations are made in the draft area, and only become visible to anyone else when the calling plugin
     * saves the draft against its own item with {@see save_draft()}, in the same way as a form's file manager.
     *
     * @param int|null $draftitemid The draft item id submitted with the form, or 0/null to start a new draft area.
     * @param context $context The context the annotations are stored in.
     * @param int|null $itemid The item whose saved annotations should be copied into the draft, if any.
     * @return int The draft item id.
     */
    public static function prepare_draft(?int $draftitemid, context $context, ?int $itemid = null): int {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $draftitemid = (int)$draftitemid;
        file_prepare_draft_area($draftitemid, $context->id, 'local_pdfjs', 'pdfannotations', $itemid, self::draft_options());

        return $draftitemid;
    }

    /**
     * Save the current user's draft annotations against an item, replacing the annotations stored against it.
     *
     * @param int $draftitemid The draft item id the annotations were made in.
     * @param context $context The context the annotations are stored in.
     * @param int $itemid The item the annotations belong to, e.g. a feedback id.
     */
    public static function save_draft(int $draftitemid, context $context, int $itemid): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        file_save_draft_area_files($draftitemid, $context->id, 'local_pdfjs', 'pdfannotations', $itemid, self::draft_options());
    }

    /**
     * Store the current user's annotated copy of a file in their draft area, replacing their earlier copy of it.
     *
     * @param stored_file $annotatedfile The file that was annotated.
     * @param int $draftitemid The current user's draft item id.
     * @param string $pathname Path to the uploaded annotated PDF.
     * @param int $filesize Size of the uploaded annotated PDF.
     * @return stored_file The annotations in the draft area.
     */
    public static function save_annotations(
        stored_file $annotatedfile,
        int $draftitemid,
        string $pathname,
        int $filesize
    ): stored_file {
        global $CFG, $USER;

        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);

        foreach (self::fetch_draft_annotations($draftitemid) as $sourceid => $existingfile) {
            if ($sourceid == $annotatedfile->get_id()) {
                $existingfile->delete();
            }
        }

        $filerecord = new stdClass();
        $filerecord->component = 'user';
        $filerecord->contextid = $usercontext->id;
        $filerecord->userid = $USER->id;
        $filerecord->filearea = 'draft';
        $filerecord->filename = $annotatedfile->get_filename();
        $filerecord->filepath = '/';
        $filerecord->itemid = $draftitemid;
        $filerecord->license = $CFG->sitedefaultlicense;
        $filerecord->author = fullname($USER);
        // Draft files keep their source in the format file_save_draft_area_files() restores from.
        $filerecord->source = serialize((object)['source' => (string)$annotatedfile->get_id()]);
        $filerecord->filesize = $filesize;

        return $fs->create_file_from_pathname($filerecord, $pathname);
    }

    /**
     * Remove the current user's draft annotations of a file.
     *
     * @param int $draftitemid The current user's draft item id.
     * @param int $fileid The file that was annotated.
     */
    public static function clear_draft_annotations(int $draftitemid, int $fileid): void {
        foreach (self::fetch_draft_annotations($draftitemid) as $sourceid => $file) {
            if ($sourceid == $fileid) {
                $file->delete();
            }
        }
    }

    /**
     * The current user's draft annotations, keyed by the id of the file that was annotated.
     *
     * @param int $draftitemid The current user's draft item id.
     * @return stored_file[]
     */
    public static function fetch_draft_annotations(int $draftitemid): array {
        global $USER;

        $files = get_file_storage()->get_area_files(
            context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        );

        $annotations = [];
        foreach ($files as $file) {
            $source = $file->get_source() ? unserialize_object($file->get_source()) : null;
            if (isset($source->source)) {
                $annotations[$source->source] = $file;
            }
        }

        return $annotations;
    }

    /**
     * The saved annotations for an item.
     *
     * @param context $context The context the annotations are stored in.
     * @param int $pdfitemid The item the annotations belong to.
     * @return stored_file[]
     */
    public static function fetch_annotations(context $context, int $pdfitemid): array {
        return get_file_storage()->get_area_files(
            $context->id,
            'local_pdfjs',
            'pdfannotations',
            $pdfitemid,
            'id',
            false
        );
    }

    /**
     * Options for the annotations draft area: one annotated copy per file, with no limits of its own.
     *
     * @return array
     */
    private static function draft_options(): array {
        return ['subdirs' => 0, 'maxbytes' => 0, 'maxfiles' => -1];
    }
}

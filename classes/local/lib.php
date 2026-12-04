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
     * Given a key, the draft area is remembered for the rest of the user's session, so reloading the page or coming
     * back to it later keeps annotations saved to the draft. It is started again if the item's saved annotations
     * have changed since, once core deletes the draft area after four days, or after {@see discard_draft()}.
     *
     * When the form is shown again, e.g. after a validation error, carry on with the draft item id it submitted instead.
     *
     * @param context $context The context the annotations are stored in.
     * @param int|null $itemid The item whose saved annotations should be copied into the draft, if any.
     * @param string|null $key What is being annotated, unique within the context, to reuse the draft area for it.
     *     Without one, a new draft area is started every time.
     * @return int The draft item id.
     */
    public static function prepare_draft(context $context, ?int $itemid = null, ?string $key = null): int {
        global $SESSION;

        if ($key === null) {
            return self::new_draft($context, $itemid);
        }

        $savedstate = self::saved_state($context, $itemid);
        $draftitemid = self::remembered_draft($context, $key, $savedstate) ?? self::new_draft($context, $itemid);
        $SESSION->local_pdfjs_drafts[$context->id][$key] = (object)[
            'draftitemid' => $draftitemid,
            'savedstate' => $savedstate,
        ];

        return $draftitemid;
    }

    /**
     * Start a new draft area, holding the item's saved annotations if it has any.
     *
     * @param context $context
     * @param int|null $itemid
     * @return int The draft item id.
     */
    private static function new_draft(context $context, ?int $itemid): int {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $draftitemid = 0;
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

        // The draft has been used, so the next time the item is annotated starts from what was saved.
        self::forget_draft($draftitemid);
    }

    /**
     * Throw away the current user's draft annotations, e.g. when they cancel the form.
     *
     * @param int $draftitemid The draft item id the annotations were made in.
     */
    public static function discard_draft(int $draftitemid): void {
        global $USER;

        get_file_storage()->delete_area_files(context_user::instance($USER->id)->id, 'user', 'draft', $draftitemid);
        self::forget_draft($draftitemid);
    }

    /**
     * The draft area remembered for something being annotated, if it still exists and is still up to date.
     *
     * @param context $context
     * @param string $key
     * @param string $savedstate The saved annotations' state now, from {@see saved_state()}.
     * @return int|null The draft item id.
     */
    private static function remembered_draft(context $context, string $key, string $savedstate): ?int {
        global $SESSION, $USER;

        $draft = $SESSION->local_pdfjs_drafts[$context->id][$key] ?? null;
        if (!$draft) {
            return null;
        }

        // Core deletes draft areas after four days. Empty ones have nothing worth keeping either.
        $usercontextid = context_user::instance($USER->id)->id;
        $exists = get_file_storage()->file_exists($usercontextid, 'user', 'draft', $draft->draftitemid, '/', '.');

        if (!$exists || $draft->savedstate !== $savedstate) {
            // Someone has saved other annotations since, which this draft would overwrite.
            self::discard_draft($draft->draftitemid);
            return null;
        }

        return $draft->draftitemid;
    }

    /**
     * Stop reusing a draft area.
     *
     * @param int $draftitemid
     */
    private static function forget_draft(int $draftitemid): void {
        global $SESSION;

        foreach ($SESSION->local_pdfjs_drafts ?? [] as $contextid => $drafts) {
            foreach ($drafts as $key => $draft) {
                if ($draft->draftitemid == $draftitemid) {
                    unset($SESSION->local_pdfjs_drafts[$contextid][$key]);
                }
            }
        }
    }

    /**
     * A fingerprint of the annotations saved against an item, to tell whether they have changed.
     *
     * File times can't be used, as saving a draft keeps the draft files' times.
     *
     * @param context $context
     * @param int|null $itemid
     * @return string
     */
    private static function saved_state(context $context, ?int $itemid): string {
        if (!$itemid) {
            return '';
        }

        $files = [];
        foreach (self::fetch_annotations($context, $itemid) as $file) {
            $files[] = $file->get_source() . ':' . $file->get_contenthash();
        }
        sort($files);

        return sha1(implode(',', $files));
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
     * Whether the current user's draft annotations differ from those saved against an item.
     *
     * @param int $draftitemid The current user's draft item id.
     * @param context $context The context the annotations are stored in.
     * @param int|null $itemid The item the annotations are saved against, or null if it has not been saved yet.
     * @return bool
     */
    public static function draft_differs(int $draftitemid, context $context, ?int $itemid): bool {
        $draft = [];
        foreach (self::fetch_draft_annotations($draftitemid) as $sourceid => $file) {
            $draft[$sourceid] = $file->get_contenthash();
        }

        $saved = [];
        if ($itemid) {
            foreach (self::fetch_annotations($context, $itemid) as $file) {
                $saved[$file->get_source()] = $file->get_contenthash();
            }
        }

        ksort($draft);
        ksort($saved);

        return $draft != $saved;
    }

    /**
     * Point restored annotations at the restored copies of the files they annotate.
     *
     * Each annotation records the id of the file it annotates as its source, and restored files get new ids.
     * Call this once the annotated files and the annotations have both been restored, while the restore's
     * temporary tables still exist. Annotations whose file was not restored are deleted, as nothing can show them.
     *
     * @param string $restoreid The restore's id.
     * @param int $oldcontextid The context the files were backed up from.
     * @param int $newcontextid The context they were restored to.
     * @param string $component Component of the annotated files, e.g. assignsubmission_file.
     * @param string $filearea File area of the annotated files.
     * @param callable $mapitemid Given an annotated file's old item id, returns its new one, or false if it was not restored.
     * @param int|null $itemid Only remap the annotations saved against this item, or null for all in the context.
     */
    public static function remap_sources_after_restore(
        string $restoreid,
        int $oldcontextid,
        int $newcontextid,
        string $component,
        string $filearea,
        callable $mapitemid,
        ?int $itemid = null
    ): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $fs = get_file_storage();
        $annotations = $fs->get_area_files($newcontextid, 'local_pdfjs', 'pdfannotations', $itemid ?? false, 'id', false);
        if (empty($annotations)) {
            return;
        }

        // The backed up annotated files, keyed by their old ids.
        $oldfiles = [];
        $records = $DB->get_recordset('backup_files_temp', [
            'backupid' => $restoreid,
            'contextid' => $oldcontextid,
            'component' => $component,
            'filearea' => $filearea,
        ]);
        foreach ($records as $record) {
            $oldfile = (object)\backup_controller_dbops::decode_backup_temp_info($record->info);
            $oldfiles[$oldfile->id] = $oldfile;
        }
        $records->close();

        foreach ($annotations as $annotation) {
            $oldfile = $oldfiles[$annotation->get_source()] ?? null;
            $newitemid = $oldfile ? $mapitemid((int)$oldfile->itemid) : false;
            $newfile = $newitemid ? $fs->get_file(
                $newcontextid,
                $component,
                $filearea,
                $newitemid,
                $oldfile->filepath,
                $oldfile->filename
            ) : false;

            if ($newfile) {
                $annotation->set_source((string)$newfile->get_id());
            } else {
                $annotation->delete();
            }
        }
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

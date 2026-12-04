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
 * Privacy provider for local_pdfjs.
 *
 * @package    local_pdfjs
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 */

namespace local_pdfjs\privacy;

use context;
use local_pdfjs\local\lib;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\provider as metadata_provider;
use core_privacy\local\request\subsystem\plugin_provider;
use core_privacy\local\request\writer;

/**
 * Privacy provider for local_pdfjs.
 *
 * Annotated copies of PDFs are stored against items that belong to the plugin showing the PDF, such as a marker's
 * feedback in a coursework. Only that plugin knows who each item relates to, so it exports and deletes the
 * annotations along with its own data using the methods here.
 */
class provider implements metadata_provider, plugin_provider {
    /**
     * Describe the data stored by this plugin.
     *
     * @param collection $collection The collection to add metadata to.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');

        return $collection;
    }

    /**
     * Export the annotations stored against an item.
     *
     * @param context $context The context the annotations are stored in.
     * @param int $itemid The item the annotations belong to.
     * @param array $subcontext Where to export them to within the context.
     */
    public static function export_annotations(context $context, int $itemid, array $subcontext): void {
        writer::with_context($context)->export_area_files($subcontext, 'local_pdfjs', 'pdfannotations', $itemid);
    }

    /**
     * Delete the annotations stored against an item.
     *
     * @param context $context The context the annotations are stored in.
     * @param int $itemid The item the annotations belong to.
     */
    public static function delete_annotations(context $context, int $itemid): void {
        lib::remove_annotations($context, $itemid);
    }

    /**
     * Delete the annotations stored against several items.
     *
     * @param context $context The context the annotations are stored in.
     * @param int[] $itemids The items the annotations belong to.
     */
    public static function delete_annotations_for_items(context $context, array $itemids): void {
        global $DB;

        if (empty($itemids)) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($itemids, SQL_PARAMS_NAMED);
        get_file_storage()->delete_area_files_select($context->id, 'local_pdfjs', 'pdfannotations', $insql, $params);
    }

    /**
     * Delete all annotations stored in a context.
     *
     * @param context $context The context the annotations are stored in.
     */
    public static function delete_annotations_in_context(context $context): void {
        get_file_storage()->delete_area_files($context->id, 'local_pdfjs', 'pdfannotations');
    }
}

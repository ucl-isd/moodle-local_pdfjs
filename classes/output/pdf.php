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

namespace local_pdfjs\output;

use context;
use local_pdfjs\local\lib;
use moodle_url;
use renderable;
use renderer_base;
use stdClass;
use stored_file;
use templatable;

class pdf implements renderable, templatable {
    /** @var stored_file[] */
    private array $files;
    private context $context;
    private ?int $pdfitemid;
    private ?int $draftitemid;
    private string $component;
    private string $formwrapperid;
    private bool $readonly;

    /**
     * Show PDFs with any annotations saved against an item, without annotation tools.
     *
     * @param stored_file[] $files The files to show.
     * @param context $context Context the annotations are stored in, probably an activity.
     * @param string $component Component the files belong to, e.g. mod_coursework.
     * @param int|null $pdfitemid Item whose saved annotations are shown, e.g. a feedback id, or null for none.
     * @return self
     */
    public static function for_viewing(array $files, context $context, string $component, ?int $pdfitemid = null): self {
        return new self($files, $context, $component, $pdfitemid, null, '');
    }

    /**
     * Show PDFs with annotation tools, keeping the annotations in the current user's draft area.
     *
     * @param stored_file[] $files The files to annotate.
     * @param context $context Context the annotations are stored in, probably an activity.
     * @param string $component Component the files belong to, e.g. mod_coursework.
     * @param int $draftitemid The current user's draft area for annotations, from {@see lib::prepare_draft()}.
     * @param string $formwrapperid ID of the element around the form whose submission saves the annotations.
     * @return self
     */
    public static function for_annotating(
        array $files,
        context $context,
        string $component,
        int $draftitemid,
        string $formwrapperid = ''
    ): self {
        return new self($files, $context, $component, null, $draftitemid, $formwrapperid);
    }

    /**
     * Use {@see for_viewing()} or {@see for_annotating()}.
     *
     * @param stored_file[] $files
     * @param context $context
     * @param string $component
     * @param int|null $pdfitemid
     * @param int|null $draftitemid
     * @param string $formwrapperid
     */
    private function __construct(
        array $files,
        context $context,
        string $component,
        ?int $pdfitemid,
        ?int $draftitemid,
        string $formwrapperid
    ) {
        $this->files = $files;
        $this->context = $context;
        $this->component = $component;
        $this->pdfitemid = $pdfitemid;
        $this->draftitemid = $draftitemid;
        $this->formwrapperid = $formwrapperid;
        $this->readonly = $draftitemid === null;
    }

    /**
     * Export this data so it can be used as the context for a mustache template.
     *
     * @param renderer_base $output The renderer
     * @return stdClass Data to be used by the template
     */
    public function export_for_template(renderer_base $output): stdClass {

        $template = new stdClass();

        $template->formwrapperid = $this->readonly ? null : $this->formwrapperid;
        $template->pdfitemid = $this->get_viewer_key();
        $template->files = [];

        $annotatedfiles = $this->get_file_annotations();
        $isfirst = true;
        foreach ($this->files as $file) {
            if ($file->get_mimetype() !== 'application/pdf') {
                continue;
            }

            $model = [
                'filename' => $file->get_filename(),
                'fileurl' => moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    $this->component,
                    $file->get_filearea(),
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename()
                ),
                'fileid' => $file->get_id(),
                'isfirst' => $isfirst,
            ];
            $isfirst = false;

            if (isset($annotatedfiles[$file->get_id()])) {
                $annotatedfile = $annotatedfiles[$file->get_id()];
                if ($this->draftitemid) {
                    // Draft files are only served to their owner, by draftfile.php.
                    $model['annotatedfileurl'] = moodle_url::make_draftfile_url(
                        $annotatedfile->get_itemid(),
                        $annotatedfile->get_filepath(),
                        $annotatedfile->get_filename()
                    );
                } else {
                    $model['annotatedfileurl'] = moodle_url::make_pluginfile_url(
                        $annotatedfile->get_contextid(),
                        $annotatedfile->get_component(),
                        $annotatedfile->get_filearea(),
                        $annotatedfile->get_itemid(),
                        $annotatedfile->get_filepath(),
                        $annotatedfile->get_filename()
                    );
                    lib::register_file_for_viewing($annotatedfile->get_id());
                }
            }

            if (!$this->readonly) {
                lib::register_file_for_annotating($file->get_id());
            }
            $pdfviewerurl = new moodle_url(
                "/local/pdfjs/lib/pdfjs/web/viewer.html",
                [
                    'readonly' => $this->readonly,
                    'pdfitemid' => $this->get_viewer_key(),
                    'fileid' => $file->get_id(),
                    'filepath' => $model['annotatedfileurl'] ?? $model['fileurl'],
                ]
            );
            $model['pdfviewerurl'] = $pdfviewerurl->out();

            $template->files[] = (object)$model;
        }

        $template->readonly = $this->readonly;

        return $template;
    }

    // Read only viewers of the annotated files, keyed by filename.
    public function get_pdfjs_file_viewers(): array {
        $retval = [];

        foreach ($this->get_annotatedfile_urls() as $filename => $fileurl) {
            $retval[$filename] = new moodle_url(
                "/local/pdfjs/lib/pdfjs/web/viewer.html",
                ['filepath' => $fileurl, 'readonly' => true]
            );
        }

        return $retval;
    }

    /**
     * Export this data so it can be used as the context for a mustache template.
     *
     * @param renderer_base $output The renderer
     * @return stdClass Data to be used by the template
     */
    public function get_annotatedfile_urls(): array {
        $retval = [];

        $annotatedfiles = $this->get_file_annotations();
        foreach ($this->files as $file) {
            if ($file->get_mimetype() !== 'application/pdf') {
                continue;
            }
            lib::register_file_for_viewing($file->get_id());

            if (isset($annotatedfiles[$file->get_id()])) {
                $annotatedfile = $annotatedfiles[$file->get_id()];

                $retval[$file->get_filename()] = moodle_url::make_pluginfile_url(
                    $annotatedfile->get_contextid(),
                    'local_pdfjs',
                    $annotatedfile->get_filearea(),
                    $annotatedfile->get_itemid(),
                    $annotatedfile->get_filepath(),
                    $annotatedfile->get_filename()
                );
                lib::register_file_for_viewing($annotatedfile->get_id());
            }
        }

        return $retval;
    }

    /**
     * Key the page's viewers are registered under: the draft area being annotated, or the item being shown.
     *
     * @return int
     */
    private function get_viewer_key(): int {
        return $this->draftitemid ?? $this->pdfitemid ?? 0;
    }

    /**
     * Annotated copies of the files, keyed by the id of the file that was annotated.
     *
     * @return stored_file[]
     */
    private function get_file_annotations(): array {
        if ($this->draftitemid) {
            return lib::fetch_draft_annotations($this->draftitemid);
        }

        if ($this->pdfitemid === null) {
            return [];
        }

        $annotatedfiles = [];
        foreach (lib::fetch_annotations($this->context, $this->pdfitemid) as $file) {
            if ($file->is_directory()) {
                continue;
            }

            $annotatedfiles[$file->get_source()] = $file;
        }

        return $annotatedfiles;
    }
}

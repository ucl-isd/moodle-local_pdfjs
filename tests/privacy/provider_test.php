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
 * Tests for the local_pdfjs privacy provider.
 *
 * @package    local_pdfjs
 * @copyright  2026 onwards University College London {@link https://www.ucl.ac.uk/}
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 */

namespace local_pdfjs\privacy;

use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * Tests for the local_pdfjs privacy provider.
 *
 * @group local_pdfjs
 * @covers \local_pdfjs\privacy\provider
 */
final class provider_test extends provider_testcase {
    /** @var context_module Context the annotations are stored in. */
    private context_module $context;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $this->context = context_module::instance($assign->cmid);
    }

    public function test_get_metadata(): void {
        $items = provider::get_metadata(new collection('local_pdfjs'))->get_collection();

        $this->assertCount(1, $items);
        $this->assertEquals('core_files', reset($items)->get_name());
    }

    public function test_export_annotations(): void {
        $this->create_annotation(5, 'first.pdf');
        $this->create_annotation(6, 'other.pdf');

        provider::export_annotations($this->context, 5, ['Annotations']);

        $files = writer::with_context($this->context)->get_files(['Annotations']);
        $this->assertEquals(['first.pdf'], array_keys($files));
    }

    public function test_delete_annotations(): void {
        $this->create_annotation(5, 'first.pdf');
        $this->create_annotation(6, 'other.pdf');

        provider::delete_annotations($this->context, 5);

        $this->assertEquals(['other.pdf'], $this->annotation_filenames());
    }

    public function test_delete_annotations_for_items(): void {
        $this->create_annotation(5, 'first.pdf');
        $this->create_annotation(6, 'second.pdf');
        $this->create_annotation(7, 'other.pdf');

        provider::delete_annotations_for_items($this->context, [5, 6]);
        provider::delete_annotations_for_items($this->context, []);

        $this->assertEquals(['other.pdf'], $this->annotation_filenames());
    }

    public function test_delete_annotations_in_context(): void {
        $this->create_annotation(5, 'first.pdf');
        $this->create_annotation(6, 'other.pdf');

        provider::delete_annotations_in_context($this->context);

        $this->assertEmpty($this->annotation_filenames());
    }

    /**
     * Store an annotated PDF against an item.
     *
     * @param int $itemid The item the annotations belong to.
     * @param string $filename The file name.
     */
    private function create_annotation(int $itemid, string $filename): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'local_pdfjs',
            'filearea' => 'pdfannotations',
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => $filename,
        ], 'annotated');
    }

    /**
     * Names of the annotated files left in the context.
     *
     * @return string[]
     */
    private function annotation_filenames(): array {
        $files = get_file_storage()->get_area_files($this->context->id, 'local_pdfjs', 'pdfannotations', false, 'filename', false);

        return array_values(array_map(fn($file) => $file->get_filename(), $files));
    }
}

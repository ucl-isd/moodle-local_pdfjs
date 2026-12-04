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

use advanced_testcase;
use context_module;
use context_user;
use stored_file;

/**
 * @group local_pdfjs
 * @covers \local_pdfjs\local\lib
 */
final class lib_test extends advanced_testcase {
    private context_module $context;
    private \stdClass $student;
    private \stdClass $teacher;
    private \stdClass $otherteacher;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $this->context = context_module::instance($assign->cmid);
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->otherteacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
    }

    public function test_save_annotations_creates_draft_file(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context);

        $annotationfile = lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('annotated'), 9);

        $this->assertEquals(context_user::instance($this->teacher->id)->id, $annotationfile->get_contextid());
        $this->assertEquals('user', $annotationfile->get_component());
        $this->assertEquals('draft', $annotationfile->get_filearea());
        $this->assertEquals($draftitemid, $annotationfile->get_itemid());
        $this->assertEquals('submission.pdf', $annotationfile->get_filename());
        $this->assertEquals($this->teacher->id, $annotationfile->get_userid());
        $this->assertEquals('annotated', $annotationfile->get_content());
        $this->assertEquals(
            [$submissionfile->get_id() => $annotationfile->get_id()],
            $this->file_ids(lib::fetch_draft_annotations($draftitemid))
        );
        $this->assertEmpty($this->fetch_annotation_files($submissionfile->get_itemid()));
    }

    public function test_save_annotations_replaces_draft_copy(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $otherfile = $this->create_submission_file('other.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context);

        $otherannotation = lib::save_annotations($otherfile, $draftitemid, $this->create_upload('other'), 5);
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('first'), 5);
        $annotationfile = lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('second'), 6);

        $this->assertEquals(
            [$otherfile->get_id() => $otherannotation->get_id(), $submissionfile->get_id() => $annotationfile->get_id()],
            $this->file_ids(lib::fetch_draft_annotations($draftitemid))
        );
        $this->assertEquals('second', $annotationfile->get_content());
    }

    public function test_drafts_are_private_to_their_user(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context);
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('teacher'), 7);

        $this->setUser($this->otherteacher);
        $this->assertEmpty(lib::fetch_draft_annotations($draftitemid));
        $otherdraftitemid = lib::prepare_draft($this->context);
        $this->assertEmpty(lib::fetch_draft_annotations($otherdraftitemid));
        lib::clear_draft_annotations($draftitemid, $submissionfile->get_id());

        $this->setUser($this->teacher);
        $this->assertCount(1, lib::fetch_draft_annotations($draftitemid));
    }

    public function test_save_draft_stores_annotations_against_item(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context);
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('annotated'), 9);

        lib::save_draft($draftitemid, $this->context, 42);

        $annotations = $this->fetch_annotation_files(42);
        $this->assertCount(1, $annotations);
        $annotation = reset($annotations);
        $this->assertEquals($submissionfile->get_id(), $annotation->get_source());
        $this->assertEquals($this->teacher->id, $annotation->get_userid());
        $this->assertEquals('annotated', $annotation->get_content());
    }

    public function test_prepare_draft_copies_saved_annotations_for_editing(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $otherfile = $this->create_submission_file('other.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context);
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('first'), 5);
        lib::save_annotations($otherfile, $draftitemid, $this->create_upload('other'), 5);
        lib::save_draft($draftitemid, $this->context, 42);

        $editdraftitemid = lib::prepare_draft($this->context, 42);
        $drafts = lib::fetch_draft_annotations($editdraftitemid);
        $this->assertEqualsCanonicalizing([$submissionfile->get_id(), $otherfile->get_id()], array_keys($drafts));

        lib::save_annotations($submissionfile, $editdraftitemid, $this->create_upload('second'), 6);
        lib::clear_draft_annotations($editdraftitemid, $otherfile->get_id());
        lib::save_draft($editdraftitemid, $this->context, 42);

        $annotations = $this->fetch_annotation_files(42);
        $this->assertCount(1, $annotations);
        $annotation = reset($annotations);
        $this->assertEquals($submissionfile->get_id(), $annotation->get_source());
        $this->assertEquals('second', $annotation->get_content());
    }

    public function test_save_draft_keeps_other_items(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context);
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('first'), 5);
        lib::save_draft($draftitemid, $this->context, 42);

        $this->setUser($this->otherteacher);
        $otherdraftitemid = lib::prepare_draft($this->context);
        lib::save_annotations($submissionfile, $otherdraftitemid, $this->create_upload('second'), 6);
        lib::save_draft($otherdraftitemid, $this->context, 43);

        $first = $this->fetch_annotation_files(42);
        $second = $this->fetch_annotation_files(43);
        $this->assertEquals('first', reset($first)->get_content());
        $this->assertEquals('second', reset($second)->get_content());
    }

    public function test_prepare_draft_reuses_draft_by_key(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context, 42, 'submission1');
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('unsaved'), 7);

        // Reloading the page keeps the draft, and its annotations.
        $this->assertEquals($draftitemid, lib::prepare_draft($this->context, 42, 'submission1'));
        $this->assertEquals('unsaved', lib::fetch_draft_annotations($draftitemid)[$submissionfile->get_id()]->get_content());

        // Other keys get their own, whether or not anything has been saved yet.
        $this->assertNotEquals($draftitemid, lib::prepare_draft($this->context, 42, 'submission2'));
        $this->assertNotEquals($draftitemid, lib::prepare_draft($this->context, null, 'submission3'));
    }

    public function test_prepare_draft_does_not_reuse_draft_without_key(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context, 42);
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('unsaved'), 7);

        $this->assertNotEquals($draftitemid, lib::prepare_draft($this->context, 42));
    }

    public function test_prepare_draft_does_not_reuse_empty_draft(): void {
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context, 42, 'submission1');

        $this->assertNotEquals($draftitemid, lib::prepare_draft($this->context, 42, 'submission1'));
    }

    public function test_prepare_draft_starts_again_after_saving(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context, 42, 'submission1');
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('saved'), 5);
        lib::save_draft($draftitemid, $this->context, 42);

        $newdraftitemid = lib::prepare_draft($this->context, 42, 'submission1');

        $this->assertNotEquals($draftitemid, $newdraftitemid);
        $this->assertEquals('saved', lib::fetch_draft_annotations($newdraftitemid)[$submissionfile->get_id()]->get_content());
    }

    public function test_prepare_draft_starts_again_when_saved_annotations_change(): void {
        global $SESSION;

        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context, 42, 'submission1');
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('mine'), 4);
        $teachersession = $SESSION;

        // Someone else saves annotations against the item, in their own session, which the draft would overwrite.
        $this->setUser($this->otherteacher);
        $otherdraftitemid = lib::prepare_draft($this->context);
        lib::save_annotations($submissionfile, $otherdraftitemid, $this->create_upload('theirs'), 6);
        lib::save_draft($otherdraftitemid, $this->context, 42);

        $this->setUser($this->teacher);
        $SESSION = $teachersession;
        $newdraftitemid = lib::prepare_draft($this->context, 42, 'submission1');

        $this->assertNotEquals($draftitemid, $newdraftitemid);
        $this->assertEmpty(lib::fetch_draft_annotations($draftitemid));
        $this->assertEquals('theirs', lib::fetch_draft_annotations($newdraftitemid)[$submissionfile->get_id()]->get_content());
    }

    public function test_discard_draft(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);
        $draftitemid = lib::prepare_draft($this->context, 42, 'submission1');
        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('unsaved'), 7);

        lib::discard_draft($draftitemid);

        $this->assertEmpty(lib::fetch_draft_annotations($draftitemid));
        $this->assertNotEquals($draftitemid, lib::prepare_draft($this->context, 42, 'submission1'));
    }

    public function test_draft_differs_from_saved_annotations(): void {
        $submissionfile = $this->create_submission_file('submission.pdf');
        $this->setUser($this->teacher);

        // An empty draft for an item with nothing saved has no changes.
        $draftitemid = lib::prepare_draft($this->context);
        $this->assertFalse(lib::draft_differs($draftitemid, $this->context, null));
        $this->assertFalse(lib::draft_differs($draftitemid, $this->context, 42));

        lib::save_annotations($submissionfile, $draftitemid, $this->create_upload('first'), 5);
        $this->assertTrue(lib::draft_differs($draftitemid, $this->context, null));
        $this->assertTrue(lib::draft_differs($draftitemid, $this->context, 42));

        // Once saved, a draft prepared from them has no changes until they are changed.
        lib::save_draft($draftitemid, $this->context, 42);
        $editdraftitemid = lib::prepare_draft($this->context, 42);
        $this->assertFalse(lib::draft_differs($editdraftitemid, $this->context, 42));

        lib::save_annotations($submissionfile, $editdraftitemid, $this->create_upload('second'), 6);
        $this->assertTrue(lib::draft_differs($editdraftitemid, $this->context, 42));

        lib::clear_draft_annotations($editdraftitemid, $submissionfile->get_id());
        $this->assertTrue(lib::draft_differs($editdraftitemid, $this->context, 42));
    }

    private function create_submission_file(string $filename): stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id,
            'component' => 'assignsubmission_file',
            'filearea' => 'submission_files',
            'itemid' => 1,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $this->student->id,
        ], 'original');
    }

    private function create_upload(string $content): string {
        $pathname = make_request_directory() . '/annotated.pdf';
        file_put_contents($pathname, $content);

        return $pathname;
    }

    private function fetch_annotation_files(int $pdfitemid): array {
        return lib::fetch_annotations($this->context, $pdfitemid);
    }

    private function file_ids(array $files): array {
        return array_map(fn(stored_file $file) => $file->get_id(), $files);
    }
}

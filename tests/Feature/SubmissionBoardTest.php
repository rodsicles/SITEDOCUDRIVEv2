<?php

namespace Tests\Feature;

use App\Models\Folder;
use App\Models\SchoolYear;
use App\Models\TeachingGuide;
use App\Models\User;
use App\Services\AcademicHierarchyService;
use App\Services\SubmissionBoardService;
use App\Services\TeachingGuideSyncService;
use App\Support\IteSubjects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SubmissionBoardTest extends TestCase
{
    use RefreshDatabase;

    private function semester(string $prefix): Folder
    {
        app(AcademicHierarchyService::class)->ensureActiveSchoolYearStructures();

        return Folder::where('slug', 'like', $prefix.'-1st-%')->where('school_year_id', SchoolYear::activeId())->firstOrFail();
    }

    public function test_tg_and_eq_tabs_always_use_the_board(): void
    {
        $faculty = User::where('username', 'faculty')->firstOrFail();

        $eq = $this->actingAs($faculty)->get(route('faculty.documents', ['tab' => 'exam-questionnaires']))
            ->assertOk()
            ->assertSee('data-submission-board', false)
            ->assertDontSee('Folder view')
            ->assertSee('My courses only')
            ->assertSee('role="tablist"', false)
            ->assertSeeInOrder(['data-term-tab="prelims"', 'data-term-tab="midterms"', 'data-term-tab="finals"'], false)
            ->assertSeeInOrder(['TOS · Table of Specifications', 'TOQ · Table of Questions'])
            ->assertDontSee('Whole semester')
            ->assertDontSee('Revision requested');
        foreach (['Aug', 'Oct', 'Dec'] as $month) {
            $this->assertStringNotContainsString($month.' –', $eq->getContent(), 'Term tabs show no month ranges.');
        }

        $this->get(route('faculty.documents', ['tab' => 'teaching-guides']))
            ->assertOk()
            ->assertSee('Whole semester')
            ->assertDontSee('role="tablist"', false)
            ->assertSeeInOrder(['TG · Teaching Guide', 'LB · Lab Manual']);

        // The old folder view is gone: ?view=folders and folder links open the board instead.
        $this->get(route('faculty.documents', ['tab' => 'exam-questionnaires', 'view' => 'folders']))
            ->assertOk()->assertSee('data-submission-board', false)->assertDontSee('Folder view');
        $semester = $this->semester('eq');
        $this->get(route('faculty.documents', ['tab' => 'exam-questionnaires', 'folder' => $semester->folder_id]))
            ->assertOk()->assertSee('data-submission-board', false)->assertDontSee('breadcrumb-nav', false);

        // Document search results still list files, with a way back to the board.
        $this->get(route('faculty.documents', ['tab' => 'exam-questionnaires', 'search' => 'syllabus']))
            ->assertOk()->assertDontSee('data-submission-board', false)->assertSee('Back to board');

        // Other tabs keep their folder browsing.
        $this->get(route('faculty.documents', ['tab' => 'academics']))->assertOk()->assertDontSee('data-submission-board', false);
    }

    public function test_old_folder_links_open_the_board_on_that_semester_term_and_cell(): void
    {
        $faculty = User::where('username', 'faculty')->firstOrFail();
        $subject = IteSubjects::labelsForUser($faculty)[0] ?? $this->markTestSkipped('No courses for faculty.');
        $semester = $this->semester('eq');
        $leaf = Folder::findOrFail($this->actingAs($faculty)->postJson(route('upload-destinations.slot'), ['folder' => $semester->folder_id, 'subject' => $subject, 'term' => 'finals', 'kind' => 'tos'])->json('id'));

        $this->get(route('faculty.documents', ['tab' => 'exam-questionnaires', 'folder' => $leaf->folder_id]))
            ->assertOk()
            ->assertSee('data-submission-board', false)
            ->assertSee('data-active-term="finals"', false)
            ->assertSee('data-focus-folder="'.$leaf->folder_id.'"', false)
            ->assertSee('data-folder-id="'.$leaf->folder_id.'"', false);

        $this->get(route('faculty.documents', ['tab' => 'exam-questionnaires', 'folder' => $leaf->parent_id]))
            ->assertOk()->assertSee('data-focus-term="finals"', false)->assertSee('data-focus-folder=""', false);
    }

    public function test_plus_cell_resolves_the_exact_upload_folder_and_rejects_mismatches(): void
    {
        $faculty = User::where('username', 'faculty')->firstOrFail();
        $subject = IteSubjects::labelsForUser($faculty)[0] ?? $this->markTestSkipped('No courses for faculty.');
        $hierarchy = app(AcademicHierarchyService::class);
        $eq = $this->semester('eq');
        $tg = $this->semester('tg');

        $id = $this->actingAs($faculty)->postJson(route('upload-destinations.slot'), ['folder' => $eq->folder_id, 'subject' => $subject, 'term' => 'midterms', 'kind' => 'toq'])
            ->assertOk()->json('id');
        $leaf = Folder::findOrFail($id);
        $this->assertTrue($hierarchy->isEqUploadLeafFolder($leaf));
        $this->assertSame('TOQ', $leaf->folder_name);
        $this->assertSame('Midterm', $hierarchy->examTypeFromEqUploadFolder($leaf));
        $this->assertSame($subject, $hierarchy->subjectLabelFromEqUploadFolder($leaf));

        $lb = Folder::findOrFail($this->postJson(route('upload-destinations.slot'), ['folder' => $tg->folder_id, 'subject' => $subject, 'kind' => 'lb'])->assertOk()->json('id'));
        $this->assertTrue($hierarchy->isTgUploadLeafFolder($lb));
        $this->assertSame('LB', $lb->folder_name);

        $this->postJson(route('upload-destinations.slot'), ['folder' => $eq->folder_id, 'subject' => $subject, 'kind' => 'tg'])->assertStatus(422);
        $this->postJson(route('upload-destinations.slot'), ['folder' => $eq->folder_id, 'subject' => 'Not a course', 'term' => 'prelims', 'kind' => 'tos'])->assertStatus(422);
    }

    public function test_board_cells_show_files_and_review_state_for_reviewers(): void
    {
        Storage::fake('local'); Queue::fake(); config(['filesystems.upload_disk' => 'local']);
        $faculty = User::where('username', 'faculty')->firstOrFail();
        $dean = User::where('username', 'dean')->firstOrFail();
        $subject = IteSubjects::labelsForUser($faculty)[0] ?? $this->markTestSkipped('No courses for faculty.');
        $tg = $this->semester('tg');
        $leaf = Folder::findOrFail($this->actingAs($faculty)->postJson(route('upload-destinations.slot'), ['folder' => $tg->folder_id, 'subject' => $subject, 'kind' => 'tg'])->json('id'));

        Storage::disk('local')->put('teaching-guides/board.pdf', '%PDF-1.4 board');
        $guide = TeachingGuide::create([
            'user_id' => $faculty->id, 'title' => 'Board Guide', 'file_path' => 'teaching-guides/board.pdf', 'original_filename' => 'board.pdf',
            'file_type' => 'pdf', 'subject' => $subject, 'folder_id' => $leaf->folder_id, 'school_year_id' => SchoolYear::activeId(),
            'semester' => '1st', 'academic_year' => '2026-2027', 'status' => 'approved',
        ]);
        app(TeachingGuideSyncService::class)->syncDocumentFromGuide($guide, $faculty, []);
        $guide->refresh()->document->update(['folder_id' => $leaf->folder_id]);

        $board = app(SubmissionBoardService::class)->build($dean, 'teaching-guides', $this->category('tg-category', $dean), $tg->folder_id, 'dean');
        $cell = collect($board['rows'])->flatMap(fn ($row) => $row['cells'])->firstWhere('folderId', $leaf->folder_id);
        $this->assertSame(1, $cell['count']);
        $this->assertSame('submitted', $cell['state']);
        $this->assertNotNull($cell['files'][0]['note'], 'Dean can leave a note from the panel.');
        $this->assertNull($cell['files'][0]['revise']);

        $this->actingAs($dean)->post(route('submission-reviews.comments.store', ['teaching-guide', $guide->id]), ['body' => 'Fix the rubric.'])->assertRedirect();
        $board = app(SubmissionBoardService::class)->build($faculty, 'teaching-guides', $this->category('tg-category', $faculty), $tg->folder_id, 'faculty');
        $cell = collect($board['rows'])->flatMap(fn ($row) => $row['cells'])->firstWhere('folderId', $leaf->folder_id);
        $this->assertSame('needs_revision', $cell['state']);
        $this->assertSame(1, $cell['open']);
        $this->assertNotNull($cell['files'][0]['revise'], 'Owner can upload a revised version from the panel.');
        $this->assertNotNull($cell['files'][0]['comments'][0]['addressUrl']);
        $this->assertCount(1, $board['banner']);
        $this->assertSame($cell['id'], $board['banner'][0]['cell']);
        $this->assertStringContainsString('TG', $board['banner'][0]['where']);

        $this->actingAs($faculty)->get(route('faculty.documents', ['tab' => 'teaching-guides', 'sem' => $tg->folder_id]))
            ->assertOk()->assertSee('sboard-pill--needs_revision', false)
            ->assertSee('Revision requested')->assertSee('Fix the rubric.')->assertSee('Upload revised version');

        // Reviewers get no banner (the sidebar badge already shows new items).
        $this->actingAs($dean)->get(route('dean.documents', ['tab' => 'teaching-guides', 'sem' => $tg->folder_id]))
            ->assertOk()->assertSee('sboard-pill--needs_revision', false)->assertDontSee('Revision requested');
    }

    private function category(string $slug, User $viewer): Folder
    {
        return app(\App\Services\FolderService::class)->getSystemFolderTree($viewer)->firstWhere('slug', $slug);
    }
}

<?php

namespace Tests\Feature;

use App\Mail\SystemNotificationMail;
use App\Models\Course;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Folder;
use App\Models\Notification;
use App\Models\Role;
use App\Models\SchoolYear;
use App\Models\SubmissionDeadline;
use App\Models\TeacherLoad;
use App\Models\User;
use App\Services\ComplianceAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ComplianceAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::flush();
    }

    private function user(string $username): User
    {
        return User::where('username', $username)->with('employee', 'role')->firstOrFail();
    }

    /** Finalized 1st-sem load: one lecture course (no LB) for $faculty. */
    private function load(User $faculty, SchoolYear $year, ?Course $course = null): Course
    {
        $course ??= Course::active()->where('program', $faculty->employee->program)->orderBy('code')->firstOrFail();
        $load = TeacherLoad::create([
            'employee_id' => $faculty->employee->employee_id, 'school_year_id' => $year->id, 'semester' => '1st',
            'program' => $faculty->employee->program, 'faculty_name' => $faculty->employee->full_name, 'department' => 'SITE',
            'academic_year' => 'Current', 'employment_status' => 'Full-Time Faculty', 'status' => 'finalized', 'finalized_at' => now(),
        ]);
        $load->items()->create(['kind' => 'course', 'course_id' => $course->id, 'course_code' => $course->code, 'title' => $course->title, 'position' => 0, 'lecture_units' => 3, 'lab_units' => 0]);

        return $course;
    }

    private function upload(User $faculty, SchoolYear $year, Course $course, string $suffix, string $prefix = 'eq'): void
    {
        $slug = $prefix.'-1st-'.$year->start_year.'-'.$year->end_year.'-subject-'.strtolower($course->code).'-'.$suffix;
        $folder = Folder::firstOrCreate(['slug' => $slug], ['folder_name' => strtoupper($suffix), 'is_system' => true, 'school_year_id' => $year->id]);
        Document::create(['uploaded_by' => $faculty->id, 'folder_id' => $folder->folder_id, 'document_title' => $suffix, 'file_path' => $suffix.'.pdf', 'document_type' => 'pdf', 'category' => 'Exam Questionnaires']);
    }

    private function otherProgramFaculty(string $program): User
    {
        $user = User::create(['role_id' => Role::idFor(Role::FACULTY), 'username' => 'faculty-'.strtolower($program), 'name' => 'Zed Other', 'password' => Hash::make('password123'), 'status' => 'Active', 'must_change_password' => false]);
        Employee::create(['user_id' => $user->id, 'employee_no' => 'CMP-'.$program, 'full_name' => 'Zed Other', 'program' => $program, 'position' => 'Faculty Employee']);

        return $user->fresh(['employee', 'role']);
    }

    /** Render only the compliance section (the full Analytics page uses MySQL-only DATE_FORMAT elsewhere). */
    private function section(User $viewer, string $route, array $query): string
    {
        $this->actingAs($viewer);
        $service = app(ComplianceAnalyticsService::class);

        return view('partials.compliance-analytics', [
            'compliance' => $service->report($viewer, $service->filters($viewer, $query)),
            'analyticsRoute' => $route,
            'schoolYearOptions' => SchoolYear::filterOptions(),
        ])->render();
    }

    public function test_names_panel_lists_who_submitted_per_term_for_both_semesters_with_no_load_fallback(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $course = $this->load($faculty, $year);
        $this->upload($faculty, $year, $course, 'prelims-tos');
        $this->upload($faculty, $year, $course, 'prelims-toq');

        // Same program, active, no finalized load: checked by uploads only.
        $noLoad = $this->otherProgramFaculty($faculty->employee->program);
        $this->upload($noLoad, $year, $course, 'prelims-tos');

        $outside = $this->otherProgramFaculty(collect(\App\Models\Program::codes())->first(fn ($code) => $code !== $faculty->employee->program));
        $outside->employee->forceFill(['full_name' => 'Outside Person'])->save();

        $coordinator = $this->user('coordinator');
        $this->assertContains($faculty->employee->program, \App\Support\CoordinatorDepartment::programs($coordinator));
        $service = app(ComplianceAnalyticsService::class);
        $names = $service->report($coordinator, $service->filters($coordinator, ['semester' => '1st', 'school_year' => $year->start_year]))['names'];

        $prelims = $names['semesters']['1st']['prelims'];
        $submitted = collect($prelims['submitted'])->keyBy('user_id');
        $missing = collect($prelims['missing'])->keyBy('user_id');
        $this->assertSame(['TOS', 'TOQ'], $submitted[$faculty->id]['done']);
        $this->assertTrue($missing[$noLoad->id]['noLoad']);
        $this->assertSame(['TOS'], $missing[$noLoad->id]['done']);
        $this->assertSame(['TOQ'], $missing[$noLoad->id]['missing']);
        $this->assertFalse($submitted->has($outside->id) || $missing->has($outside->id), 'Coordinator sees only handled programs');

        $this->assertTrue(collect($names['semesters']['1st']['midterms']['missing'])->contains('user_id', $faculty->id));
        $this->assertTrue(collect($names['semesters']['2nd']['finals']['missing'])->contains('user_id', $noLoad->id), '2nd sem: no uploads yet');

        Cache::flush();
        $html = $this->section($coordinator, 'coordinator.analytics', ['semester' => '1st']);
        $this->assertStringContainsString('Who submitted · S.Y.', $html);
        $this->assertStringContainsString('data-names-pane="2nd|finals"', $html);
        $this->assertStringContainsString('no load on file', $html);
        $this->assertStringNotContainsString('Outside Person', $html);
    }

    public function test_names_panel_has_per_subject_detail_course_tags_and_due_labels(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $course = $this->load($faculty, $year);
        $this->upload($faculty, $year, $course, 'prelims-tos');
        SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'prelims', 'due_at' => now()->subDays(2)]);
        SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'midterms', 'due_at' => now()->addDays(2)]);

        $noLoad = $this->otherProgramFaculty($faculty->employee->program);
        $this->upload($noLoad, $year, $course, 'prelims-tos');

        $dean = $this->user('dean');
        $service = app(ComplianceAnalyticsService::class);
        $names = $service->report($dean, $service->filters($dean, ['semester' => '1st', 'school_year' => $year->start_year]))['names'];

        $prelims = collect($names['semesters']['1st']['prelims']['missing'])->keyBy('user_id');
        $person = $prelims[$faculty->id];
        $this->assertSame('past', $person['dueState']);
        $this->assertSame([['course' => strtoupper($course->code), 'item' => 'TOQ', 'notYetDue' => false]], $person['missingTags']);
        $this->assertCount(1, $person['subjects']);
        $this->assertSame(strtoupper($course->code), $person['subjects'][0]['course']);
        $files = collect($person['subjects'][0]['files'])->keyBy('item');
        $this->assertSame('Submitted late', $files['TOS']['label'], 'uploaded after the passed deadline');
        $this->assertSame('Missing', $files['TOQ']['label']);
        $this->assertSame('2 days overdue', $files['TOQ']['note']);
        $this->assertSame('past', $names['semesters']['1st']['prelims']['due']['state']);

        $midterms = collect($names['semesters']['1st']['midterms']['missing'])->keyBy('user_id');
        $this->assertSame('near', $midterms[$faculty->id]['dueState']);
        $this->assertTrue($midterms[$faculty->id]['missingTags'][0]['notYetDue']);

        $noLoadPerson = $prelims[$noLoad->id];
        $this->assertNull($noLoadPerson['missingTags'][0]['course']);
        $this->assertSame('Uploaded for: '.strtoupper($course->code), $noLoadPerson['subjects'][0]['title']);

        Cache::flush();
        $html = $this->section($dean, 'dean.analytics', ['semester' => '1st']);
        $this->assertStringContainsString('data-names-person="1st|prelims|'.$faculty->id.'"', $html);
        $this->assertStringContainsString(strtoupper($course->code).' · missing TOQ', $html);
        $this->assertStringContainsString('Past due date', $html);
        $this->assertStringContainsString('Near due date', $html);
        $this->assertStringContainsString('data-names-full-dialog', $html);
        $this->assertStringContainsString('data-names-data', $html);
    }

    public function test_no_load_person_is_checked_per_assigned_course_with_folder_links(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        [$first, $second, $other] = Course::active()->where('program', $faculty->employee->program)->orderBy('code')->take(3)->get()->all();
        $first->forceFill(['semester' => '1st', 'lab_units' => 1])->save();
        $second->forceFill(['semester' => null, 'lab_units' => 0])->save();
        $other->forceFill(['semester' => '2nd'])->save();
        $faculty->assignedCourses()->sync([$first->id, $second->id, $other->id]);
        $this->upload($faculty, $year, $first, 'prelims-tos');

        $dean = $this->user('dean');
        $service = app(ComplianceAnalyticsService::class);
        $names = $service->report($dean, $service->filters($dean, ['semester' => '1st', 'school_year' => $year->start_year]))['names'];

        $person = collect($names['semesters']['1st']['prelims']['missing'])->firstWhere('user_id', $faculty->id);
        $this->assertTrue($person['noLoad']);
        $this->assertTrue($person['assigned']);
        $subjects = collect($person['subjects'])->keyBy('course');
        $this->assertSame([strtoupper($first->code), strtoupper($second->code)], $subjects->keys()->all(), '2nd-sem course left out');
        $this->assertFalse($subjects[strtoupper($first->code)]['semesterUnset']);
        $this->assertTrue($subjects[strtoupper($second->code)]['semesterUnset']);

        $files = collect($subjects[strtoupper($first->code)]['files'])->keyBy('item');
        $this->assertSame('Submitted', $files['TOS']['label']);
        $this->assertStringContainsString('folder=', (string) $files['TOS']['url']);
        $this->assertNull($files['TOQ']['url'], 'no folder exists yet');
        $this->assertContains(['course' => strtoupper($second->code), 'item' => 'TOS', 'notYetDue' => false], $person['missingTags']);

        $guides = collect($names['semesters']['1st']['guides']['missing'])->firstWhere('user_id', $faculty->id);
        $this->assertSame(['TG', 'LB'], array_column(collect($guides['subjects'])->firstWhere('course', strtoupper($first->code))['files'], 'item'));

        Cache::flush();
        $html = $this->section($dean, 'dean.analytics', ['semester' => '1st']);
        $this->assertStringContainsString('using assigned courses', $html);
    }

    public function test_rates_program_comparison_heatmap_timing_aging_and_snapshots(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $course = $this->load($faculty, $year);
        SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'prelims', 'due_at' => now()->subDays(5)]);
        $this->upload($faculty, $year, $course, 'prelims-tos');

        $dean = $this->user('dean');
        $service = app(ComplianceAnalyticsService::class);
        $report = $service->report($dean, $service->filters($dean, ['semester' => '1st', 'school_year' => $year->start_year]));

        // 7 required (TG + TOS/TOQ x 3 terms, no lab units); 1 in, late.
        $t = $report['totals'];
        $this->assertSame(7, $t['required']);
        $this->assertSame(14.3, $t['rate']);
        $this->assertSame(0.0, $t['onTimeRate']);
        $this->assertSame(100.0, $t['lateRate']);
        $this->assertSame(85.7, $t['missingRate']);
        $this->assertArrayHasKey('missingRate', $report['headline']['changes']);

        $program = $report['byProgram'][0];
        $this->assertSame($faculty->employee->program, $program['program']);
        $this->assertSame(round(14.3 - ComplianceAnalyticsService::TARGET_RATE, 1), $program['gap']);
        $this->assertSame(14.3, $program['shares']['late']);
        $this->assertSame(85.7, $program['shares']['not_submitted']);

        $row = $report['heatmap']['rows'][0];
        $this->assertSame(strtoupper($course->code), $row['course']);
        $this->assertSame(100, $row['cells']['tos|prelims']['rate']);
        $this->assertSame(0, $row['cells']['toq|prelims']['rate']);
        $this->assertNull($row['cells']['lb|'], 'no lab units, no LB');

        $timing = array_combine($report['timing']['labels'], $report['timing']['shares']);
        $this->assertSame(100.0, $timing['4+ days late']);
        $aging = array_combine($report['aging']['labels'], $report['aging']['values']);
        $this->assertSame(1, $aging['4–7 days'], 'Prelims TOQ, 5 days overdue');
        $this->assertSame(5, $report['aging']['noDeadline'], 'TG, Midterms and Finals have no deadline');
        $this->assertSame(50.0, $report['yearTrend']['current'][0], 'Prelims: 1 of 2');
        $this->assertSame([], $report['progress']['values']);

        $this->assertGreaterThan(0, $service->takeSnapshot());
        \App\Models\ComplianceSnapshot::query()->update(['snapshot_date' => now()->subDay()->toDateString()]);
        $service->takeSnapshot();
        $this->assertDatabaseHas('compliance_snapshots', ['program' => $faculty->employee->program, 'semester' => '1st', 'section' => 'all', 'required' => 7, 'late' => 1]);
        $this->artisan('compliance:snapshot')->assertSuccessful();

        Cache::flush();
        $report = $service->report($dean, $service->filters($dean, ['semester' => '1st', 'school_year' => $year->start_year]));
        $this->assertSame([14.3, 14.3], $report['progress']['values']);

        $html = $this->section($dean, 'dean.analytics', ['semester' => '1st']);
        foreach (['Program comparison', 'This year vs last year', 'Progress this semester', 'When files arrive', 'How long overdue', 'Completion by subject', 'data-compliance-chart="program"'] as $text) {
            $this->assertStringContainsString($text, $html);
        }

        // Faculty: own heatmap and trend, but no program comparison or snapshot progress.
        Cache::flush();
        $mine = $this->section($faculty, 'faculty.analytics', ['semester' => '1st']);
        $this->assertStringContainsString('Completion by subject', $mine);
        $this->assertStringNotContainsString('Program comparison', $mine);
        $this->assertStringNotContainsString('Progress this semester', $mine);
    }

    public function test_section_renders_a_report_cached_before_the_names_panel_existed(): void
    {
        $dean = $this->user('dean');
        $this->actingAs($dean);
        $service = app(ComplianceAnalyticsService::class);
        $report = $service->report($dean, $service->filters($dean, ['semester' => '1st']));
        unset($report['names']);

        $html = view('partials.compliance-analytics', ['compliance' => $report, 'analyticsRoute' => 'dean.analytics', 'schoolYearOptions' => SchoolYear::filterOptions()])->render();
        $this->assertStringContainsString('Submission compliance', $html);
        $this->assertStringNotContainsString('data-compliance-names', $html);
    }

    public function test_dean_sees_term_status_counts_and_status_filtered_people_list(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $course = $this->load($faculty, $year);
        SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'prelims', 'due_at' => now()->subDay()]);
        $this->upload($faculty, $year, $course, 'prelims-tos');

        $dean = $this->user('dean');
        $service = app(ComplianceAnalyticsService::class);
        $report = $service->report($dean, $service->filters($dean, ['semester' => '1st', 'school_year' => $year->start_year]));

        // 1 course → TG + 3 terms × (TOS, TOQ) = 7 required files; 1 submitted (late, after the deadline? no: uploaded now > due yesterday).
        $this->assertSame(7, $report['totals']['required']);
        $this->assertSame(1, $report['totals']['late']);
        $prelimsToq = collect($report['byTerm'])->firstWhere('label', 'Prelims TOQ');
        $this->assertSame(1, $prelimsToq['not_submitted']);
        $prelimsTos = collect($report['byTerm'])->firstWhere('label', 'Prelims TOS');
        $this->assertSame(1, $prelimsTos['late']);

        $html = $this->section($dean, 'dean.analytics', ['semester' => '1st', 'status' => 'not_submitted']);
        foreach (['Submission compliance', 'TOS &amp; TOQ by term', e($faculty->employee->full_name), 'not a ranking', 'Remind', 'data-compliance-chart="status"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        Cache::flush();
        $this->assertStringContainsString('No faculty match these filters.', $this->section($dean, 'dean.analytics', ['semester' => '1st', 'status' => 'submitted']));
    }

    public function test_coordinator_sees_only_handled_programs_and_cannot_remind_outside_them(): void
    {
        $year = SchoolYear::active();
        $coordinator = $this->user('coordinator');
        $otherProgram = collect(\App\Models\Program::codes())->first(fn ($code) => $code !== $coordinator->employee->program);
        $outsider = $this->otherProgramFaculty($otherProgram);
        $this->load($outsider, $year, Course::active()->where('program', $otherProgram)->orderBy('code')->first() ?? Course::create(['code' => 'ZZ101', 'title' => 'Other', 'program' => $otherProgram, 'is_active' => true]));

        $service = app(ComplianceAnalyticsService::class);
        $rows = $service->rows($coordinator, $year->id, '1st', null);
        $this->assertFalse($rows->contains('user_id', $outsider->id));

        $this->actingAs($coordinator)->post(route('analytics.compliance.remind'), ['user_id' => $outsider->id, 'semester' => '1st'])->assertNotFound();
        $this->actingAs($this->user('faculty'))->post(route('analytics.compliance.remind'), ['user_id' => $outsider->id])->assertForbidden();
    }

    public function test_faculty_sees_only_their_own_checklist(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $course = $this->load($faculty, $year);
        $peer = $this->otherProgramFaculty(collect(\App\Models\Program::codes())->first(fn ($code) => $code !== $faculty->employee->program));
        $this->load($peer, $year, Course::active()->where('program', $peer->employee->program)->orderBy('code')->first() ?? Course::create(['code' => 'ZZ102', 'title' => 'Other', 'program' => $peer->employee->program, 'is_active' => true]));

        $html = $this->section($faculty, 'faculty.analytics', ['semester' => '1st']);
        $this->assertStringContainsString('My submissions', $html);
        $this->assertStringContainsString('Your checklist', $html);
        $this->assertStringContainsString('Missing: '.strtoupper($course->code), $html);
        $this->assertStringNotContainsString('Zed Other', $html);
        $this->assertStringNotContainsString('Who submitted', $html);
    }

    public function test_dean_reminds_once_a_day_and_exports_csv(): void
    {
        Mail::fake();
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $faculty->forceFill(['email' => 'cmp@example.com'])->save();
        $faculty->forceFill(['email_verified_at' => now()])->save();
        $course = $this->load($faculty, $year);
        $dean = $this->user('dean');

        $this->actingAs($dean)->post(route('analytics.compliance.remind'), ['user_id' => $faculty->id, 'semester' => '1st', 'term' => 'prelims'])->assertSessionHas('success');
        $this->assertTrue(Notification::where('user_id', $faculty->id)->where('message', 'like', '%reminded you to submit%'.strtoupper($course->code).' Prelims TOS%')->exists());
        Mail::assertQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('cmp@example.com'));
        $this->post(route('analytics.compliance.remind'), ['user_id' => $faculty->id, 'semester' => '1st', 'term' => 'prelims'])->assertSessionHas('error');

        $csv = $this->get(route('analytics.compliance.export', ['semester' => '1st', 'status' => 'not_submitted']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Faculty,Program,Course', $csv);
        $this->assertStringContainsString(strtoupper($course->code), $csv);
        $this->assertSame(8, substr_count(trim($csv), "\n") + 1, 'Header + 7 missing files');
    }
}

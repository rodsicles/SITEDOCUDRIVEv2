<?php

namespace Tests\Feature;

use App\Mail\SystemNotificationMail;
use App\Models\CalendarEvent;
use App\Models\Course;
use App\Models\Document;
use App\Models\EventAttendee;
use App\Models\Folder;
use App\Models\Notification;
use App\Models\SchoolYear;
use App\Models\SubmissionDeadline;
use App\Models\TeacherLoad;
use App\Models\User;
use App\Services\DueReminderService;
use App\Services\SubmissionDeadlineService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SubmissionDeadlinesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $username): User
    {
        return User::where('username', $username)->with('employee', 'role')->firstOrFail();
    }

    private function linked(User $user, string $email): User
    {
        $user->forceFill(['email' => $email])->save();
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->fresh(['employee', 'role']);
    }

    /** Finalized 1st-sem load for the faculty fixture with one lecture course and one lab course. */
    private function load(User $faculty, SchoolYear $year): array
    {
        $courses = Course::active()->where('program', $faculty->employee->program)->orderBy('code')->take(2)->get();
        $this->assertCount(2, $courses, 'Fixture needs two active courses in the faculty program.');
        $load = TeacherLoad::create([
            'employee_id' => $faculty->employee->employee_id, 'school_year_id' => $year->id, 'semester' => '1st',
            'program' => $faculty->employee->program, 'faculty_name' => $faculty->employee->full_name, 'department' => 'SITE',
            'academic_year' => 'Current', 'employment_status' => 'Full-Time Faculty', 'status' => 'finalized', 'finalized_at' => now(),
        ]);
        foreach ($courses as $i => $course) {
            $load->items()->create([
                'kind' => 'course', 'course_id' => $course->id, 'course_code' => $course->code, 'title' => $course->title,
                'position' => $i, 'lecture_units' => 3, 'lab_units' => $i === 1 ? 1 : 0,
            ]);
        }

        return $courses->all();
    }

    private function tgLeaf(SchoolYear $year, string $code, string $kind = 'tg'): Folder
    {
        $slug = 'tg-1st-'.$year->start_year.'-'.$year->end_year.'-subject-'.strtolower($code).'-'.$kind;

        return Folder::create(['folder_name' => strtoupper($kind), 'slug' => $slug, 'is_system' => true, 'school_year_id' => $year->id]);
    }

    public function test_faculty_missing_tg_files_are_reminded_once_and_submitters_are_not(): void
    {
        Mail::fake();
        $year = SchoolYear::active();
        $faculty = $this->linked($this->user('faculty'), 'fac@example.com');
        [$first, $second] = $this->load($faculty, $year);
        $deadline = SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'tg', 'due_at' => now()->addDays(3)->setTime(17, 0)]);

        $missing = app(SubmissionDeadlineService::class)->missingFor($deadline->fresh('schoolYear'));
        $this->assertSame([strtoupper($first->code), strtoupper($second->code)], $missing[$faculty->id]['missing']);

        // Uploading the first course's TG removes it from the list.
        $leaf = $this->tgLeaf($year, $first->code);
        Document::create(['uploaded_by' => $faculty->id, 'folder_id' => $leaf->folder_id, 'document_title' => 'TG', 'file_path' => 'tg.pdf', 'document_type' => 'pdf', 'category' => 'Teaching Guides']);
        $missing = app(SubmissionDeadlineService::class)->missingFor($deadline->fresh('schoolYear'));
        $this->assertSame([strtoupper($second->code)], $missing[$faculty->id]['missing']);

        $service = app(DueReminderService::class);
        $this->assertSame(1, $service->sendDue()['deadlines']);
        $this->assertSame(0, $service->sendDue()['deadlines']);
        $this->assertTrue(Notification::where('user_id', $faculty->id)->where('message', 'like', '%Still missing: '.strtoupper($second->code).'%')->exists());
        Mail::assertQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('fac@example.com'));
    }

    public function test_files_owed_through_an_open_request_are_not_reminded_twice_and_show_request_status_on_the_board(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $dean = $this->user('dean');
        [$first, $second] = $this->load($faculty, $year);
        $deadline = SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'tg', 'due_at' => now()->addDays(3)]);
        $leaf = $this->tgLeaf($year, $first->code);
        $request = \App\Models\DocumentRequest::create([
            'requested_by' => $dean->id, 'title' => 'TG follow-up', 'document_type' => 'pdf', 'request_category' => 'teaching_guide',
            'course_id' => $first->id, 'destination_folder_id' => $leaf->folder_id, 'school_year_id' => $year->id, 'semester' => '1st',
        ]);
        $recipient = \App\Models\DocumentRequestRecipient::create(['document_request_id' => $request->id, 'user_id' => $faculty->id, 'status' => 'pending']);

        $service = app(SubmissionDeadlineService::class);
        // The general reminder skips the course the request already covers; the full list (Dean summary) keeps it.
        $this->assertSame([strtoupper($second->code)], $service->missingFor($deadline->fresh('schoolYear'), skipRequested: true)[$faculty->id]['missing']);
        $this->assertSame([strtoupper($first->code), strtoupper($second->code)], $service->missingFor($deadline->fresh('schoolYear'))[$faculty->id]['missing']);

        // A closed request no longer counts.
        $request->update(['status' => 'cancelled']);
        $this->assertCount(2, $service->missingFor($deadline->fresh('schoolYear'), skipRequested: true)[$faculty->id]['missing']);

        // The submitted file shows the request status on the board panel.
        $document = Document::create(['uploaded_by' => $faculty->id, 'folder_id' => $leaf->folder_id, 'document_title' => 'TG', 'file_path' => 'tg.pdf', 'document_type' => 'pdf', 'category' => 'Teaching Guides']);
        $request->update(['status' => 'open']);
        $recipient->update(['status' => 'approved', 'submitted_document_id' => $document->document_id]);
        $label = (new \ReflectionMethod(\App\Services\SubmissionBoardService::class, 'requestLabel'))
            ->invoke(app(\App\Services\SubmissionBoardService::class), $document->fresh('requestSubmissions.request.requester.employee'));
        $this->assertSame('Requested by '.$dean->employee->full_name.' · Approved', $label);
    }

    public function test_lab_manual_is_required_only_for_courses_with_lab_units(): void
    {
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        [, $lab] = $this->load($faculty, $year);
        $deadline = SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'lb', 'due_at' => now()->addDays(3)]);

        $missing = app(SubmissionDeadlineService::class)->missingFor($deadline->fresh('schoolYear'));
        $this->assertSame([strtoupper($lab->code)], $missing[$faculty->id]['missing']);
    }

    public function test_after_the_deadline_faculty_and_dean_get_one_overdue_notice(): void
    {
        Mail::fake();
        $year = SchoolYear::active();
        $faculty = $this->user('faculty');
        $this->load($faculty, $year);
        $dean = $this->linked($this->user('dean'), 'dean@example.com');
        SubmissionDeadline::create(['school_year_id' => $year->id, 'semester' => '1st', 'item' => 'prelims', 'due_at' => now()->subDay()]);

        $service = app(DueReminderService::class);
        $this->assertGreaterThanOrEqual(2, $service->sendDue()['overdue']);
        $this->assertSame(0, $service->sendDue()['overdue']);
        $this->assertTrue(Notification::where('user_id', $faculty->id)->where('message', 'like', 'Overdue: Prelims TOS/TOQ%')->exists());
        $summary = Notification::where('user_id', $dean->id)->where('message', 'like', '%deadline passed%')->firstOrFail();
        $this->assertStringContainsString('TOS', $summary->message);
        Mail::assertQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('dean@example.com'));
    }

    public function test_only_the_dean_office_can_set_deadlines_and_moving_one_resets_reminders(): void
    {
        $year = SchoolYear::active();
        $payload = ['school_year_id' => $year->id, 'semester' => '1st', 'tab' => 'teaching-guides', 'due' => ['tg' => now()->addWeek()->format('Y-m-d\TH:i'), 'lb' => '']];

        $this->actingAs($this->user('faculty'))->post(route('submission-deadlines.update'), $payload)->assertForbidden();
        $this->actingAs($this->user('dean'))->post(route('submission-deadlines.update'), $payload)->assertSessionHas('success');
        $deadline = SubmissionDeadline::where('item', 'tg')->firstOrFail();
        $this->assertFalse(SubmissionDeadline::where('item', 'lb')->exists());

        \DB::table('due_reminders')->insert(['remindable_type' => SubmissionDeadlineService::REMINDER_TYPE, 'remindable_id' => $deadline->id, 'user_id' => $this->user('faculty')->id, 'days_before' => 3, 'sent_at' => now()]);
        $payload['due']['tg'] = now()->addWeeks(2)->format('Y-m-d\TH:i');
        $this->post(route('submission-deadlines.update'), $payload)->assertSessionHas('success');
        $this->assertSame(0, \DB::table('due_reminders')->where('remindable_id', $deadline->id)->count());
    }

    public function test_calendar_deadline_events_remind_attendees(): void
    {
        Mail::fake();
        $faculty = $this->linked($this->user('faculty'), 'cal@example.com');
        $dean = $this->user('dean');
        $event = CalendarEvent::create([
            'created_by' => $dean->id, 'title' => 'Grades due', 'event_type' => 'Deadline', 'visibility' => 'Public',
            'start_datetime' => now()->addDay()->setTime(17, 0), 'end_datetime' => now()->addDay()->setTime(18, 0), 'all_day' => false, 'send_reminder' => true,
        ]);
        EventAttendee::create(['event_id' => $event->event_id, 'user_id' => $faculty->id, 'response_status' => 'Pending']);

        $this->assertSame(2, app(DueReminderService::class)->sendDue()['events']);
        $this->assertTrue(Notification::where('user_id', $faculty->id)->where('message', 'like', '%deadline "Grades due" is tomorrow%')->exists());
        Mail::assertQueued(SystemNotificationMail::class, fn ($mail) => $mail->hasTo('cal@example.com'));
    }
}

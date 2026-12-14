<?php

namespace Tests\Feature;

use App\Models\DashboardLog;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\EngagementAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EngagementAnalyticsTest extends TestCase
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

    private function log(User $user, string $type, $at): void
    {
        DashboardLog::create(['user_id' => $user->id, 'activity' => ucfirst($type), 'activity_type' => $type, 'visibility' => 'own', 'log_date' => $at]);
    }

    private function outsider(string $program, string $name): User
    {
        $user = User::create(['role_id' => Role::idFor(Role::FACULTY), 'username' => 'eng-'.strtolower($program), 'name' => 'Outsider', 'password' => Hash::make('password123'), 'status' => 'Active', 'must_change_password' => false]);
        Employee::create(['user_id' => $user->id, 'employee_no' => 'ENG-'.$program, 'full_name' => $name, 'program' => $program, 'position' => 'Faculty Employee']);

        return $user->fresh(['employee', 'role']);
    }

    public function test_overview_kpis_people_status_and_scope(): void
    {
        $faculty = $this->user('faculty');
        $this->log($faculty, 'login', now()->subHour());
        $this->log($faculty, 'document_viewed', now()->subHours(2));
        $this->log($faculty, 'login', now()->subDays(10));
        Document::create(['uploaded_by' => $faculty->id, 'document_title' => 'TG', 'file_path' => 'tg.pdf', 'document_type' => 'pdf', 'category' => 'Teaching Guides']);

        $coordinator = $this->user('coordinator');
        $otherProgram = collect(\App\Models\Program::codes())->first(fn ($code) => $code !== $coordinator->employee->program);
        $outsider = $this->outsider($otherProgram, '=HYPERLINK("x")');
        $this->log($outsider, 'login', now()->subDays(20));

        $service = app(EngagementAnalyticsService::class);
        $dean = $this->user('dean');
        $overview = $service->overview($dean, $service->filters($dean, []));
        $people = collect($overview['people'])->keyBy('id');

        $me = $people[$faculty->id];
        $this->assertSame('active', $me['status']);
        $this->assertSame(3, $me['actions']);
        $this->assertSame(2, $me['logins']);
        $this->assertSame(1, $me['uploads']);
        $this->assertFalse($me['neverUploaded']);
        $this->assertSame('Faculty', $me['role']);
        $this->assertSame(3, array_sum($me['weekly']), 'all three logs fall inside the last 12 weeks');
        $this->assertCount(3, $overview['recent'][$faculty->id]);

        $this->assertSame('quiet', $people[$outsider->id]['status']);
        $this->assertTrue($people[$outsider->id]['neverUploaded']);
        $this->assertSame('Coordinator', $people[$coordinator->id]['role']);
        $this->assertSame('inactive', $people[$coordinator->id]['status'], 'never logged in');

        $k = $overview['kpis'];
        $this->assertSame(count($overview['people']), $k['total']);
        $this->assertSame(1, $k['active']['count']);
        $this->assertSame(round(100 / $k['total'], 1), $k['active']['rate']);
        $this->assertSame(1, $k['uploaded']['count']);
        $this->assertSame($k['total'] - 1, $k['neverUploaded']['count']);
        $this->assertSame(2, $k['actions']['last7']);

        // Uploaded tile per semester: the upload (today) counts only in the semester window that contains today.
        $startYear = (int) $service->filters($dean, [])['school_year'];
        foreach (['1st', '2nd'] as $term) {
            [$from, $to] = \App\Support\SchoolTerm::window($startYear, $term);
            $this->assertSame(now()->between($from, $to) ? 1 : 0, $k['uploadedBy'][$term]['count'], $term.' Sem uploads');
            $this->assertSame(now()->gte($from), $k['uploadedBy'][$term]['started']);
        }
        $this->assertSame($k['uploaded'], $k['uploadedBy']['sy']);

        // Coordinator: handled programs only.
        $mine = collect($service->overview($coordinator, $service->filters($coordinator, []))['people'])->pluck('id');
        $this->assertTrue($mine->contains($faculty->id));
        $this->assertFalse($mine->contains($outsider->id));
    }

    public function test_csv_export_is_scoped_filtered_by_role_and_formula_safe(): void
    {
        $coordinator = $this->user('coordinator');
        $otherProgram = collect(\App\Models\Program::codes())->first(fn ($code) => $code !== $coordinator->employee->program);
        $this->outsider($otherProgram, '=HYPERLINK("x")');

        $csv = $this->actingAs($this->user('dean'))->get(route('analytics.engagement.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString('Name,Role,Program,Status', $csv);

        $faculty = $this->actingAs($this->user('dean'))->get(route('analytics.engagement.export', ['role' => 'Coordinator']))->streamedContent();
        $this->assertStringNotContainsString('HYPERLINK', $faculty);

        $scoped = $this->actingAs($coordinator)->get(route('analytics.engagement.export'))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('HYPERLINK', $scoped);

        $this->actingAs($this->user('faculty'))->get(route('analytics.engagement.export'))->assertForbidden();
    }

    public function test_section_renders_kpis_charts_people_table_and_faculty_view(): void
    {
        $dean = $this->user('dean');
        $faculty = $this->user('faculty');
        $this->log($faculty, 'login', now()->subHour());
        $service = app(EngagementAnalyticsService::class);
        $filters = $service->filters($dean, []);
        $types = collect(['Login', 'Logout', 'Document viewed', 'Document upload', 'Password changed', 'Submission revised', 'Task updated'])
            ->map(fn ($t, $i) => ['type' => $t, 'count' => 10 - $i]);

        $this->actingAs($dean);
        $html = view('partials.engagement-analytics', [
            'engagementFilters' => $filters,
            'engagementOverview' => $service->overview($dean, $filters),
            'weeklyTrend' => collect([['week' => 'Dec 01', 'actions' => 5, 'active_users' => 2], ['week' => 'Dec 08', 'actions' => 0, 'active_users' => 0], ['week' => 'Dec 15', 'actions' => 9, 'active_users' => 3]]),
            'activityBreakdown' => $types,
            'engagementScopeLabel' => 'S.Y.',
        ])->render();
        foreach (['data-chart-help', 'About this chart: Weekly activity', 'About this chart: Activity breakdown', 'Active users', 'Never uploaded', 'data-engage-pick="1st"', 'data-engage-pick="2nd"', 'data-engage-pick="sy"', 'data-engage-chart="weekly"', 'data-engage-chart="donut"', '>Other<', 'View all 7 types', 'data-engage-people', 'data-engage-person="'.$faculty->id.'"', 'Export CSV', 'data-engage-dialog'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Faculty activity', $html);

        $this->actingAs($faculty);
        $mine = view('partials.engagement-analytics', [
            'engagementFilters' => $filters,
            'myEngagementStats' => ['total_actions' => 4, 'logins' => 2, 'uploads' => 1, 'document_views' => 1, 'read_rate' => 50],
            'departmentAvgStats' => ['total_actions' => 3, 'logins' => 1, 'uploads' => 0, 'document_views' => 2, 'read_rate' => 40],
            'weeklyTrend' => collect([['week' => 'Dec 01', 'actions' => 4, 'active_users' => 1]]),
            'activityBreakdown' => collect(),
            'engagementScopeLabel' => 'Your activity',
        ])->render();
        $this->assertStringContainsString('Your weekly activity', $mine);
        $this->assertStringContainsString('Program avg', $mine);
        $this->assertStringNotContainsString('data-engage-people', $mine);
        $this->assertStringNotContainsString('Export CSV', $mine);
    }

    public function test_every_chart_help_entry_has_a_title_and_text(): void
    {
        foreach (\App\Support\ChartHelp::TEXTS as $key => [$title, $paragraphs]) {
            $this->assertNotSame('', $title, $key);
            $this->assertNotEmpty($paragraphs, $key);
        }
        $html = view('partials.ui.chart-help', ['key' => 'terms'])->render();
        $this->assertStringContainsString('data-chart-help', $html);
        $this->assertStringContainsString('TOS &amp; TOQ by term', $html);
    }

    public function test_semester_windows_follow_the_site_calendar(): void
    {
        [$from, $to] = \App\Support\SchoolTerm::window(2026, '1st');
        $this->assertSame(['2026-08-01 00:00:00', '2027-01-14 23:59:59'], [$from->toDateTimeString(), $to->toDateTimeString()]);
        [$from, $to] = \App\Support\SchoolTerm::window(2026, '2nd');
        $this->assertSame(['2027-01-15 00:00:00', '2027-05-31 23:59:59'], [$from->toDateTimeString(), $to->toDateTimeString()]);
    }

    public function test_weekly_gaps_are_filled_with_zero_weeks(): void
    {
        $service = app(EngagementAnalyticsService::class);
        $fill = (new \ReflectionClass($service))->getMethod('fillWeeks');
        $weeks = $fill->invoke($service, collect([
            ['start' => '2026-11-30', 'week' => 'Nov 30', 'actions' => 3, 'active_users' => 1],
            ['start' => '2026-12-14', 'week' => 'Dec 14', 'actions' => 5, 'active_users' => 2],
        ]));
        $this->assertSame(['Nov 30', 'Dec 07', 'Dec 14'], $weeks->pluck('week')->all());
        $this->assertSame([3, 0, 5], $weeks->pluck('actions')->all());
    }
}

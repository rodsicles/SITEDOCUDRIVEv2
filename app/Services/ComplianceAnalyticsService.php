<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentRequestRecipient;
use App\Models\ExamQuestionnaire;
use App\Models\Folder;
use App\Models\SchoolYear;
use App\Models\SubmissionComment;
use App\Models\SubmissionView;
use App\Models\TeacherLoad;
use App\Models\TeachingGuide;
use App\Models\User;
use App\Support\CourseCatalog;
use App\Support\SchoolTerm;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Submission compliance analytics (not a ranking): who owes which TG / LB / TOS / TOQ file.
 *
 * Expected files = each course item in a finalized teacher load for the term
 * (TG; LB only when lab units > 0; TOS + TOQ for Prelims, Midterms, Finals).
 * Submitted = that faculty member uploaded a file into the course's matching leaf folder
 * (same rule as SubmissionDeadlineService). Statuses: on_time, late, not_yet_due, not_submitted.
 * People are always listed alphabetically; programs in fixed catalog order.
 */
class ComplianceAnalyticsService
{
    /** Bump when the report shape changes so cached reports from an older deploy are not reused. */
    public const CACHE_VERSION = 4;

    /** Missing files due within this many days are flagged "Near due date". */
    public const NEAR_DUE_DAYS = 3;

    public const ITEMS = ['tos' => 'TOS', 'toq' => 'TOQ', 'tg' => 'TG', 'lb' => 'LB'];

    public const TERMS = AcademicHierarchyService::EQ_ASSESSMENT_FOLDERS;

    public const STATUSES = [
        'on_time' => 'Submitted on time',
        'late' => 'Submitted late',
        'not_yet_due' => 'Not yet due',
        'not_submitted' => 'Not submitted',
    ];

    public const LIST_FILTERS = ['all' => 'All', 'submitted' => 'Submitted', 'not_submitted' => 'Not submitted', 'late' => 'Late'];

    public function __construct(private readonly SubmissionDeadlineService $deadlines) {}

    /**
     * Normalize compliance filters. Program scope is enforced here (Coordinator: handled programs; Faculty: self).
     * @return array{school_year: int, school_year_id: ?int, semester: string, program: ?string, term: ?string, item: ?string, status: string, q: string}
     */
    public function filters(User $viewer, array $input): array
    {
        $base = app(SubmissionAnalyticsService::class)->normalizeFilters($viewer, $input);
        $semester = in_array($input['semester'] ?? null, ['1st', '2nd'], true) ? $input['semester'] : null;
        if (!$semester) {
            $current = SchoolTerm::current();
            $semester = in_array($current, ['1st', '2nd'], true) ? $current : SchoolTerm::SECOND;
        }

        return [
            'school_year' => (int) $base['school_year'],
            'school_year_id' => $base['school_year_id'],
            'semester' => $semester,
            'program' => $viewer->isFaculty() ? null : $base['program'],
            'term' => array_key_exists($input['term'] ?? '', self::TERMS) ? $input['term'] : null,
            'item' => array_key_exists($input['item'] ?? '', self::ITEMS) ? $input['item'] : null,
            'status' => array_key_exists($input['status'] ?? '', self::LIST_FILTERS) ? $input['status'] : 'all',
            'q' => mb_substr(trim((string) ($input['q'] ?? '')), 0, 80),
        ];
    }

    /** Everything the compliance section needs (cached 10 minutes per viewer + filters). */
    public function report(User $viewer, array $filters): array
    {
        $key = 'compliance_analytics_v'.self::CACHE_VERSION.'_'.md5(json_encode([$viewer->id, $viewer->role?->role_name, \App\Support\CoordinatorDepartment::programs($viewer), $filters]));

        return Cache::remember($key, now()->addMinutes(10), function () use ($viewer, $filters) {
            $rows = $this->rows($viewer, $filters['school_year_id'], $filters['semester'], $filters['program']);
            $previous = $this->previousTerm($filters['school_year'], $filters['semester']);
            $previousRows = $previous ? $this->rows($viewer, $previous['school_year_id'], $previous['semester'], $filters['program']) : collect();
            $requests = $this->requests($viewer, $filters);

            return [
                'filters' => $filters,
                'termLabel' => $filters['semester'].' Semester · S.Y. '.$filters['school_year'].'–'.($filters['school_year'] + 1),
                'generatedAt' => now(),
                'totals' => $this->totals($rows),
                'headline' => $this->headline($rows, $previousRows, $previous, $requests),
                'byTerm' => $this->byItem($rows, true),
                'byGuide' => $this->byItem($rows, false),
                'byProgram' => $viewer->isFaculty() ? [] : $this->byProgram($rows),
                'timing' => $this->timing($rows),
                'people' => $viewer->isFaculty() ? [] : $this->people($rows, $filters),
                'checklist' => $viewer->isFaculty() ? $this->checklist($rows) : [],
                'requests' => $requests,
                'review' => $viewer->isFaculty() ? null : $this->reviewSpeed($viewer, $filters),
                'names' => $viewer->isFaculty() ? null : $this->names($viewer, $filters, $rows),
                'rows' => $rows->values()->all(),
            ];
        });
    }

    /** Sections of the "Who submitted" names panel. */
    public const NAME_SECTIONS = ['prelims' => 'Prelims', 'midterms' => 'Midterms', 'finals' => 'Finals', 'guides' => 'TG & LB'];

    /**
     * "Who submitted" names panel for both semesters of the selected school year (not a ranking: A–Z).
     * Faculty with a finalized load are checked per course; active Faculty/Coordinators in scope
     * without one are checked per person (any upload for that item/term) and flagged noLoad.
     *
     * @return array{semesters: array<string, array<string, array{submitted: list<array>, missing: list<array>}>>, defaultSemester: string, defaultSection: string}
     */
    public function names(User $viewer, array $filters, ?Collection $currentRows = null): array
    {
        $semesters = [];
        foreach (['1st', '2nd'] as $semester) {
            $rows = $semester === $filters['semester'] && $currentRows !== null
                ? $currentRows
                : $this->rows($viewer, $filters['school_year_id'], $semester, $filters['program']);
            $rows = $rows->concat($this->assignedRows($viewer, $filters['school_year_id'], $semester, $filters['program'], $rows->pluck('user_id')->unique()->all()));
            $rows = $rows->concat($this->fallbackRows($viewer, $filters['school_year_id'], $semester, $filters['program'], $rows->pluck('user_id')->unique()->all()));

            foreach (array_keys(self::NAME_SECTIONS) as $section) {
                $set = $section === 'guides' ? $rows->whereNull('term') : $rows->where('term', $section);
                $people = $set->groupBy('user_id')->map(function (Collection $items) use ($viewer) {
                    $first = $items->first();
                    $done = [];
                    $missing = [];
                    $grouped = $items->groupBy('item');
                    foreach (array_keys(self::ITEMS) as $item) {
                        if (!$grouped->has($item)) {
                            continue;
                        }
                        $byItem = $grouped->get($item);
                        $open = $byItem->whereIn('status', ['not_submitted', 'not_yet_due']);
                        if ($open->isEmpty()) {
                            $done[] = self::ITEMS[$item];
                        } else {
                            $courses = $open->pluck('course')->filter()->unique()->values();
                            $missing[] = self::ITEMS[$item].($courses->isNotEmpty() && $byItem->count() > 1 ? ' ('.$courses->implode(', ').')' : '')
                                .($open->every(fn ($r) => $r['status'] === 'not_yet_due') ? ' · not yet due' : '');
                        }
                    }

                    $noLoad = (bool) ($first['no_load'] ?? false);
                    $assigned = (bool) ($first['assigned'] ?? false);
                    $perCourse = !$noLoad || $assigned;

                    return [
                        'user_id' => $first['user_id'], 'name' => $first['name'], 'program' => $first['program'],
                        'noLoad' => $noLoad,
                        'assigned' => $assigned,
                        'done' => $done, 'missing' => $missing,
                        'missingTags' => $this->missingTags($items, !$perCourse),
                        'late' => $items->contains('status', 'late'),
                        'dueState' => $this->dueState($items),
                        'subjects' => $this->subjectDetails($items, !$perCourse, $viewer),
                    ];
                })->sortBy(fn ($p) => mb_strtolower($p['name']), SORT_NATURAL)->values();

                $semesters[$semester][$section] = [
                    'submitted' => $people->filter(fn ($p) => $p['missing'] === [])->values()->all(),
                    'missing' => $people->filter(fn ($p) => $p['missing'] !== [])->values()->all(),
                    'due' => $this->sectionDue($set),
                ];
            }
        }

        return ['semesters' => $semesters, 'defaultSemester' => $filters['semester'], 'defaultSection' => $this->defaultSection($filters)];
    }

    /** One tag per missing file: "IT301 · TOQ" for a course on the load, "TOQ" when there is no load. */
    private function missingTags(Collection $items, bool $noLoad): array
    {
        return $items->whereIn('status', ['not_submitted', 'not_yet_due'])
            ->map(fn ($r) => [
                'course' => $noLoad ? null : $r['course'],
                'item' => self::ITEMS[$r['item']],
                'notYetDue' => $r['status'] === 'not_yet_due',
            ])
            ->unique(fn ($t) => $t['course'].'|'.$t['item'])
            ->sortBy(fn ($t) => $t['course'].'|'.array_search($t['item'], array_values(self::ITEMS), true))
            ->values()->all();
    }

    /** "past" when a missing file's deadline has passed, "near" when one is due within NEAR_DUE_DAYS, else null. */
    private function dueState(Collection $items): ?string
    {
        $open = $items->whereIn('status', ['not_submitted', 'not_yet_due'])->filter(fn ($r) => $r['due_at']);
        if ($open->contains(fn ($r) => $r['due_at']->isPast())) {
            return 'past';
        }

        return $open->contains(fn ($r) => $r['due_at']->lte(now()->addDays(self::NEAR_DUE_DAYS))) ? 'near' : null;
    }

    /** Deadline shown above a names pane: the latest due date in the section and its state. */
    private function sectionDue(Collection $set): ?array
    {
        $due = $set->pluck('due_at')->filter()->sort()->last();
        if (!$due) {
            return null;
        }
        $open = $set->whereIn('status', ['not_submitted', 'not_yet_due'])->isNotEmpty();

        return [
            'label' => $due->format('M j, Y g:i A'),
            'state' => !$open ? null : ($due->isPast() ? 'past' : ($due->lte(now()->addDays(self::NEAR_DUE_DAYS)) ? 'near' : null)),
        ];
    }

    /**
     * Per-subject detail for the person modal. With a load: every assigned course and its required files.
     * Without one: each required file, plus the subject folders the person uploaded into.
     *
     * @return list<array{course: ?string, title: ?string, files: list<array{item: string, status: string, label: string, note: ?string, url: ?string}>}>
     */
    private function subjectDetails(Collection $items, bool $noLoad, User $viewer): array
    {
        $prefix = match (true) {
            $viewer->isProgramCoordinator() => 'coordinator',
            $viewer->isFaculty() => 'faculty',
            default => 'dean',
        };
        // Opens the course's leaf folder on the Submission Board (focusFor opens its panel). Only for existing folders.
        $folderUrl = fn (array $r) => !empty($r['folder_id']) && \Illuminate\Support\Facades\Route::has($prefix.'.documents')
            ? route($prefix.'.documents', ['tab' => $r['term'] ? 'exam-questionnaires' : 'teaching-guides', 'folder' => $r['folder_id']])
            : null;
        $file = fn (array $r) => [
            'item' => self::ITEMS[$r['item']],
            'status' => $r['status'],
            'label' => match ($r['status']) {
                'on_time' => 'Submitted',
                'late' => 'Submitted late',
                'not_yet_due' => 'Not yet due',
                default => 'Missing',
            },
            'note' => $this->dueNote($r),
            'url' => $folderUrl($r),
        ];
        $order = fn (array $r) => array_search($r['item'], array_keys(self::ITEMS), true);

        if ($noLoad) {
            $uploaded = $items->pluck('uploaded_courses')->flatten()->filter()->unique()->sort()->values()->all();

            return [[
                'course' => null,
                'title' => $uploaded ? 'Uploaded for: '.implode(', ', $uploaded) : 'No uploads yet',
                'files' => $items->sortBy($order)->map($file)->values()->all(),
            ]];
        }

        return $items->groupBy('course')->sortKeys(SORT_NATURAL)->map(fn (Collection $rows, $course) => [
            'course' => (string) $course,
            'title' => (string) ($rows->first()['course_title'] ?? ''),
            'semesterUnset' => (bool) ($rows->first()['semester_unset'] ?? false),
            'files' => $rows->sortBy($order)->map($file)->values()->all(),
        ])->values()->all();
    }

    /** "Due in 2 days", "Due today", "3 days overdue", "Submitted Dec 4" — short note for one file. */
    private function dueNote(array $r): ?string
    {
        if ($r['submitted_at']) {
            return 'Submitted '.$r['submitted_at']->format('M j, Y');
        }
        $due = $r['due_at'];
        if (!$due) {
            return 'No deadline set';
        }
        if ($due->isPast()) {
            $days = (int) $due->copy()->startOfDay()->diffInDays(now()->startOfDay());

            return $days < 1 ? 'Overdue since '.$due->format('g:i A').' today' : $days.' day'.($days === 1 ? '' : 's').' overdue';
        }
        $days = (int) now()->startOfDay()->diffInDays($due->copy()->startOfDay());

        return match (true) {
            $days === 0 => 'Due today, '.$due->format('g:i A'),
            $days === 1 => 'Due tomorrow, '.$due->format('g:i A'),
            default => 'Due in '.$days.' days ('.$due->format('M j').')',
        };
    }

    /** The term whose deadline is next (or most recent), else Prelims. */
    private function defaultSection(array $filters): string
    {
        if (!$filters['school_year_id']) {
            return 'prelims';
        }
        $due = $this->deadlines->forTerm($filters['school_year_id'], $filters['semester'])
            ->only(array_keys(self::TERMS))->filter(fn ($d) => $d?->due_at)->map(fn ($d) => $d->due_at);
        $next = $due->filter(fn ($at) => $at->isFuture())->sort()->keys()->first();

        return $next ?? $due->sort()->keys()->last() ?? 'prelims';
    }

    /**
     * Per-person rows for active Faculty/Coordinators in scope with no finalized load this semester.
     * TG and every term's TOS/TOQ are expected; LB is only shown when uploaded (lab units unknown).
     */
    private function fallbackRows(User $viewer, ?int $schoolYearId, string $semester, ?string $program, array $skipUserIds): Collection
    {
        $year = $schoolYearId ? SchoolYear::find($schoolYearId) : null;
        if (!$year) {
            return collect();
        }
        $programs = $program ? [$program] : CourseCatalog::programsForUser($viewer);
        $users = User::query()
            ->where('status', 'Active')
            ->whereNotIn('id', $skipUserIds ?: [0])
            ->whereHas('role', fn ($q) => $q->whereIn('role_name', [\App\Models\Role::FACULTY, \App\Models\Role::COORDINATOR]))
            ->whereHas('employee', fn ($q) => $q->when($programs !== null, fn ($w) => $w->whereIn('program', $programs)))
            ->with('employee')
            ->get();
        if ($users->isEmpty()) {
            return collect();
        }

        $span = $year->start_year.'-'.$year->end_year;
        $first = [];
        $courses = [];
        foreach (['eq', 'tg'] as $kind) {
            Document::query()
                ->join('folders', 'folders.folder_id', '=', 'documents.folder_id')
                ->whereIn('documents.uploaded_by', $users->pluck('id'))
                ->where('folders.slug', 'like', "{$kind}-{$semester}-{$span}-%")
                ->selectRaw('documents.uploaded_by as uid, folders.slug as slug, MIN(documents.created_at) as first_at')
                ->groupBy('documents.uploaded_by', 'folders.slug')
                ->get()
                ->each(function ($d) use (&$first, &$courses, $kind) {
                    $key = $kind === 'eq'
                        ? (preg_match('/-(prelims|midterms|finals)-(tos|toq)$/', $d->slug, $m) ? $m[2].'|'.$m[1] : null)
                        : (preg_match('/-(tg|lb)$/', $d->slug, $m) ? $m[1].'|' : null);
                    if ($key) {
                        $at = Carbon::parse($d->first_at);
                        $slot = $d->uid.'|'.$key;
                        $first[$slot] = isset($first[$slot]) && $first[$slot]->lt($at) ? $first[$slot] : $at;
                        if (preg_match('/-(?:subject|course)-(.+?)-(?:(?:prelims|midterms|finals)-(?:tos|toq)|tg|lb)$/', $d->slug, $c)) {
                            $courses[$slot][] = strtoupper($c[1]);
                        }
                    }
                });
        }

        $deadlines = $this->deadlines->forTerm($year->id, $semester);
        $now = now();
        $rows = collect();
        foreach ($users as $user) {
            $pieces = [['tg', null]];
            if (isset($first[$user->id.'|lb|'])) {
                $pieces[] = ['lb', null];
            }
            foreach (array_keys(self::TERMS) as $term) {
                $pieces[] = ['tos', $term];
                $pieces[] = ['toq', $term];
            }
            foreach ($pieces as [$item, $term]) {
                $at = $first[$user->id.'|'.$item.'|'.$term] ?? null;
                $due = $deadlines->get($term ?? $item)?->due_at;
                $rows->push([
                    'user_id' => (int) $user->id,
                    'name' => $user->employee?->full_name ?: $user->username,
                    'program' => (string) $user->employee?->program,
                    'course' => null, 'course_title' => null,
                    'item' => $item, 'term' => $term, 'due_at' => $due, 'submitted_at' => $at,
                    'status' => $at ? ($due && $at->gt($due) ? 'late' : 'on_time') : ($due && $due->gt($now) ? 'not_yet_due' : 'not_submitted'),
                    'label' => $this->itemLabel($item, $term),
                    'no_load' => true,
                    'uploaded_courses' => array_values(array_unique($courses[$user->id.'|'.$item.'|'.$term] ?? [])),
                ]);
            }
        }

        return $rows;
    }

    /**
     * One row per faculty × course × required file.
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(User $viewer, ?int $schoolYearId, string $semester, ?string $program): Collection
    {
        $year = $schoolYearId ? SchoolYear::find($schoolYearId) : null;
        if (!$year) {
            return collect();
        }

        $programs = $program ? [$program] : CourseCatalog::programsForUser($viewer);
        $loads = TeacherLoad::query()
            ->where('school_year_id', $year->id)->where('semester', $semester)->where('status', 'finalized')
            ->when($programs !== null, fn ($q) => $q->whereIn('program', $programs))
            ->when($viewer->isFaculty(), fn ($q) => $q->where('employee_id', $viewer->employee?->employee_id ?? 0))
            ->with(['items.course', 'employee.user'])
            ->get();

        $people = [];
        foreach ($loads as $load) {
            $user = $load->employee?->user;
            if (!$user || $user->status !== 'Active') {
                continue;
            }
            $courses = [];
            foreach ($load->items as $item) {
                $code = trim((string) ($item->course?->code ?? $item->course_code));
                if ($item->kind !== 'course' || $code === '') {
                    continue;
                }
                $courses[] = [
                    'code' => $code,
                    'title' => (string) ($item->course?->title ?? $item->title),
                    'lab' => (float) $item->lab_units > 0,
                ];
            }
            $people[] = [
                'user_id' => (int) $user->id,
                'name' => $load->employee->full_name ?: $user->username,
                'program' => (string) $load->program,
                'courses' => $courses,
            ];
        }

        return $this->expectedRows($people, $year, $semester);
    }

    /**
     * Names-panel rows for active Faculty/Coordinators in scope with no finalized load this semester
     * but with assigned courses on their profile (faculty_courses). Courses whose semester matches,
     * plus courses with no semester set (flagged), are checked per course like a load.
     */
    private function assignedRows(User $viewer, ?int $schoolYearId, string $semester, ?string $program, array $skipUserIds): Collection
    {
        $year = $schoolYearId ? SchoolYear::find($schoolYearId) : null;
        if (!$year || !Schema::hasTable('faculty_courses')) {
            return collect();
        }
        $programs = $program ? [$program] : CourseCatalog::programsForUser($viewer);
        $users = User::query()
            ->where('status', 'Active')
            ->whereNotIn('id', $skipUserIds ?: [0])
            ->whereHas('role', fn ($q) => $q->whereIn('role_name', [\App\Models\Role::FACULTY, \App\Models\Role::COORDINATOR]))
            ->whereHas('employee', fn ($q) => $q->when($programs !== null, fn ($w) => $w->whereIn('program', $programs)))
            ->whereHas('assignedCourses', fn ($q) => $q->where(fn ($t) => $t->where('semester', $semester)->orWhereNull('semester')))
            ->with(['employee', 'assignedCourses' => fn ($q) => $q->where(fn ($t) => $t->where('semester', $semester)->orWhereNull('semester'))->orderBy('code')])
            ->get();

        $people = $users->map(fn (User $user) => [
            'user_id' => (int) $user->id,
            'name' => $user->employee?->full_name ?: $user->username,
            'program' => (string) $user->employee?->program,
            'courses' => $user->assignedCourses->map(fn ($course) => [
                'code' => trim((string) $course->code),
                'title' => (string) $course->title,
                'lab' => (float) $course->lab_units > 0,
                'semester_unset' => $course->semester === null,
            ])->filter(fn ($c) => $c['code'] !== '')->values()->all(),
        ])->all();

        return $this->expectedRows($people, $year, $semester)->map(fn ($row) => $row + ['no_load' => true, 'assigned' => true]);
    }

    /**
     * Required files per person × course, each checked against the course's own leaf folder
     * (TG; LB only with lab units; TOS + TOQ for Prelims, Midterms, Finals).
     *
     * @param  list<array{user_id: int, name: string, program: string, courses: list<array{code: string, title: string, lab: bool, semester_unset?: bool}>}>  $people
     */
    private function expectedRows(array $people, SchoolYear $year, string $semester): Collection
    {
        $deadlines = $this->deadlines->forTerm($year->id, $semester);
        $span = $year->start_year.'-'.$year->end_year;
        $expected = [];
        foreach ($people as $person) {
            foreach ($person['courses'] as $course) {
                $slugCode = strtolower($course['code']);
                $base = [
                    'user_id' => $person['user_id'],
                    'name' => $person['name'],
                    'program' => $person['program'],
                    'course' => strtoupper($course['code']),
                    'course_title' => $course['title'],
                    'semester_unset' => (bool) ($course['semester_unset'] ?? false),
                ];
                $pieces = [['tg', null]];
                if ($course['lab']) {
                    $pieces[] = ['lb', null];
                }
                foreach (array_keys(self::TERMS) as $term) {
                    $pieces[] = ['tos', $term];
                    $pieces[] = ['toq', $term];
                }
                foreach ($pieces as [$kind, $term]) {
                    $prefix = ($term ? 'eq' : 'tg')."-{$semester}-{$span}";
                    $suffix = $term ? "{$term}-{$kind}" : $kind;
                    // Same course in two sections counts once.
                    $expected["{$person['user_id']}|{$slugCode}|{$kind}|{$term}"] ??= $base + [
                        'item' => $kind,
                        'term' => $term,
                        'slugs' => ["{$prefix}-subject-{$slugCode}-{$suffix}", "{$prefix}-course-{$slugCode}-{$suffix}"],
                        'due_at' => $deadlines->get($term ?? $kind)?->due_at,
                    ];
                }
            }
        }
        if ($expected === []) {
            return collect();
        }

        $slugs = collect($expected)->pluck('slugs')->flatten()->unique()->values();
        $folderIds = collect();
        foreach ($slugs->chunk(500) as $chunk) {
            $folderIds = $folderIds->union(Folder::whereIn('slug', $chunk->all())->pluck('folder_id', 'slug'));
        }
        $first = collect();
        if ($folderIds->isNotEmpty()) {
            $userIds = collect($expected)->pluck('user_id')->unique()->values()->all();
            $first = Document::query()
                ->whereIn('folder_id', $folderIds->values()->all())->whereIn('uploaded_by', $userIds)
                ->selectRaw('folder_id, uploaded_by, MIN(created_at) as first_at')
                ->groupBy('folder_id', 'uploaded_by')->get()
                ->mapWithKeys(fn ($d) => [$d->folder_id.'|'.$d->uploaded_by => Carbon::parse($d->first_at)]);
        }

        $now = now();

        return collect($expected)->map(function (array $row) use ($folderIds, $first, $now) {
            $found = collect($row['slugs'])
                ->map(fn ($slug) => isset($folderIds[$slug]) ? ['folder_id' => (int) $folderIds[$slug], 'at' => $first->get($folderIds[$slug].'|'.$row['user_id'])] : null)
                ->filter();
            $submittedAt = $found->pluck('at')->filter()->sort()->first();
            // Folder with the person's upload, else the first existing folder for this course + file.
            $folderId = ($found->first(fn ($f) => $f['at']) ?? $found->first())['folder_id'] ?? null;
            $due = $row['due_at'];
            $status = $submittedAt
                ? ($due && $submittedAt->gt($due) ? 'late' : 'on_time')
                : ($due && $due->gt($now) ? 'not_yet_due' : 'not_submitted');
            unset($row['slugs']);

            return $row + ['submitted_at' => $submittedAt, 'status' => $status, 'label' => $this->itemLabel($row['item'], $row['term']), 'folder_id' => $folderId];
        })->sortBy(fn ($r) => mb_strtolower($r['name']).'|'.$r['course'].'|'.$r['term'].'|'.$r['item'], SORT_NATURAL)->values();
    }

    public function itemLabel(string $item, ?string $term): string
    {
        return trim(($term ? self::TERMS[$term].' ' : '').self::ITEMS[$item]);
    }

    /** Rows narrowed by the list filters (term, item, search). Status applies per person in people(). */
    public function filterRows(Collection $rows, array $filters): Collection
    {
        return $rows
            ->when($filters['term'], fn ($c, $term) => $c->where('term', $term))
            ->when($filters['item'], fn ($c, $item) => $c->where('item', $item))
            ->when($filters['q'] !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['name'].' '.$r['course']), mb_strtolower($filters['q']))))
            ->values();
    }

    private function totals(Collection $rows): array
    {
        $counts = collect(self::STATUSES)->map(fn ($label, $key) => $rows->where('status', $key)->count())->all();
        $required = $rows->count();
        $submitted = $counts['on_time'] + $counts['late'];

        return $counts + [
            'required' => $required,
            'submitted' => $submitted,
            'rate' => $required ? round($submitted * 100 / $required, 1) : null,
            'faculty' => $rows->pluck('user_id')->unique()->count(),
        ];
    }

    /** Chart data: EQ terms × TOS/TOQ (true) or TG/LB (false), stacked by status. */
    private function byItem(Collection $rows, bool $exam): array
    {
        $groups = [];
        if ($exam) {
            foreach (self::TERMS as $term => $termLabel) {
                foreach (['tos', 'toq'] as $item) {
                    $groups[] = ['label' => $termLabel.' '.self::ITEMS[$item], 'term' => $term, 'item' => $item, 'rows' => $rows->where('term', $term)->where('item', $item)];
                }
            }
        } else {
            foreach (['tg' => 'Teaching Guide (TG)', 'lb' => 'Lab Manual (LB)'] as $item => $label) {
                $groups[] = ['label' => $label, 'term' => null, 'item' => $item, 'rows' => $rows->whereNull('term')->where('item', $item)];
            }
        }

        return collect($groups)->map(fn ($g) => [
            'label' => $g['label'], 'term' => $g['term'], 'item' => $g['item'], 'total' => $g['rows']->count(),
        ] + collect(self::STATUSES)->map(fn ($l, $s) => $g['rows']->where('status', $s)->count())->all())->all();
    }

    /** Completion % per program, catalog order (never sorted by result). */
    private function byProgram(Collection $rows): array
    {
        return collect(\App\Models\Program::codes())
            ->map(function ($code) use ($rows) {
                $set = $rows->where('program', $code);
                $done = $set->whereIn('status', ['on_time', 'late'])->count();

                return ['program' => $code, 'required' => $set->count(), 'submitted' => $done, 'rate' => $set->count() ? round($done * 100 / $set->count(), 1) : null];
            })
            ->filter(fn ($p) => $p['required'] > 0)->values()->all();
    }

    /** When files arrive relative to their deadline (only items that have one). */
    private function timing(Collection $rows): array
    {
        $buckets = ['More than 7 days early' => 0, '4–7 days early' => 0, '1–3 days early' => 0, 'On the due day' => 0, 'After the deadline' => 0];
        foreach ($rows as $row) {
            if (!$row['submitted_at'] || !$row['due_at']) {
                continue;
            }
            $hours = $row['submitted_at']->diffInHours($row['due_at'], false);
            $key = match (true) {
                $hours < 0 => 'After the deadline',
                $hours < 24 => 'On the due day',
                $hours < 72 => '1–3 days early',
                $hours < 168 => '4–7 days early',
                default => 'More than 7 days early',
            };
            $buckets[$key]++;
        }

        return ['labels' => array_keys($buckets), 'values' => array_values($buckets), 'total' => array_sum($buckets)];
    }

    /** People list (alphabetical) with per-person counts, narrowed by the list filters. */
    public function people(Collection $rows, array $filters): array
    {
        return $this->filterRows($rows, $filters)
            ->groupBy('user_id')
            ->map(function (Collection $set) {
                $first = $set->first();
                $missing = $set->whereIn('status', ['not_submitted', 'not_yet_due']);

                return [
                    'user_id' => $first['user_id'],
                    'name' => $first['name'],
                    'program' => $first['program'],
                    'required' => $set->count(),
                    'submitted' => $set->whereIn('status', ['on_time', 'late'])->count(),
                    'late' => $set->where('status', 'late')->values()->map(fn ($r) => $r['course'].' '.$r['label'])->all(),
                    'missing' => $missing->values()->map(fn ($r) => $r['course'].' '.$r['label'].($r['status'] === 'not_yet_due' ? ' (not yet due)' : ''))->all(),
                    'overdue' => $set->where('status', 'not_submitted')->count(),
                ];
            })
            ->filter(fn ($p) => match ($filters['status']) {
                'submitted' => $p['submitted'] === $p['required'],
                'not_submitted' => $p['submitted'] < $p['required'],
                'late' => $p['late'] !== [],
                default => true,
            })
            ->sortBy(fn ($p) => mb_strtolower($p['name']), SORT_NATURAL)
            ->values()->all();
    }

    /** Faculty's own checklist: per item group, submitted x of y and what is still missing. */
    private function checklist(Collection $rows): array
    {
        $groups = [['tg', null, 'Teaching Guide (TG)'], ['lb', null, 'Lab Manual (LB)']];
        foreach (self::TERMS as $term => $label) {
            $groups[] = ['tos', $term, $label.' TOS'];
            $groups[] = ['toq', $term, $label.' TOQ'];
        }

        return collect($groups)->map(function ($g) use ($rows) {
            [$item, $term, $label] = $g;
            $set = $rows->where('item', $item)->where('term', $term);

            return [
                'label' => $label, 'required' => $set->count(),
                'submitted' => $set->whereIn('status', ['on_time', 'late'])->count(),
                'due_at' => $set->first()['due_at'] ?? null,
                'missing' => $set->whereIn('status', ['not_submitted', 'not_yet_due'])->pluck('course')->values()->all(),
                'late' => $set->where('status', 'late')->pluck('course')->values()->all(),
            ];
        })->filter(fn ($g) => $g['required'] > 0)->values()->all();
    }

    /** Headline numbers with change vs the previous semester. */
    private function headline(Collection $rows, Collection $previousRows, ?array $previous, array $requests): array
    {
        $now = $this->totals($rows);
        $before = $this->totals($previousRows);

        return [
            'rate' => $now['rate'],
            'rateChange' => $now['rate'] !== null && $before['rate'] !== null ? round($now['rate'] - $before['rate'], 1) : null,
            'previousLabel' => $previous ? $previous['semester'].' Sem '.$previous['school_year'].'–'.($previous['school_year'] + 1) : null,
            'overdue' => $now['not_submitted'],
            'late' => $now['late'],
            'faculty' => $now['faculty'],
            'requestsOpen' => $requests['open'],
        ];
    }

    /** @return ?array{school_year: int, school_year_id: ?int, semester: string} */
    private function previousTerm(int $startYear, string $semester): ?array
    {
        [$year, $sem] = $semester === '2nd' ? [$startYear, '1st'] : [$startYear - 1, '2nd'];
        $id = SchoolYear::where('start_year', $year)->value('id');

        return $id ? ['school_year' => $year, 'school_year_id' => $id, 'semester' => $sem] : null;
    }

    /** Document requests ("other categories") for the school year, by category and status, scoped to the viewer. */
    public function requests(User $viewer, array $filters): array
    {
        $start = Carbon::create($filters['school_year'], 6, 1)->startOfDay();
        $end = $start->copy()->addYear();
        $programs = $filters['program'] ? [$filters['program']] : CourseCatalog::programsForUser($viewer);

        $rows = DocumentRequestRecipient::query()
            ->whereHas('request', fn ($q) => $q->where(fn ($w) => $w
                ->where('school_year_id', $filters['school_year_id'] ?? 0)
                ->orWhere(fn ($x) => $x->whereNull('school_year_id')->whereBetween('created_at', [$start, $end]))))
            ->when($viewer->isFaculty(), fn ($q) => $q->where('user_id', $viewer->id))
            ->when(!$viewer->isFaculty() && $programs !== null, fn ($q) => $q->whereHas('recipient.employee', fn ($e) => $e->whereIn('program', $programs)))
            ->with(['request.destinationFolder.managedCategory'])
            ->get();

        $statuses = ['pending' => 'Pending', 'submitted' => 'Submitted', 'changes_requested' => 'Changes requested', 'approved' => 'Approved', 'exempt' => 'Exempt', 'overdue' => 'Overdue'];
        $now = now();
        $categories = [];
        $submitHours = [];
        foreach ($rows as $row) {
            $request = $row->request;
            if (!$request) {
                continue;
            }
            $category = match ($request->request_category) {
                'teaching_guide' => 'Teaching Guide',
                'exam_questionnaire' => 'Exam Questionnaire',
                default => $request->destinationFolder?->managedCategory?->category_name ?? 'General',
            };
            $status = in_array($row->status, ['pending', 'changes_requested'], true) && $request->status === 'open' && $request->due_at?->lt($now)
                ? 'overdue' : (array_key_exists($row->status, $statuses) ? $row->status : 'pending');
            $categories[$category] ??= array_fill_keys(array_keys($statuses), 0);
            $categories[$category][$status]++;
            if ($row->submitted_at) {
                $submitHours[] = max(0, $row->created_at->diffInHours($row->submitted_at));
            }
        }
        ksort($categories, SORT_NATURAL | SORT_FLAG_CASE);
        $done = $rows->whereIn('status', ['submitted', 'approved'])->count();

        return [
            'statuses' => $statuses,
            'categories' => $categories,
            'sent' => $rows->count(),
            'submitted' => $done,
            'approved' => $rows->where('status', 'approved')->count(),
            'open' => $rows->whereIn('status', ['pending', 'changes_requested'])->filter(fn ($r) => $r->request?->status === 'open')->count(),
            'avgSubmitHours' => $submitHours ? round(array_sum($submitHours) / count($submitHours), 1) : null,
        ];
    }

    /** Review speed for TG/EQ files of the term in scope: first reviewer view, open notes, files revised. */
    private function reviewSpeed(User $viewer, array $filters): ?array
    {
        if (!Schema::hasTable('submission_views') || !$filters['school_year_id']) {
            return null;
        }
        $programs = $filters['program'] ? [$filters['program']] : CourseCatalog::programsForUser($viewer);
        $scope = fn ($q) => $q->where('school_year_id', $filters['school_year_id'])->where('semester', $filters['semester']);
        $inPrograms = fn (string $ownerColumn) => fn ($q) => $programs === null ? $q
            : $q->whereIn($ownerColumn, User::whereHas('employee', fn ($e) => $e->whereIn('program', $programs))->select('id'));

        $sets = [
            TeachingGuide::REVIEW_TYPE => TeachingGuide::query()->tap($scope)->tap($inPrograms('user_id'))->with('document')->get(['id', 'user_id', 'document_id', 'created_at']),
            ExamQuestionnaire::REVIEW_TYPE => ExamQuestionnaire::query()->tap($scope)->tap($inPrograms('submitted_by'))->with('document')->get(['id', 'submitted_by', 'document_id', 'created_at']),
        ];
        $hours = [];
        $openNotes = 0;
        $revised = 0;
        $files = 0;
        foreach ($sets as $type => $items) {
            if ($items->isEmpty()) {
                continue;
            }
            $files += $items->count();
            $revised += $items->filter(fn ($i) => (int) ($i->document?->version ?? 1) > 1)->count();
            $views = SubmissionView::where('submission_type', $type)->whereIn('submission_id', $items->pluck('id'))
                ->get(['submission_id', 'user_id', 'viewed_at'])->groupBy('submission_id');
            foreach ($items as $item) {
                $owner = (int) ($item->user_id ?? $item->submitted_by);
                $firstView = $views->get($item->id, collect())->where('user_id', '!=', $owner)->min('viewed_at');
                if ($firstView) {
                    $hours[] = max(0, $item->created_at->diffInHours(Carbon::parse($firstView)));
                }
            }
            $openNotes += SubmissionComment::where('submission_type', $type)->whereIn('submission_id', $items->pluck('id'))->whereNull('addressed_at')->count();
        }

        return [
            'files' => $files,
            'reviewed' => count($hours),
            'avgFirstReviewHours' => $hours ? round(array_sum($hours) / count($hours), 1) : null,
            'openNotes' => $openNotes,
            'revised' => $revised,
        ];
    }
}

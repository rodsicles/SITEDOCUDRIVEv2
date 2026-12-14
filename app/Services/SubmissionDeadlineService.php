<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Folder;
use App\Models\SchoolYear;
use App\Models\SubmissionDeadline;
use App\Models\TeacherLoad;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dean-set TG/LB and TOS/TOQ deadlines per school year + semester.
 * Who must submit = faculty with a finalized teacher load for that term (LB only for courses with lab units).
 * "Submitted" = the faculty member uploaded a file into that course's TG/LB or term TOS/TOQ folder.
 * Read-only against the folder tree: never creates folders.
 */
class SubmissionDeadlineService
{
    public const ITEMS = [
        'tg' => 'Teaching Guide (TG)',
        'lb' => 'Lab Manual (LB)',
        'prelims' => 'Prelims TOS/TOQ',
        'midterms' => 'Midterms TOS/TOQ',
        'finals' => 'Finals TOS/TOQ',
    ];

    public const TAB_ITEMS = [
        'teaching-guides' => ['tg', 'lb'],
        'exam-questionnaires' => ['prelims', 'midterms', 'finals'],
    ];

    /** due_reminders type used for faculty reminders (days_before 3/1, 0 = overdue notice). */
    public const REMINDER_TYPE = 'submission_deadline';

    public const OVERDUE_TYPE = 'submission_deadline_overdue';

    public static function available(): bool
    {
        return Schema::hasTable('submission_deadlines');
    }

    public static function canManage(?User $user): bool
    {
        return (bool) $user?->hasOversightAccess();
    }

    /** @return array{0: ?SchoolYear, 1: ?string} school year + '1st'/'2nd' from a TG/EQ semester folder slug */
    public function termFromSemesterFolder(?Folder $semester): array
    {
        if (!$semester || !preg_match('/^(?:tg|eq)-(1st|2nd)-(\d{4})-\d{4}/', (string) $semester->slug, $m)) {
            return [null, null];
        }

        return [SchoolYear::where('start_year', (int) $m[2])->first(), $m[1]];
    }

    /** @return Collection<string, SubmissionDeadline> keyed by item */
    public function forTerm(?int $schoolYearId, ?string $semester): Collection
    {
        if (!$schoolYearId || !$semester || !self::available()) {
            return collect();
        }

        return SubmissionDeadline::where('school_year_id', $schoolYearId)->where('semester', $semester)->get()->keyBy('item');
    }

    /**
     * Save (or clear, when blank) deadlines for the given items. Moving a date resets its sent reminders.
     * @param  array<string, ?string>  $dates  item => 'Y-m-d\TH:i' or null
     */
    public function save(User $actor, int $schoolYearId, string $semester, array $dates): int
    {
        $changed = 0;
        foreach ($dates as $item => $value) {
            if (!array_key_exists($item, self::ITEMS)) {
                continue;
            }
            $existing = SubmissionDeadline::where(compact('semester', 'item') + ['school_year_id' => $schoolYearId])->first();
            if (blank($value)) {
                if ($existing) {
                    $this->forgetReminders($existing->id);
                    $existing->delete();
                    $changed++;
                }
                continue;
            }
            $due = Carbon::parse($value);
            if ($existing && $existing->due_at->equalTo($due)) {
                continue;
            }
            if ($existing) {
                $this->forgetReminders($existing->id);
                $existing->update(['due_at' => $due, 'set_by' => $actor->id]);
            } else {
                SubmissionDeadline::create(['school_year_id' => $schoolYearId, 'semester' => $semester, 'item' => $item, 'due_at' => $due, 'set_by' => $actor->id]);
            }
            $changed++;
        }

        return $changed;
    }

    /**
     * Faculty still missing files for this deadline.
     * $skipRequested: leave out files the person already owes through an open Document Request for
     * the same course folder (the request sends its own reminders), so nobody is reminded twice.
     * @return array<int, array{user: User, missing: list<string>}> keyed by user id
     */
    public function missingFor(SubmissionDeadline $deadline, bool $skipRequested = false): array
    {
        $schoolYear = $deadline->schoolYear;
        if (!$schoolYear) {
            return [];
        }

        $isTg = in_array($deadline->item, ['tg', 'lb'], true);
        $prefix = ($isTg ? 'tg' : 'eq').'-'.$deadline->semester.'-'.$schoolYear->start_year.'-'.$schoolYear->end_year;
        $suffixes = $isTg ? [$deadline->item] : [$deadline->item.'-tos', $deadline->item.'-toq'];

        // user id => [course code => true]
        $required = [];
        $users = [];
        TeacherLoad::query()
            ->where('school_year_id', $deadline->school_year_id)
            ->where('semester', $deadline->semester)
            ->where('status', 'finalized')
            ->with(['items.course', 'employee.user'])
            ->get()
            ->each(function (TeacherLoad $load) use ($deadline, &$required, &$users) {
                $user = $load->employee?->user;
                if (!$user || $user->status !== 'Active') {
                    return;
                }
                foreach ($load->items as $item) {
                    if ($item->kind !== 'course') {
                        continue;
                    }
                    if ($deadline->item === 'lb' && (float) $item->lab_units <= 0) {
                        continue;
                    }
                    $code = $item->course?->code ?? $item->course_code;
                    if ($code) {
                        $required[$user->id][strtolower(trim($code))] = strtoupper(trim($code));
                        $users[$user->id] = $user;
                    }
                }
            });
        if ($required === []) {
            return [];
        }

        $slugs = [];
        foreach ($required as $codes) {
            foreach (array_keys($codes) as $code) {
                foreach ($suffixes as $suffix) {
                    foreach (['subject', 'course'] as $kind) {
                        $slugs[] = "{$prefix}-{$kind}-{$code}-{$suffix}";
                    }
                }
            }
        }
        $folders = Folder::whereIn('slug', array_unique($slugs))->pluck('slug', 'folder_id');
        // "folder_id|user_id" pairs that have at least one live file
        $uploaded = $folders->isEmpty() ? collect() : Document::query()
            ->whereIn('folder_id', $folders->keys())
            ->whereIn('uploaded_by', array_keys($required))
            ->select('folder_id', 'uploaded_by')->distinct()->get()
            ->map(fn ($d) => $folders[$d->folder_id].'|'.$d->uploaded_by)
            ->flip();

        // "slug|user_id" pairs already covered by an open request (pending or changes requested).
        $requested = !$skipRequested || $folders->isEmpty() ? collect() : \App\Models\DocumentRequestRecipient::query()
            ->whereIn('user_id', array_keys($required))
            ->whereIn('status', ['pending', 'changes_requested'])
            ->whereHas('request', fn ($q) => $q->where('status', 'open')->whereIn('destination_folder_id', $folders->keys()))
            ->with('request:id,destination_folder_id')
            ->get()
            ->map(fn ($r) => $folders[$r->request->destination_folder_id].'|'.$r->user_id)
            ->flip();

        $missing = [];
        foreach ($required as $userId => $codes) {
            foreach ($codes as $code => $display) {
                foreach ($suffixes as $suffix) {
                    $done = $uploaded->has("{$prefix}-subject-{$code}-{$suffix}|{$userId}")
                        || $uploaded->has("{$prefix}-course-{$code}-{$suffix}|{$userId}");
                    $viaRequest = $requested->has("{$prefix}-subject-{$code}-{$suffix}|{$userId}")
                        || $requested->has("{$prefix}-course-{$code}-{$suffix}|{$userId}");
                    if (!$done && !$viaRequest) {
                        $missing[$userId][] = $display.($isTg ? '' : ' '.strtoupper(substr($suffix, -3)));
                    }
                }
            }
        }

        return collect($missing)->map(fn ($items, $userId) => ['user' => $users[$userId], 'missing' => $items])->all();
    }

    /** Deadline that applies to a TG/EQ submission, if any. */
    public function deadlineForSubmission($submission): ?SubmissionDeadline
    {
        if (!self::available() || !$submission?->school_year_id || !$submission?->semester) {
            return null;
        }
        $folderName = strtoupper((string) Folder::whereKey($submission->folder_id)->value('folder_name'));
        $item = $submission instanceof \App\Models\TeachingGuide
            ? ($folderName === 'LB' ? 'lb' : 'tg')
            : app(AcademicHierarchyService::class)->examTypeToAssessmentSlug((string) $submission->exam_type);

        return SubmissionDeadline::where('school_year_id', $submission->school_year_id)
            ->where('semester', $submission->semester)->where('item', $item)->first();
    }

    public function label(SubmissionDeadline $deadline): string
    {
        return self::ITEMS[$deadline->item] ?? $deadline->item;
    }

    public function termLabel(SubmissionDeadline $deadline): string
    {
        $year = $deadline->schoolYear;

        return $deadline->semester.' Sem'.($year ? ' AY '.$year->start_year.'–'.$year->end_year : '');
    }

    public function boardUrl(User $user, SubmissionDeadline $deadline): string
    {
        $prefix = $user->isDeanOrSecretary() ? 'dean' : ($user->isProgramCoordinator() ? 'coordinator' : 'faculty');
        $tab = in_array($deadline->item, ['tg', 'lb'], true) ? 'teaching-guides' : 'exam-questionnaires';

        return \Illuminate\Support\Facades\Route::has($prefix.'.documents')
            ? route($prefix.'.documents', ['tab' => $tab])
            : url('/');
    }

    private function forgetReminders(int $deadlineId): void
    {
        if (Schema::hasTable('due_reminders')) {
            DB::table('due_reminders')->whereIn('remindable_type', [self::REMINDER_TYPE, self::OVERDUE_TYPE])
                ->where('remindable_id', $deadlineId)->delete();
        }
    }
}

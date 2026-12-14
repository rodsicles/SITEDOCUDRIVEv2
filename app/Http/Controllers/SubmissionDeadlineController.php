<?php

namespace App\Http\Controllers;

use App\Models\DashboardLog;
use App\Models\SchoolYear;
use App\Services\SubmissionDeadlineService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Dean / Secretary / Admin set TG/LB and TOS/TOQ deadlines from the Submission Board. */
class SubmissionDeadlineController extends Controller
{
    public function update(Request $request, SubmissionDeadlineService $deadlines)
    {
        $user = $request->user();
        abort_unless(SubmissionDeadlineService::canManage($user), 403, 'Only the Dean office can set submission deadlines.');
        abort_unless(SubmissionDeadlineService::available(), 503, 'Run the latest migration first.');

        $validated = $request->validate([
            'school_year_id' => ['required', 'integer', Rule::exists('school_years', 'id')],
            'semester' => ['required', Rule::in(['1st', '2nd'])],
            'tab' => ['required', Rule::in(array_keys(SubmissionDeadlineService::TAB_ITEMS))],
            'due' => ['nullable', 'array'],
            'due.*' => ['nullable', 'date'],
        ]);

        $items = SubmissionDeadlineService::TAB_ITEMS[$validated['tab']];
        $dates = collect($items)->mapWithKeys(fn ($item) => [$item => $validated['due'][$item] ?? null])->all();
        $changed = $deadlines->save($user, (int) $validated['school_year_id'], $validated['semester'], $dates);

        if ($changed > 0) {
            $year = SchoolYear::find($validated['school_year_id']);
            DashboardLog::create([
                'user_id' => $user->id,
                'activity' => 'Updated submission deadlines: '.$validated['semester'].' Sem AY '.$year?->start_year.'–'.$year?->end_year,
                'activity_type' => 'submission_deadlines_updated',
                'visibility' => 'dean',
            ]);
        }

        return back()->with('success', $changed > 0 ? 'Submission deadlines saved. Faculty will be reminded 3 days and 1 day before.' : 'No deadline changes.');
    }
}

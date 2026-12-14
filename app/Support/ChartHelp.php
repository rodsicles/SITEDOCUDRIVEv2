<?php

namespace App\Support;

/**
 * Short "?" descriptions for Analytics charts (partials/ui/chart-help.blade.php).
 * Each entry: title + paragraphs. Keep them plain and factual: what is counted, how, and how to read it.
 */
class ChartHelp
{
    public const TEXTS = [
        'terms' => ['TOS & TOQ by term', [
            'Each bar is one required file type for a term (Prelims, Midterms, Finals; TOS and TOQ).',
            'Colours split the required files by status: on time, late (after the Dean-set deadline), not yet due, and not submitted. Required files come from finalized Teacher\'s Loads: one TOS and one TOQ per course per term.',
            'Click a coloured segment to open the people list filtered to that file and status.',
        ]],
        'guides' => ['Teaching Guides & Lab Manuals', [
            'One bar for Teaching Guides (TG) and one for Lab Manuals (LB), split by status.',
            'Every course on a finalized load needs a TG. An LB is only required for courses with lab units.',
        ]],
        'overall' => ['Overall status', [
            'All required files this term (TG, LB, TOS, TOQ) shared by status.',
            'Use it to see at a glance how much is done, late, still missing, or not yet due.',
        ]],
        'program' => ['Program comparison', [
            'One bar per program. Each bar is 100% of that program\'s required files, split into on time, late, not yet due and not submitted.',
            'The dashed line is the 90% completion target. In the table, "Gap to 90%" shows how many percentage points a program still needs.',
            'Programs stay in catalog order, not ranked.',
        ]],
        'year' => ['This year vs last year', [
            'Completion % (submitted ÷ required) for Prelims, Midterms, Finals and TG & LB, this school year against the same semester last school year.',
            'Last year is worked out from that year\'s finalized loads and uploads. If there were no finalized loads last year, only this year is shown.',
        ]],
        'progress' => ['Progress this semester', [
            'Completion % at the end of each day this semester, for the programs you can see.',
            'A snapshot is saved every night at 11:50 PM, so the line starts once two days have been recorded.',
        ]],
        'timing' => ['When files arrive', [
            'Share of submitted files by how early or late they arrived compared with their deadline: 7+ days early down to 4+ days late.',
            'Green bars are on time, red bars are late. A tall "Due day" bar means most people submit at the last minute.',
            'Only files that have a deadline are counted.',
        ]],
        'aging' => ['How long overdue', [
            'Files whose deadline has passed and are still not submitted, grouped by how many days overdue they are.',
            'A growing "15+ days" bar means files are being left behind, not just submitted late.',
        ]],
        'heatmap' => ['Completion by subject', [
            'Each row is a subject; each cell is the % of that file submitted by everyone who teaches it (TG, LB, then TOS and TOQ per term).',
            'Darker green means more complete. A red 0% means nothing is in yet although it is due. "Not due" means the deadline has not passed and nothing is in. A blank cell means that file is not required (LB only for lab subjects).',
            'A subject that is low across many teachers usually points to a folder or curriculum issue, not one person.',
        ]],
        'requests' => ['Recipients by category and status', [
            'Document requests sent this school year, grouped by category. Each bar counts the people who received a request, split by where they are: pending, submitted, changes requested, approved and so on.',
        ]],
        'weekly' => ['Weekly activity', [
            'Number of actions recorded each week (logins, views, uploads and other activity in the activity log).',
            'The dashed line is the average for the weeks shown. Use 4 wks, 12 wks or S.Y. to change the range. Hover a point to see how many people were active that week.',
        ]],
        'weeklyMine' => ['Your weekly activity', [
            'Number of your own actions recorded each week (logins, views, uploads and other activity).',
            'The dashed line is your average for the weeks shown.',
        ]],
        'breakdown' => ['Activity breakdown', [
            'Share of all recorded actions by type this school year. The five most common types are shown; the rest are grouped as "Other".',
            'Open "View all" to see every type with its count.',
        ]],
        'monthly' => ['Monthly submission trend', [
            'Teaching Guide and Exam Questionnaire submissions per month over the last 12 months, for the filters you chose.',
            'Longer bars mean more files were submitted that month.',
        ]],
        'overview' => ['Submission overview', [
            'Your own Teaching Guide and Exam Questionnaire submissions per month over the last 12 months.',
        ]],
        'tasks' => ['Task status', [
            'All tasks in the system grouped by their current status. Longer bars mean more tasks in that status.',
        ]],
    ];

    /** @return array{0: string, 1: list<string>} */
    public static function get(string $key): array
    {
        return self::TEXTS[$key] ?? [$key, []];
    }
}

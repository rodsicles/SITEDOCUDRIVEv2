<?php

namespace App\Support;

/**
 * Short texts for the "?" help bubbles (partials/ui/help.blade.php, resources/js/help-tip.js).
 * Each entry: [title, text]. Keep the text to one or two plain sentences (MAX_LENGTH) and
 * check it against the code before changing it: it must describe current behaviour.
 */
class HelpTips
{
    public const MAX_LENGTH = 170;

    public const TEXTS = [
        // Analytics: submission compliance
        'whoSubmitted' => ['Who submitted', 'A–Z list for the chosen term. Click a name to see each subject. Without a finalized load, assigned courses are checked. Near due = within 3 days.'],
        'terms' => ['TOS & TOQ by term', 'Required TOS and TOQ per term, split by status. Required files come from finalized Teacher’s Loads. Click a colour to see who.'],
        'guides' => ['Teaching Guides & Lab Manuals', 'TG and LB by status. Every course on a finalized load needs a TG; an LB only when the course has lab units.'],
        'overall' => ['Overall status', 'All required files this term (TG, LB, TOS, TOQ) by status: on time, late, not yet due or missing.'],
        'program' => ['Program comparison', 'Each bar is 100% of a program’s required files. Dashed line = 90% target. Programs are in catalog order, not ranked.'],
        'year' => ['This year vs last year', 'Completion % (submitted ÷ required) per section, this school year against the same semester last year.'],
        'progress' => ['Progress this semester', 'Completion % at the end of each day this semester. A snapshot is saved every night at 11:50 PM.'],
        'timing' => ['When files arrive', 'Submitted files by how early or late they came vs their deadline. Green = on time, red = late. Only files with a deadline count.'],
        'aging' => ['How long overdue', 'Missing files past their deadline, grouped by days overdue. A growing 15+ bar means files are being left behind.'],
        'heatmap' => ['Completion by subject', '% of each file submitted per subject. Darker = more complete, red 0% = due and empty, blank = not required.'],
        'requests' => ['Recipients by category and status', 'People who received a document request this school year, by request category and their current status.'],

        // Analytics: engagement and submissions
        'activeUsers' => ['Active users', 'People with any activity in the last 7 days ÷ active Faculty and Coordinators in scope. ▲▼ compares with the 7 days before.'],
        'uploaded' => ['Uploaded', '% of people who uploaded at least one file. S.Y. = whole school year, 1st Sem = Aug 1–Jan 14, 2nd Sem = Jan 15–May 31.'],
        'peopleStatus' => ['Status', 'Active = activity in the last 7 days. Quiet = 8–30 days. Inactive = longer or never. No upload = has never uploaded a file.'],
        'weekly' => ['Weekly activity', 'Actions recorded each week. Dashed line = average for the weeks shown. Hover a point to see active users that week.'],
        'weeklyMine' => ['Your weekly activity', 'Your actions recorded each week. Dashed line = your average for the weeks shown.'],
        'breakdown' => ['Activity breakdown', 'Share of all actions by type this school year. The top 5 are shown; the rest are grouped as Other.'],
        'monthly' => ['Monthly submission trend', 'Teaching Guide and Exam Questionnaire submissions per month over the last 12 months, for the filters you chose.'],
        'overview' => ['Submission overview', 'Your Teaching Guide and Exam Questionnaire submissions per month over the last 12 months.'],
        'tasks' => ['Task status', 'All tasks grouped by their current status.'],

        // Other pages
        'loads' => ['Draft, finalized, revision', 'Draft = still being prepared. Finalized = in use and sets the files each person must submit. A revision keeps the finalized load in use until published.'],
        'loadsFaculty' => ['Your teaching loads', 'Only finalized loads are shown. They decide which TG, LB, TOS and TOQ you are expected to submit.'],
        'deadlines' => ['Deadlines', 'Set per term by the Dean’s office. Files uploaded after a deadline still count but show as late in Analytics.'],
        'requestAction' => ['Needs your action', 'Open requests where you are Pending or Changes requested. Other statuses: Submitted (awaiting review), Approved, Exempt.'],
        'requestDestination' => ['Filing destination', 'Where the submitted file is saved. Teaching Guide and exam requests save into the course’s board folder, so the board and Analytics count it.'],
        'upload' => ['Uploading', 'Pick a folder first, then up to 3 files (10 MB each). The folder decides where the files live and who can open them.'],
        'privateFolder' => ['Private folder', 'Make Private hides this folder and everything inside from everyone but you, and un-shares its files. Blocked while a requested file inside is open.'],
        'sections' => ['Section status', 'Only active sections appear in Teacher’s Load dropdowns. Inactive sections stay on loads that were already saved.'],
        'recycleBin' => ['Deleted files', 'Kept here for 30 days, then removed for good automatically. Restore puts a file back in its folder, or in Uncategorized.'],
        'resetRequests' => ['Password reset requests', 'Approve gives a one-time temporary password to hand over securely; the user must change it at first login. Requests expire after 24 hours.'],
        'activityLog' => ['Reset and earlier records', 'Reset starts a fresh view; nothing is deleted. Use View earlier records to see everything from before the reset.'],
    ];

    /** @return array{0: string, 1: string} */
    public static function get(string $key): array
    {
        return self::TEXTS[$key] ?? [$key, ''];
    }
}

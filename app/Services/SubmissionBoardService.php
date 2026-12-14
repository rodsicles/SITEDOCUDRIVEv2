<?php

namespace App\Services;

use App\Models\Document;
use App\Models\ExamQuestionnaire;
use App\Models\Folder;
use App\Models\TeachingGuide;
use App\Models\User;
use App\Support\CoordinatorDepartment;
use App\Support\CourseCatalog;
use App\Support\IteSubjects;
use App\Support\SchoolTerm;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One-page "Submission Board" for Teaching Guides and Exam Questionnaires:
 * semester tabs → one row per course → one cell per upload folder (TG/LB or term × TOS/TOQ).
 * Reads the existing folder hierarchy only; folders are still created lazily on upload.
 */
class SubmissionBoardService
{
    public const KIND_TITLES = [
        'tos' => 'TOS — Table of Specifications',
        'toq' => 'TOQ — Table of Questions',
        'tg' => 'TG — Teaching Guide',
        'lb' => 'LB — Lab Manual',
    ];

    public const KIND_HEADERS = [
        'tos' => 'TOS · Table of Specifications',
        'toq' => 'TOQ · Table of Questions',
        'tg' => 'TG · Teaching Guide',
        'lb' => 'LB · Lab Manual',
    ];

    public const STATE_LABELS = ['submitted' => 'Submitted', 'viewed' => 'Viewed', 'needs_revision' => 'Needs revision', 'revised' => 'Revised', 'approved' => 'Approved', 'shared' => 'Shared'];

    private const STATE_RANK = ['needs_revision' => 6, 'revised' => 5, 'submitted' => 4, 'viewed' => 3, 'approved' => 2, 'shared' => 1];

    public function __construct(private readonly SubmissionReviewService $reviews) {}

    public static function supportsTab(?string $tab): bool
    {
        return in_array($tab, ['teaching-guides', 'exam-questionnaires'], true);
    }

    /** @return list<array{slug: ?string, label: ?string, kinds: array<string, string>}> */
    public function columns(string $tab): array
    {
        if ($tab === 'teaching-guides') {
            return [['slug' => null, 'label' => null, 'kinds' => ['tg' => 'TG', 'lb' => 'LB']]];
        }

        return collect(AcademicHierarchyService::EQ_ASSESSMENT_FOLDERS)
            ->map(fn (string $label, string $slug) => ['slug' => $slug, 'label' => $label, 'kinds' => ['tos' => 'TOS', 'toq' => 'TOQ']])
            ->values()->all();
    }

    public function build(User $viewer, string $tab, ?Folder $category, mixed $semesterId, string $role): array
    {
        $semesters = $category ? $category->children->values() : collect();
        $semester = $semesters->firstWhere('folder_id', (int) $semesterId)
            ?? $semesters->first(fn (Folder $f) => str_contains((string) $f->slug, '-'.SchoolTerm::current().'-'))
            ?? $semesters->first();

        $columns = $this->columns($tab);
        $base = ['tab' => $tab, 'columns' => $columns, 'semesters' => $semesters, 'semester' => $semester, 'rows' => [], 'filled' => 0, 'slots' => 0, 'banner' => []];
        if (!$semester) {
            return $base;
        }

        $subjectFolders = $this->subjectFolders($semester, $viewer);
        $leafFolders = $subjectFolders->mapWithKeys(fn (Folder $subject) => [$subject->folder_id => $this->leafMap($subject, $tab)]);
        $leafIds = $leafFolders->flatten()->filter()->map(fn (Folder $f) => $f->folder_id)->all();
        $documents = $this->documents($leafIds, $viewer);

        $semesterCode = preg_match('/-(1st|2nd)-/', (string) $semester->slug, $m) ? $m[1] : null;
        $assigned = $viewer->isFaculty() ? $viewer->assignedCourses()->pluck('courses.code')->map(fn ($c) => strtolower($c))->all() : [];
        $courses = CourseCatalog::queryForUser($viewer)->get()
            ->filter(fn ($course) => !$course->semester || !$semesterCode || $course->semester === $semesterCode);

        $rows = [];
        foreach ($courses as $course) {
            $rows[strtolower((string) IteSubjects::codeFromLabel($course->label()))] = ['code' => $course->code, 'title' => $course->title, 'label' => $course->label(), 'subject' => null];
        }
        foreach ($subjectFolders as $subject) {
            $key = $this->subjectKey($subject);
            $rows[$key] ??= ['code' => IteSubjects::codeFromLabel($subject->folder_name) ?? $subject->folder_name, 'title' => trim(Str::after($subject->folder_name, '–')) ?: $subject->folder_name, 'label' => $subject->folder_name, 'subject' => null];
            $rows[$key]['subject'] = $subject;
        }

        $filled = 0;
        $built = [];
        $banner = [];
        foreach ($rows as $key => $row) {
            $leaves = $row['subject'] ? $leafFolders->get($row['subject']->folder_id, []) : [];
            $cells = [];
            $mine = in_array($key, $assigned, true);
            foreach ($columns as $group) {
                foreach ($group['kinds'] as $kind => $kindLabel) {
                    $leafKey = ($group['slug'] ? $group['slug'].'-' : '').$kind;
                    $leaf = $leaves[$leafKey] ?? null;
                    $files = $leaf ? $documents->get($leaf->folder_id, collect()) : collect();
                    $mine = $mine || $files->contains(fn (Document $d) => (int) $d->uploaded_by === (int) $viewer->id);
                    $state = $files->isEmpty() ? 'empty' : $files->map(fn (Document $d) => $d->getAttribute('board_state'))
                        ->sortByDesc(fn ($s) => self::STATE_RANK[$s] ?? 0)->first();
                    $filled += $files->isEmpty() ? 0 : 1;
                    $latest = $files->first();
                    $entries = $files->map(fn (Document $d) => $this->fileEntry($d, $viewer, $role))->values()->all();
                    $cellId = 'c'.count($built).'-'.$leafKey;
                    // Revision banner: open notes on files this viewer owns (and can revise).
                    foreach ($entries as $entry) {
                        foreach ($entry['revise'] ? $entry['comments'] : [] as $comment) {
                            if ($comment['open']) {
                                $banner[] = [
                                    'cell' => $cellId,
                                    'term' => $group['slug'],
                                    'where' => collect([$row['code'], $group['label'], strtoupper($kind)])->filter()->implode(' · '),
                                    'location' => $comment['location'],
                                    'body' => $comment['body'],
                                    'by' => $comment['by'],
                                ];
                            }
                        }
                    }
                    $cells[] = [
                        'id' => $cellId,
                        'term' => $group['slug'],
                        'kind' => $kind,
                        'folderId' => $leaf?->folder_id,
                        'count' => $files->count(),
                        'state' => $state,
                        'open' => $files->sum(fn (Document $d) => $d->getAttribute('board_open') ?? 0),
                        'maxVersion' => (int) $files->max('version'),
                        'latest' => $latest ? 'v'.max(1, (int) $latest->version).' · '.$latest->created_at?->format('M j') : null,
                        'firstAt' => $files->min('created_at'),
                        'path' => collect([$this->semesterLabel($semester), $row['code'], $group['label']])->filter()->implode(' › '),
                        'title' => self::KIND_TITLES[$kind],
                        'files' => $entries,
                    ];
                }
            }
            $built[] = $row + ['cells' => $cells, 'mine' => $mine];
        }

        usort($built, fn ($a, $b) => strnatcasecmp($a['code'], $b['code']));

        [$schoolYear, $termCode] = app(SubmissionDeadlineService::class)->termFromSemesterFolder($semester);

        return array_merge($base, [
            'schoolYear' => $schoolYear,
            'termCode' => $termCode,
            'deadlines' => app(SubmissionDeadlineService::class)->forTerm($schoolYear?->id, $termCode),
            'rows' => $built,
            'filled' => $filled,
            'slots' => count($built) * collect($columns)->sum(fn ($g) => count($g['kinds'])),
            'banner' => $banner,
        ]);
    }

    /**
     * Map an old TG/EQ folder link to the board: its semester, EQ term and (for upload folders) the cell to open.
     * @param  iterable<Folder>  $ancestors
     * @return array{semester: ?int, term: ?string, folder: ?int}
     */
    public function focusFor(Folder $folder, iterable $ancestors): array
    {
        $hierarchy = app(AcademicHierarchyService::class);
        $path = collect($ancestors)->push($folder);
        $semester = $path->first(fn (Folder $f) => $hierarchy->isTgSemesterFolder($f) || $hierarchy->isEqSemesterFolder($f));
        $assessment = $path->first(fn (Folder $f) => $hierarchy->isEqAssessmentFolder($f));
        $term = $assessment ? array_search(trim((string) $assessment->folder_name), AcademicHierarchyService::EQ_ASSESSMENT_FOLDERS, true) : false;
        $isLeaf = $hierarchy->isTgUploadLeafFolder($folder) || $hierarchy->isEqUploadLeafFolder($folder);

        return [
            'semester' => $semester?->folder_id,
            'term' => $term === false ? null : $term,
            'folder' => $isLeaf ? $folder->folder_id : null,
        ];
    }

    public function semesterLabel(Folder $semester): string
    {
        return preg_match('/^(1st|2nd) Semester AY (\d{4})-(\d{4})/i', $semester->folder_name, $m)
            ? $m[1].' Sem '.$m[2].'–'.$m[3]
            : $semester->folder_name;
    }

    /** Subject folders under the semester the viewer may open (same rules as folder view). */
    private function subjectFolders(Folder $semester, User $viewer): Collection
    {
        $folders = $semester->children()->system()->visibleTo($viewer)
            ->with(['children' => fn ($q) => $q->system()->visibleTo($viewer)->with(['children' => fn ($c) => $c->system()->visibleTo($viewer)])])
            ->get()
            ->filter(fn (Folder $f) => str_contains((string) $f->slug, '-subject-') || str_contains((string) $f->slug, '-course-'))
            ->values();

        return $viewer->isDeanOrSecretary() ? $folders : CoordinatorDepartment::filterSubjectFolders($folders, $viewer)->values();
    }

    private function subjectKey(Folder $subject): string
    {
        return preg_match('/-(?:subject|course)-(.+)$/', strtolower((string) $subject->slug), $m)
            ? $m[1]
            : strtolower((string) (IteSubjects::codeFromLabel($subject->folder_name) ?? $subject->folder_name));
    }

    /** @return array<string, Folder> e.g. ['tg' => Folder] or ['prelims-tos' => Folder] */
    private function leafMap(Folder $subject, string $tab): array
    {
        $map = [];
        foreach ($subject->children as $child) {
            $name = strtoupper(trim((string) $child->folder_name));
            if ($tab === 'teaching-guides') {
                if (in_array($name, ['TG', 'LB'], true)) {
                    $map[strtolower($name)] = $child;
                }
                continue;
            }
            $term = array_search(trim((string) $child->folder_name), AcademicHierarchyService::EQ_ASSESSMENT_FOLDERS, true);
            if ($term === false) {
                continue;
            }
            foreach ($child->children as $leaf) {
                $kind = strtolower(trim((string) $leaf->folder_name));
                if (in_array($kind, ['tos', 'toq'], true)) {
                    $map[$term.'-'.$kind] = $leaf;
                }
            }
        }

        return $map;
    }

    /** Visible live files grouped by folder, each tagged with its review state. */
    private function documents(array $folderIds, User $viewer): Collection
    {
        if ($folderIds === []) {
            return collect();
        }

        $documents = Document::query()
            ->whereIn('folder_id', $folderIds)
            ->onlyApprovedShareable()
            ->visibleTo($viewer)
            ->with(['uploader.employee', 'teachingGuide', 'examQuestionnaire', 'versions', 'requestSubmissions.request.requester.employee'])
            ->orderByDesc('created_at')
            ->get();

        $this->reviews->decorate($documents->pluck('teachingGuide')->filter());
        $this->reviews->decorate($documents->pluck('examQuestionnaire')->filter());

        $documents->each(function (Document $document) {
            $status = ($document->teachingGuide ?? $document->examQuestionnaire)?->review_status;
            $document->setAttribute('board_state', match ($status['key'] ?? null) {
                'needs_revision' => 'needs_revision',
                'revised' => 'revised',
                'submitted' => 'submitted',
                'viewed' => 'viewed',
                'approved' => 'approved',
                default => 'shared',
            });
            $document->setAttribute('board_open', $status['open'] ?? 0);
        });

        return $documents->groupBy('folder_id');
    }

    /**
     * "Requested by … · Approved" when this file answered a Document Request, so the request
     * status shows beside the board's review status instead of looking like a second record.
     */
    private function requestLabel(Document $document): ?string
    {
        $recipient = $document->requestSubmissions->sortByDesc('updated_at')->first();
        $request = $recipient?->request;
        if (!$request) {
            return null;
        }
        $status = match ($recipient->status) {
            'approved' => 'Approved',
            'changes_requested' => 'Changes requested',
            'exempt' => 'Exempt',
            'pending' => 'Pending',
            default => 'Submitted, awaiting approval',
        };
        $by = $request->requester?->employee?->full_name ?? $request->requester?->username ?? 'requester';

        return 'Requested by '.$by.($request->status === 'cancelled' ? ' (cancelled)' : '').' · '.$status;
    }

    private function fileEntry(Document $document, User $viewer, string $role): array
    {
        $submission = $document->teachingGuide ?? $document->examQuestionnaire;
        $status = $submission?->review_status;
        $panel = $submission ? $this->reviews->panel($submission, $viewer) : null;
        $name = fn (?User $user) => $user?->employee?->full_name ?? $user?->username ?? 'Unknown';
        $version = max(1, (int) ($document->version ?? 1));

        return [
            'id' => $document->document_id,
            'title' => $document->document_title ?: $document->original_filename,
            'filename' => $document->original_filename,
            'meta' => 'Uploaded by '.$name($document->uploader).' · '.$document->created_at?->format('M d, Y').' · '.$this->size($document->file_size).' · v'.$version,
            'request' => $this->requestLabel($document),
            'status' => $status ? ['key' => $status['key'], 'label' => $status['label'].($status['open'] ? ' · '.$status['detail'] : ''), 'tone' => $document->getAttribute('board_state')] : null,
            'viewUrl' => route($role.'.view-document', $document->document_id),
            'downloadUrl' => route($role.'.download-document', $document->document_id),
            'versions' => $document->versions->map(fn ($v) => [
                'label' => 'v'.$v->version_number.' · '.$v->created_at?->format('M d, Y'),
                'viewUrl' => route('document-versions.view', $v->id),
                'downloadUrl' => route('document-versions.download', $v->id),
            ])->values()->all(),
            'note' => $panel && $panel['canComment'] ? ['url' => $panel['commentUrl'], 'title' => $submission->title, 'version' => $panel['version']] : null,
            'revise' => $panel && $panel['canRevise'] ? ['url' => $panel['reviseUrl'], 'accept' => $panel['acceptsWord'] ? '.pdf,.doc,.docx' : '.pdf'] : null,
            'comments' => $panel ? $panel['comments']->map(fn ($c) => [
                'location' => $c->location,
                'body' => $c->body,
                'meta' => ($c->author ? $this->reviews->reviewerLabel($c->author) : 'Reviewer').' · '.$c->created_at?->format('M d, Y').' · v'.$c->version.' · '.($c->addressed_at ? 'Addressed' : 'Open'),
                'open' => $c->addressed_at === null,
                'by' => ($c->author ? $this->reviews->reviewerLabel($c->author) : 'Reviewer').', '.$c->created_at?->format('M j'),
                'addressUrl' => $panel['isOwner'] && $c->addressed_at === null ? route('submission-reviews.comments.addressed', $c->id) : null,
            ])->values()->all() : [],
            'views' => $panel ? $panel['views']->map(fn ($v) => [
                'label' => 'Viewed by '.$v->role_name,
                'meta' => $name($v->viewer).' · '.$v->viewed_at?->format('M d, Y').' · v'.$v->version,
            ])->values()->all() : [],
        ];
    }

    private function size(?int $bytes): string
    {
        $bytes = (int) $bytes;

        return $bytes >= 1048576 ? round($bytes / 1048576, 1).' MB' : max(1, round($bytes / 1024, 1)).' KB';
    }
}

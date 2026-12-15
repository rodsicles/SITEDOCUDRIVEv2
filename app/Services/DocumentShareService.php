<?php

namespace App\Services;

use App\Models\DashboardLog;
use App\Models\Document;
use App\Models\Notification;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Share access" on a file (More menu → Share access).
 *
 * Rules (2026-12-15, approved): the uploader of a file may give View/Download access to any active employee
 * (Faculty of any program, Program Coordinators, Dean's office). Shares use the existing document_recipients
 * table, which Document::canView() and scopeVisibleTo() already honour. Not allowed for files in a private folder
 * (private stays private), Teaching Guide / Exam Questionnaire files (recipients would narrow their board
 * visibility), or files that are in the Recycle Bin.
 */
class DocumentShareService
{
    public const MAX_PEOPLE = 200;

    /** Why this user cannot share this file, or null when they can. */
    public function blockedReason(Document $document, User $user): ?string
    {
        if ((int) $document->uploaded_by !== (int) $user->id) {
            return 'Only the person who uploaded this file can share it.';
        }
        if ($document->trashed()) {
            return 'Restore this file from the Recycle Bin before sharing it.';
        }
        if (in_array($document->category, Document::SHAREABLE_CATEGORIES, true)) {
            return 'Teaching Guide and Exam Questionnaire files follow the Submission Board rules and cannot be shared here.';
        }
        $folder = $document->relationLoaded('folder') ? $document->folder : $document->folder()->first();
        if ($folder && $folder->is_private) {
            return 'This file is in a private folder. Make the folder public first.';
        }

        return null;
    }

    public function canShare(Document $document, User $user): bool
    {
        return $this->blockedReason($document, $user) === null;
    }

    /** Active employees the owner can choose, with program and role group for the modal filters. */
    public function people(User $owner): Collection
    {
        return User::query()
            ->where('status', 'Active')
            ->whereKeyNot($owner->id)
            ->with(['employee', 'role'])
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->employee?->full_name ?: ($user->name ?: $user->username),
                'group' => $this->group($user),
                'program' => $this->program($user),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /** @return list<string> Program chips in a fixed order, then Dean's office. */
    public function programChips(): array
    {
        return [...Program::codes(), "Dean's Office"];
    }

    /** @return list<int> */
    public function currentIds(Document $document): array
    {
        return $document->recipients()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Replace who has access. Returns ['added' => int, 'removed' => int, 'total' => int].
     *
     * @param  array<int, mixed>  $ids
     */
    public function update(Document $document, User $owner, array $ids): array
    {
        abort_unless($this->canShare($document, $owner), 403, $this->blockedReason($document, $owner) ?? 'You cannot share this file.');

        $ids = array_values(array_unique(array_map('intval', array_filter($ids, fn ($id) => is_numeric($id)))));
        if (count($ids) > self::MAX_PEOPLE) {
            throw ValidationException::withMessages(['user_ids' => 'You can share a file with up to '.self::MAX_PEOPLE.' people.']);
        }
        $valid = User::query()->whereIn('id', $ids)->where('status', 'Active')->whereKeyNot($owner->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (count($valid) !== count($ids)) {
            throw ValidationException::withMessages(['user_ids' => 'Some selected people are not active employees. Reload and try again.']);
        }

        return DB::transaction(function () use ($document, $owner, $valid) {
            $before = $this->currentIds($document);
            $document->recipients()->sync($valid);
            $added = array_values(array_diff($valid, $before));
            $removed = array_values(array_diff($before, $valid));

            if ($added) {
                $ownerName = $owner->employee?->full_name ?: ($owner->name ?: $owner->username);
                $viewUrl = fn (User $recipient) => route($this->routePrefix($recipient).'.view-document', $document->document_id);
                foreach (User::query()->whereIn('id', $added)->with('role')->get() as $recipient) {
                    Notification::create([
                        'user_id' => $recipient->id,
                        'message' => $ownerName.' shared a file with you: "'.$document->document_title.'".',
                        'action_url' => $viewUrl($recipient),
                    ]);
                }
                // Email only the newly added people (EmailNotificationService skips inactive or unconfirmed emails
                // and queues after commit, so a mail problem never undoes the share).
                app(EmailNotificationService::class)->send(
                    $added,
                    'Document shared with you: "'.$document->document_title.'"',
                    EmailNotificationService::lines(
                        EmailNotificationService::senderLabel($owner).' shared the document "'.$document->document_title.'" with you.',
                        'You may view or download it in SITE DocuDrive. You cannot edit, move or delete it.',
                    ),
                    null,
                    $viewUrl,
                );
            }
            if ($added || $removed) {
                DashboardLog::create([
                    'user_id' => $owner->id,
                    'activity' => 'Updated access to "'.$document->document_title.'" (added '.count($added).', removed '.count($removed).')',
                    'activity_type' => 'document_shared',
                    'visibility' => 'own',
                ]);
            }

            return ['added' => count($added), 'removed' => count($removed), 'total' => count($valid)];
        });
    }

    /** Files other people shared with this user, newest first. */
    public function sharedWith(User $user, int $limit = 200): Collection
    {
        return Document::query()
            ->whereHas('recipients', fn ($q) => $q->where('users.id', $user->id))
            ->where('uploaded_by', '!=', $user->id)
            ->whereNotIn('category', Document::SHAREABLE_CATEGORIES)
            ->with(['uploader.employee', 'folder'])
            ->latest('created_at')
            ->limit($limit)
            ->get()
            ->filter(fn (Document $document) => $document->canView($user))
            ->values();
    }

    public function sharedWithCount(User $user): int
    {
        return Document::query()
            ->whereHas('recipients', fn ($q) => $q->where('users.id', $user->id))
            ->where('uploaded_by', '!=', $user->id)
            ->whereNotIn('category', Document::SHAREABLE_CATEGORIES)
            ->where(fn ($q) => $q->whereNull('folder_id')->orWhereHas('folder', fn ($f) => $f->where('is_private', false)))
            ->count();
    }

    private function group(User $user): string
    {
        return match (true) {
            $user->isProgramCoordinator() => 'Coordinator',
            $user->isFaculty() => 'Faculty',
            default => "Dean's Office",
        };
    }

    private function program(User $user): string
    {
        if (! $user->isFaculty() && ! $user->isProgramCoordinator()) {
            return "Dean's Office";
        }

        return trim((string) $user->employee?->program) ?: 'Other';
    }

    private function routePrefix(User $user): string
    {
        return $user->isProgramCoordinator() ? 'coordinator' : ($user->isFaculty() ? 'faculty' : 'dean');
    }
}

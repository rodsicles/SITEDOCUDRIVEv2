<?php

namespace App\Services;

use App\Mail\SystemNotificationMail;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Emails a copy of a major in-app notification to recipients with a confirmed email.
 * Call it next to the in-app notification; it never replaces the bell notification.
 * Mail is queued after the DB commit, so a mail failure never breaks the workflow.
 */
class EmailNotificationService
{
    public function enabled(): bool
    {
        return (bool) config('mail.notifications_enabled', true);
    }

    /**
     * @param  int|iterable<int>  $userIds
     * @param  (callable(User): (?string))|null  $actionUrlResolver  per-recipient link
     * @return int number of emails queued
     */
    public function send(int|iterable $userIds, string $subject, string $message, ?string $actionUrl = null, ?callable $actionUrlResolver = null, bool $includeInactive = false): int
    {
        if (!$this->enabled()) {
            return 0;
        }

        $ids = collect(is_int($userIds) ? [$userIds] : $userIds)
            ->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return 0;
        }

        $recipients = User::with('role', 'employee')
            ->whereIn('id', $ids)
            ->when(!$includeInactive, fn ($q) => $q->where('status', 'Active'))
            ->whereNotNull('email')
            ->whereNotNull('email_verified_at')
            ->get();

        $queued = 0;
        foreach ($recipients as $user) {
            $url = $actionUrlResolver ? $actionUrlResolver($user) : $actionUrl;
            try {
                Mail::to($user->email)->queue(new SystemNotificationMail(
                    Str::limit($subject, 120),
                    preg_replace("/\r?\n/", "\n\n", $message),
                    $this->absoluteUrl($url),
                    self::displayName($user),
                ));
                $queued++;
            } catch (\Throwable $e) {
                Log::warning('Email notification could not be queued', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        return $queued;
    }

    /** Email the same text and link as an in-app notification that was just created. */
    public function mirror(Notification $notification, string $subject): Notification
    {
        $this->send((int) $notification->user_id, $subject, (string) $notification->message, $notification->action_url);

        return $notification;
    }

    public static function displayName(User $user): string
    {
        return $user->employee?->full_name ?: ($user->name ?: $user->username);
    }

    private function absoluteUrl(?string $url): ?string
    {
        if (!$url) {
            return null;
        }

        return Str::startsWith($url, ['http://', 'https://']) ? $url : url($url);
    }
}

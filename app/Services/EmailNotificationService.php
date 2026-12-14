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

    /**
     * Email a copy of an in-app notification that was just created, with the same link.
     * Pass $emailBody for fuller, formal email wording (one paragraph per line);
     * without it the email repeats the short in-app text.
     */
    public function mirror(Notification $notification, string $subject, ?string $emailBody = null): Notification
    {
        $this->send((int) $notification->user_id, $subject, $emailBody ?? (string) $notification->message, $notification->action_url);

        return $notification;
    }

    public static function displayName(User $user): string
    {
        return $user->employee?->full_name ?: ($user->name ?: $user->username);
    }

    /** Who an email says the action came from: "The Dean's Office", "Program Coordinator Ana Cruz" or the person's name. */
    public static function senderLabel(?User $user): string
    {
        if (!$user) {
            return 'SITE DocuDrive';
        }
        if ($user->hasOversightAccess()) {
            return "The Dean's Office";
        }

        return ($user->isProgramCoordinator() ? 'Program Coordinator ' : '').self::displayName($user);
    }

    /** Date and time as written in emails, e.g. "December 18, 2026, 5:00 PM". */
    public static function when(?\DateTimeInterface $at): string
    {
        return $at ? \Illuminate\Support\Carbon::instance($at)->format('F j, Y, g:i A') : '';
    }

    /** One email paragraph per non-empty line. */
    public static function lines(?string ...$lines): string
    {
        return implode("\n", array_filter(array_map(fn ($line) => trim((string) $line), $lines), fn ($line) => $line !== ''));
    }

    private function absoluteUrl(?string $url): ?string
    {
        if (!$url) {
            return null;
        }

        return Str::startsWith($url, ['http://', 'https://']) ? $url : url($url);
    }
}

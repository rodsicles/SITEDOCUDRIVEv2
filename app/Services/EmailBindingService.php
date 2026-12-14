<?php

namespace App\Services;

use App\Mail\EmailConfirmationMail;
use App\Models\DashboardLog;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;

/** Binds an account to an email the owner confirmed through a signed link. */
class EmailBindingService
{
    public const LINK_HOURS = 24;

    public const SNOOZE_DAYS = 7;

    public function confirmationUrl(User $user): string
    {
        // Sign only the path + query ("signed:relative"): behind Laravel Cloud's proxy the
        // scheme/host the app sees can differ from the https link the user clicks.
        return url(URL::temporarySignedRoute('email-binding.verify', now()->addHours(self::LINK_HOURS), [
            'user' => $user->id,
            'hash' => $this->hashFor((string) $user->email),
        ], absolute: false));
    }

    /** Sends the confirmation link now; false when there is no email or the mailer failed. */
    public function sendConfirmation(User $user): bool
    {
        if (blank($user->email) || $user->hasConfirmedEmail()) {
            return false;
        }

        try {
            Mail::to($user->email)->send(new EmailConfirmationMail($this->confirmationUrl($user), EmailNotificationService::displayName($user)));

            return true;
        } catch (\Throwable $e) {
            Log::warning('Email confirmation could not be sent', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** True when the link still matches the account's current email and it is now confirmed. */
    public function confirm(User $user, string $hash): bool
    {
        if (blank($user->email) || !hash_equals($this->hashFor((string) $user->email), $hash)) {
            return false;
        }

        if (!$user->hasConfirmedEmail()) {
            $user->forceFill(['email_verified_at' => now()])->save();
            DashboardLog::create([
                'user_id' => $user->id,
                'activity' => 'Confirmed account email for notifications',
                'activity_type' => 'email_confirmed',
                'visibility' => 'own',
            ]);
        }

        return true;
    }

    /** Dashboard banner: show until the email is confirmed, unless snoozed. */
    public function shouldPrompt(User $user): bool
    {
        if ($user->hasConfirmedEmail()) {
            return false;
        }

        $until = $user->email_prompt_snoozed_until;

        return !$until || $until->isPast();
    }

    public function snooze(User $user): void
    {
        if (Schema::hasColumn('users', 'email_prompt_snoozed_until')) {
            $user->forceFill(['email_prompt_snoozed_until' => now()->addDays(self::SNOOZE_DAYS)])->save();
        }
    }

    public const STATUSES = ['linked', 'pending', 'none'];

    /** Constrain a users query to one binding status (matches User::emailStatus()). */
    public static function filterUsers($query, string $status)
    {
        return match ($status) {
            'linked' => $query->whereNotNull('email')->where('email', '!=', '')->whereNotNull('email_verified_at'),
            'pending' => $query->whereNotNull('email')->where('email', '!=', '')->whereNull('email_verified_at'),
            'none' => $query->where(fn ($q) => $q->whereNull('email')->orWhere('email', '')),
            default => $query,
        };
    }

    /**
     * Counts per status for an Employee query (already scoped by the caller).
     * @return array{linked: int, pending: int, none: int, total: int}
     */
    public static function employeeCounts($employeeQuery): array
    {
        $counts = [];
        foreach (self::STATUSES as $status) {
            $counts[$status] = (clone $employeeQuery)->whereHas('user', fn ($q) => self::filterUsers($q, $status))->count();
        }

        return $counts + ['total' => array_sum($counts)];
    }

    /** Same as employeeCounts() for a User query. */
    public static function userCounts($userQuery): array
    {
        $counts = [];
        foreach (self::STATUSES as $status) {
            $counts[$status] = self::filterUsers(clone $userQuery, $status)->count();
        }

        return $counts + ['total' => array_sum($counts)];
    }

    /** e.g. j***n@gmail.com — shown on Forgot Password without exposing the address. */
    public static function mask(?string $email): string
    {
        if (blank($email) || !str_contains($email, '@')) {
            return 'your email';
        }
        [$local, $domain] = explode('@', $email, 2);
        $visible = mb_strlen($local) <= 2 ? mb_substr($local, 0, 1) : mb_substr($local, 0, 1).'***'.mb_substr($local, -1);

        return $visible.(mb_strlen($local) <= 2 ? '***' : '').'@'.$domain;
    }

    private function hashFor(string $email): string
    {
        return sha1(mb_strtolower(trim($email)));
    }
}
